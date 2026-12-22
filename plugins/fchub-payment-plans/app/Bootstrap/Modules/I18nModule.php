<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Support\Constants;

final class I18nModule implements ModuleContract
{
    #[\Override]
    public function services(ServiceContainer $container): void
    {
    }

    #[\Override]
    public function register(ServiceContainer $container): void
    {
        add_action('init', static function (): void {
            load_plugin_textdomain(
                Constants::TEXT_DOMAIN,
                false,
                dirname(plugin_basename(FCHUB_PAYMENT_PLANS_FILE)) . '/languages',
            );
        });
    }
}
