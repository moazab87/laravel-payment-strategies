<?php

namespace App\Payments;

interface GatewayResolver
{
    public function resolve(string $provider): PaymentGatewayInterface;
}
