<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

final class PaymentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private array $signingKeys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->signingKeys = ['moonstamp' => bin2hex(random_bytes(32)), 'paperorbit' => bin2hex(random_bytes(32))];
        config(['payments.webhook_secrets' => $this->signingKeys]);
    }

    #[DataProvider('providers')]
    public function test_each_strategy_initiates_and_normalizes_a_successful_inquiry(string $provider): void
    {
        $payment = $this->initiate($provider)->assertCreated()
            ->assertJsonPath('data.provider', $provider)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount_minor', 1250)
            ->json('data');

        $this->assertStringStartsWith($provider.'-', $payment['provider_reference']);

        $path = "/api/payments/{$payment['id']}/inquire";
        $this->postJson($path)->assertOk()->assertJsonPath('data.status', 'succeeded');
        $this->postJson($path)->assertOk()->assertJsonPath('data.status', 'succeeded');

        $this->assertDatabaseHas('payment_transitions', [
            'payment_id' => $payment['id'], 'from_status' => 'pending', 'to_status' => 'succeeded', 'source' => 'inquiry',
        ]);
        $this->assertDatabaseCount('payment_transitions', 2);
    }

    #[DataProvider('providers')]
    public function test_each_strategy_normalizes_a_decline_without_treating_it_as_an_outage(string $provider): void
    {
        $id = $this->initiate($provider, scenario: 'decline')->assertCreated()->assertJsonPath('data.status', 'failed')->json('data.id');

        $this->postJson("/api/payments/{$id}/inquire")->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertDatabaseCount('payment_transitions', 1);
    }

    public static function providers(): array
    {
        return [['moonstamp'], ['paperorbit']];
    }

    public function test_a_retry_returns_the_same_payment_and_rejects_a_changed_intent(): void
    {
        $original = $this->initiate()->assertCreated()->json('data');
        $this->postJson("/api/payments/{$original['id']}/inquire")->assertOk();

        $this->initiate()->assertOk()->assertJsonPath('data.id', $original['id'])
            ->assertJsonPath('data.provider_reference', $original['provider_reference'])
            ->assertJsonPath('data.status', 'succeeded');
        $this->initiate(amount: 400)->assertConflict()->assertJsonPath('error.code', 'idempotency_conflict');

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_transitions', 2);
    }

    #[DataProvider('gatewayErrors')]
    public function test_gateway_errors_do_not_commit_a_payment_or_consume_the_key(string $scenario, int $status, string $code): void
    {
        $this->initiate(scenario: $scenario)->assertStatus($status)->assertJsonPath('error.code', $code);
        $this->initiate(scenario: $scenario)->assertStatus($status);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_transitions', 0);
        $this->initiate()->assertCreated();
    }

    public static function gatewayErrors(): array
    {
        return [
            ['timeout', 504, 'gateway_timeout'],
            ['unavailable', 502, 'gateway_unavailable'],
            ['malformed', 502, 'invalid_gateway_response'],
        ];
    }

    public function test_unknown_provider_and_invalid_amount_are_rejected(): void
    {
        $this->initiate('unknown')->assertNotFound()->assertJsonPath('error.code', 'unknown_provider');
        $this->initiate(amount: 0)->assertUnprocessable()->assertJsonPath('error.code', 'invalid_request');
        $this->postJson('/api/payments?provider=moonstamp&amount_minor=1250&currency=USD', [],
            ['Idempotency-Key' => 'query-only'])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['fields' => ['provider', 'amount_minor', 'currency']]]);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_signature_must_match_the_provider_and_exact_webhook_bytes(): void
    {
        $reference = $this->initiate()->assertCreated()->json('data.provider_reference');
        $body = $this->moonstampEvent($reference, 'settled');
        $signature = hash_hmac('sha256', $body, $this->signingKeys['moonstamp']);

        $this->webhook('moonstamp', $body.' ', $signature)->assertUnauthorized()->assertJsonPath('error.code', 'invalid_signature');
        $this->webhook('paperorbit', $body, $signature)->assertUnauthorized()->assertJsonPath('error.code', 'invalid_signature');

        config(['payments.webhook_secrets.moonstamp' => null]);
        $this->webhook('moonstamp', $body, $signature)->assertServiceUnavailable()->assertJsonPath('error.code', 'webhook_disabled');

        $this->assertDatabaseCount('webhook_events', 0);
        $this->assertDatabaseHas('payments', ['provider_reference' => $reference, 'status' => 'pending']);
    }

    public function test_a_signed_webhook_is_deduplicated_and_conflicting_bodies_are_rejected(): void
    {
        $payment = $this->initiate()->assertCreated()->json('data');
        $body = $this->moonstampEvent($payment['provider_reference'], 'settled');

        $this->webhook('moonstamp', $body)->assertOk()->assertJsonPath('data.duplicate', false);
        $this->webhook('moonstamp', $body)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->webhook('moonstamp', $body.' ')->assertConflict()->assertJsonPath('error.code', 'webhook_conflict');

        $this->assertDatabaseHas('payments', ['id' => $payment['id'], 'status' => 'succeeded']);
        $this->assertDatabaseHas('payment_transitions', ['payment_id' => $payment['id'], 'to_status' => 'succeeded', 'source' => 'webhook']);
        $this->assertDatabaseCount('payment_transitions', 2);
        $this->assertDatabaseCount('webhook_events', 1);
    }

    public function test_paperorbit_webhooks_use_a_distinct_payload_and_event_namespace(): void
    {
        $moon = $this->initiate()->assertCreated()->json('data.provider_reference');
        $paper = $this->initiate('paperorbit', 'paper-1')->assertCreated()->json('data.provider_reference');
        $this->webhook('moonstamp', $this->moonstampEvent($moon, 'settled'))->assertOk();

        $this->webhook('paperorbit', json_encode([
            'notice_id' => 'event-1', 'payment_ref' => $paper, 'result' => 'REJECTED',
        ], JSON_THROW_ON_ERROR))->assertOk()->assertJsonPath('data.duplicate', false);

        $this->assertDatabaseHas('payments', ['provider_reference' => $paper, 'status' => 'failed']);
        $this->assertDatabaseCount('webhook_events', 2);
    }

    public function test_a_terminal_payment_rejects_conflicting_observations_and_does_not_consume_the_event(): void
    {
        $payment = $this->initiate(scenario: 'hold')->assertCreated()->json('data');
        $this->webhook('moonstamp', $this->moonstampEvent($payment['provider_reference'], 'settled'))->assertOk();

        $this->webhook('moonstamp', $this->moonstampEvent($payment['provider_reference'], 'declined', 'event-2'))
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $this->postJson("/api/payments/{$payment['id']}/inquire")->assertConflict()->assertJsonPath('error.code', 'invalid_transition');

        $this->assertDatabaseHas('payments', ['id' => $payment['id'], 'status' => 'succeeded']);
        $this->assertDatabaseCount('webhook_events', 1);
        $this->assertDatabaseCount('payment_transitions', 2);
    }

    public function test_signed_malformed_payloads_are_rejected_without_writes(): void
    {
        $this->webhook('moonstamp', '{"event":')->assertUnprocessable()->assertJsonPath('error.code', 'invalid_webhook');
        $this->webhook('moonstamp', $this->moonstampEvent('unknown', 'nonsense'))
            ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_webhook');
        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_initiation_rolls_back_if_audit_history_fails(): void
    {
        $this->forceHistoryWriteFailure();

        $this->initiate()->assertInternalServerError();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_transitions', 0);

        DB::unprepared('DROP TRIGGER reject_history_write');
        $this->initiate()->assertCreated();
    }

    public function test_a_webhook_retries_safely_after_the_receipt_and_status_update_roll_back(): void
    {
        $payment = $this->initiate()->assertCreated()->json('data');
        $body = $this->moonstampEvent($payment['provider_reference'], 'settled');
        $this->forceHistoryWriteFailure();

        $this->webhook('moonstamp', $body)->assertInternalServerError();
        $this->assertDatabaseCount('webhook_events', 0);
        $this->assertDatabaseHas('payments', ['id' => $payment['id'], 'status' => 'pending']);
        $this->assertDatabaseCount('payment_transitions', 1);

        DB::unprepared('DROP TRIGGER reject_history_write');
        $this->webhook('moonstamp', $body)->assertOk()->assertJsonPath('data.duplicate', false);
        $this->webhook('moonstamp', $body)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertDatabaseCount('payment_transitions', 2);
    }

    private function initiate(string $provider = 'moonstamp', string $key = 'payment-1', string $scenario = 'approve', int $amount = 1250): TestResponse
    {
        return $this->postJson('/api/payments', [
            'provider' => $provider, 'amount_minor' => $amount, 'currency' => 'USD', 'scenario' => $scenario,
        ], ['Idempotency-Key' => $key]);
    }

    private function webhook(string $provider, string $body, ?string $signature = null): TestResponse
    {
        return $this->call('POST', '/api/webhooks/'.$provider, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MOCK_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, $this->signingKeys[$provider]),
        ], content: $body);
    }

    private function moonstampEvent(string $reference, string $state, string $eventId = 'event-1'): string
    {
        return json_encode(['event' => $eventId, 'reference' => $reference, 'state' => $state], JSON_THROW_ON_ERROR);
    }

    private function forceHistoryWriteFailure(): void
    {
        DB::unprepared("CREATE TRIGGER reject_history_write BEFORE INSERT ON payment_transitions
            BEGIN SELECT RAISE(ABORT, 'synthetic history write failure'); END");
    }
}
