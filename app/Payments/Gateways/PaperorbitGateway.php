<?php

namespace App\Payments\Gateways;

final class PaperorbitGateway extends MockGateway
{
    public function name(): string
    {
        return 'paperorbit';
    }

    protected function statusCodes(): array
    {
        return ['pending' => 'OPEN', 'succeeded' => 'CLEARED', 'failed' => 'REJECTED'];
    }

    public function parseWebhook(array $payload): array
    {
        return $this->webhookFields($payload['notice_id'] ?? null, $payload['payment_ref'] ?? null, $payload['result'] ?? null);
    }
}
