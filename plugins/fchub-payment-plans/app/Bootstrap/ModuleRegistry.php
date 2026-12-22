<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap;

use FChubPaymentPlans\Bootstrap\Modules\AdminModule;
use FChubPaymentPlans\Bootstrap\Modules\CheckoutDisplayModule;
use FChubPaymentPlans\Bootstrap\Modules\CheckoutModule;
use FChubPaymentPlans\Bootstrap\Modules\DatabaseModule;
use FChubPaymentPlans\Bootstrap\Modules\FrontendProductModule;
use FChubPaymentPlans\Bootstrap\Modules\FluentCartIntegrationModule;
use FChubPaymentPlans\Bootstrap\Modules\FluentCartMenuModule;
use FChubPaymentPlans\Bootstrap\Modules\I18nModule;
use FChubPaymentPlans\Bootstrap\Modules\RestApiModule;
use FChubPaymentPlans\Support\Hooks;

final class ModuleRegistry
{
    /**
     * @return list<class-string<ModuleContract>>
     */
    public static function classes(): array
    {
        $modules = [
            I18nModule::class,
            DatabaseModule::class,
            CheckoutModule::class,
            CheckoutDisplayModule::class,
            FrontendProductModule::class,
            RestApiModule::class,
            AdminModule::class,
            FluentCartMenuModule::class,
            FluentCartIntegrationModule::class,
        ];

        /** @var list<class-string<ModuleContract>> $filtered */
        $filtered = apply_filters(Hooks::MODULES, $modules);

        return $filtered;
    }
}
