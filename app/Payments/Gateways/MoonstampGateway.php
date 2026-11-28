<?php

namespace App\Payments\Gateways;

final class MoonstampGateway extends MockGateway
{
    public function name(): string
    {
        return 'moonstamp';
    }

    protected function statusCodes(): array
    {
        return ['pending' => 'queued', 'succeeded' => 'settled', 'failed' => 'declined'];
    }

    public function parseWebhook(array $payload): array
    {
        return $this->webhookFields($payload['event'] ?? null, $payload['reference'] ?? null, $payload['state'] ?? null);
    }
}
