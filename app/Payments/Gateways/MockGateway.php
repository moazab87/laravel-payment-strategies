<?php

namespace App\Payments\Gateways;

use App\Payments\MockScenario;
use App\Payments\PaymentException;
use App\Payments\PaymentGatewayInterface;
use App\Payments\PaymentStatus;

abstract class MockGateway implements PaymentGatewayInterface
{
    /** @return array{pending: string, succeeded: string, failed: string} */
    abstract protected function statusCodes(): array;

    public function initiate(string $operationId, int $amountMinor, string $currency, MockScenario $scenario): array
    {
        $codes = $this->statusCodes();
        $rawStatus = match ($scenario) {
            MockScenario::Timeout => throw new PaymentException('gateway_timeout', 504, 'The mock gateway timed out.'),
            MockScenario::Unavailable => throw new PaymentException('gateway_unavailable', 502, 'The mock gateway is unavailable.'),
            MockScenario::Malformed => 'unrecognized-fixture-status',
            MockScenario::Decline => $codes['failed'],
            default => $codes['pending'],
        };

        return [
            'reference' => $this->name().'-'.hash('sha256', "{$operationId}:{$amountMinor}:{$currency}"),
            'status' => $this->normalize($rawStatus, 'invalid_gateway_response', 502),
        ];
    }

    public function inquire(string $reference, MockScenario $scenario): PaymentStatus
    {
        if (! preg_match('/\A'.preg_quote($this->name(), '/').'-[a-f0-9]{64}\z/', $reference)) {
            throw new PaymentException('invalid_gateway_response', 502, 'The mock gateway could not identify the payment.');
        }

        $status = match ($scenario) {
            MockScenario::Approve => 'succeeded',
            MockScenario::Decline => 'failed',
            MockScenario::Hold => 'pending',
            default => throw new PaymentException('invalid_gateway_response', 502, 'The mock gateway returned an invalid inquiry result.'),
        };

        return $this->normalize($this->statusCodes()[$status], 'invalid_gateway_response', 502);
    }

    /** @return array{event_id: string, reference: string, status: PaymentStatus} */
    protected function webhookFields(mixed $id, mixed $reference, mixed $status): array
    {
        foreach ([$id, $reference, $status] as $field) {
            if (! is_string($field) || ! preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $field)) {
                throw new PaymentException('invalid_webhook', 422, 'The webhook fields are invalid.');
            }
        }

        return [
            'event_id' => $id,
            'reference' => $reference,
            'status' => $this->normalize($status, 'invalid_webhook', 422),
        ];
    }

    private function normalize(string $rawStatus, string $errorCode, int $httpStatus): PaymentStatus
    {
        $normalized = array_search($rawStatus, $this->statusCodes(), true);

        if ($normalized === false) {
            throw new PaymentException($errorCode, $httpStatus, 'The provider status is unknown.');
        }

        return PaymentStatus::from($normalized);
    }
}
