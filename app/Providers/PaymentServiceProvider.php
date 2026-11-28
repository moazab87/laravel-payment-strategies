<?php

namespace App\Providers;

use App\Payments\ConfiguredGatewayResolver;
use App\Payments\GatewayResolver;
use App\Payments\Gateways\MoonstampGateway;
use App\Payments\Gateways\PaperorbitGateway;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class PaymentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GatewayResolver::class, fn (Application $app): GatewayResolver => new ConfiguredGatewayResolver(
            $app->make(MoonstampGateway::class),
            $app->make(PaperorbitGateway::class),
        ));
    }
}
