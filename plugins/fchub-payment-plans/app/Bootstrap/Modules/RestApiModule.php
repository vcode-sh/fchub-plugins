<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Http\RestRouteRegistrar;

final class RestApiModule implements ModuleContract
{
    #[\Override]
    public function services(ServiceContainer $container): void
    {
    }

    #[\Override]
    public function register(ServiceContainer $container): void
    {
        add_action('rest_api_init', static function () use ($container): void {
            $registrar = $container->get(RestRouteRegistrar::class);
            if (! $registrar instanceof RestRouteRegistrar) {
                throw new \RuntimeException('REST route registrar is not registered.');
            }

            $registrar->register();
        });
    }
}
