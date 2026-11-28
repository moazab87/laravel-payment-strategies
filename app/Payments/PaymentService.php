<?php

namespace App\Payments;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use JsonException;

final class PaymentService
{
    public function __construct(
        private readonly GatewayResolver $gateways,
        private readonly DatabaseManager $database,
        private readonly WebhookSignature $signatures,
    ) {}

    public function initiate(
        string $key,
        string $provider,
        int $amountMinor,
        string $currency,
        MockScenario $scenario,
    ): array {
        $gateway = $this->gateways->resolve($provider);
        $keyHash = hash('sha256', $key);
        $fingerprint = hash('sha256', json_encode(
            [$provider, $amountMinor, $currency, $scenario->value],
            JSON_THROW_ON_ERROR,
        ));
        $db = $this->database->connection();

        return $db->transaction(function () use ($db, $keyHash, $fingerprint, $gateway, $amountMinor, $currency, $scenario): array {
            $existing = $db->table('payments')->where('request_key_hash', $keyHash)->first();

            if ($existing !== null) {
                if ($existing->request_fingerprint !== $fingerprint) {
                    throw new PaymentException('idempotency_conflict', 409, 'This key already belongs to a different payment request.');
                }

                return ['payment' => $this->present($existing), 'created' => false];
            }

            // The demo strategies are in-process fixtures, with a stable operation ID across retries.
            $result = $gateway->initiate($keyHash, $amountMinor, $currency, $scenario);
            $payment = [
                'id' => (string) Str::uuid(),
                'request_key_hash' => $keyHash,
                'request_fingerprint' => $fingerprint,
                'provider' => $gateway->name(),
                'provider_reference' => $result['reference'],
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'scenario' => $scenario->value,
                'status' => $result['status']->value,
            ];

            $db->table('payments')->insert($payment);
            $this->recordTransition($db, $payment['id'], null, $result['status'], 'initiation');

            return ['payment' => $this->present((object) $payment), 'created' => true];
        });
    }

    public function inquire(string $id): array
    {
        $db = $this->database->connection();

        return $db->transaction(function () use ($db, $id): array {
            $payment = $this->requirePayment($db->table('payments')->where('id', $id)->first());
            $gateway = $this->gateways->resolve($payment->provider);
            $status = $gateway->inquire($payment->provider_reference, MockScenario::from($payment->scenario));

            $this->applyStatus($db, $payment, $status, 'inquiry');

            return $this->present($payment);
        });
    }

    public function webhook(string $provider, string $rawBody, ?string $signature): array
    {
        $gateway = $this->gateways->resolve($provider);
        $this->signatures->verify($provider, $rawBody, $signature);

        try {
            $payload = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PaymentException('invalid_webhook', 422, 'The webhook body must be valid JSON.');
        }

        if (! is_array($payload)) {
            throw new PaymentException('invalid_webhook', 422, 'The webhook body must be a JSON object.');
        }

        $event = $gateway->parseWebhook($payload);
        $payloadHash = hash('sha256', $rawBody);
        $db = $this->database->connection();

        return $db->transaction(function () use ($db, $provider, $event, $payloadHash): array {
            $events = $db->table('webhook_events');
            $existing = (clone $events)->where('provider', $provider)->where('event_id', $event['event_id'])->first();

            if ($existing !== null) {
                if ($existing->payload_hash !== $payloadHash) {
                    throw new PaymentException('webhook_conflict', 409, 'This event ID already belongs to a different webhook body.');
                }

                return ['duplicate' => true];
            }

            $payment = $this->requirePayment($db->table('payments')
                ->where('provider', $provider)
                ->where('provider_reference', $event['reference'])
                ->first());

            $events->insert([
                'provider' => $provider,
                'event_id' => $event['event_id'],
                'payment_id' => $payment->id,
                'payload_hash' => $payloadHash,
            ]);
            $this->applyStatus($db, $payment, $event['status'], 'webhook');

            return ['duplicate' => false];
        });
    }

    private function requirePayment(?object $payment): object
    {
        return $payment ?? throw new PaymentException('payment_not_found', 404, 'The payment does not exist for this provider.');
    }

    private function applyStatus(Connection $db, object $payment, PaymentStatus $next, string $source): void
    {
        $current = PaymentStatus::from($payment->status);

        if (! $current->allows($next)) {
            throw new PaymentException('invalid_transition', 409, "A {$current->value} payment cannot become {$next->value}.");
        }

        if ($current === $next) {
            return;
        }

        $db->table('payments')->where('id', $payment->id)->update(['status' => $next->value]);
        $this->recordTransition($db, $payment->id, $current, $next, $source);
        $payment->status = $next->value;
    }

    private function recordTransition(Connection $db, string $id, ?PaymentStatus $from, PaymentStatus $to, string $source): void
    {
        $db->table('payment_transitions')->insert([
            'payment_id' => $id,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'source' => $source,
            'created_at' => now(),
        ]);
    }

    private function present(object $payment): array
    {
        return [
            'id' => $payment->id,
            'provider' => $payment->provider,
            'provider_reference' => $payment->provider_reference,
            'amount_minor' => (int) $payment->amount_minor,
            'currency' => $payment->currency,
            'status' => $payment->status,
        ];
    }
}
