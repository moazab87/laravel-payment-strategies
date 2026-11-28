<?php

namespace App\Payments;

final class ConfiguredGatewayResolver implements GatewayResolver
{
    /** @var array<string, PaymentGatewayInterface> */
    private array $gateways = [];

    public function __construct(PaymentGatewayInterface ...$gateways)
    {
        foreach ($gateways as $gateway) {
            $this->gateways[$gateway->name()] = $gateway;
        }
    }

    public function resolve(string $provider): PaymentGatewayInterface
    {
        return $this->gateways[$provider]
            ?? throw new PaymentException('unknown_provider', 404, 'The mock gateway does not exist.');
    }
}
