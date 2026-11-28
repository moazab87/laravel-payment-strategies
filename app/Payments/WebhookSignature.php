<?php

namespace App\Payments;

use Illuminate\Contracts\Config\Repository;

final class WebhookSignature
{
    public function __construct(private readonly Repository $config) {}

    public function verify(string $provider, string $rawBody, ?string $signature): void
    {
        $secret = $this->config->get('payments.webhook_secrets.'.$provider);

        if (! is_string($secret) || $secret === '') {
            throw new PaymentException('webhook_disabled', 503, 'This mock webhook has no local signing key configured.');
        }

        if ($signature === null || ! hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature)) {
            throw new PaymentException('invalid_signature', 401, 'The webhook signature is invalid.');
        }
    }
}
