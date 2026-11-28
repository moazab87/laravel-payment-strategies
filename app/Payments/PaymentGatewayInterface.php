<?php

namespace App\Payments;

interface PaymentGatewayInterface
{
    public function name(): string;

    /** @return array{reference: string, status: PaymentStatus} */
    public function initiate(string $operationId, int $amountMinor, string $currency, MockScenario $scenario): array;

    public function inquire(string $reference, MockScenario $scenario): PaymentStatus;

    /** @return array{event_id: string, reference: string, status: PaymentStatus} */
    public function parseWebhook(array $payload): array;
}
