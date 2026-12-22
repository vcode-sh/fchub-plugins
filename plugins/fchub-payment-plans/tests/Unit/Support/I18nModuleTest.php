<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use FChubPaymentPlans\Bootstrap\Modules\I18nModule;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class I18nModuleTest extends PluginTestCase
{
    public function testTextdomainLoadingIsDeferredUntilInit(): void
    {
        (new I18nModule())->register(new ServiceContainer());

        self::assertSame([], $GLOBALS['_fchub_payment_plans_test_textdomains']);
        self::assertArrayHasKey('init', $GLOBALS['_fchub_payment_plans_test_actions']);

        do_action('init');

        self::assertSame([
            [
                'domain' => Constants::TEXT_DOMAIN,
                'deprecated' => false,
                'path' => dirname(plugin_basename(FCHUB_PAYMENT_PLANS_FILE)) . '/languages',
            ],
        ], $GLOBALS['_fchub_payment_plans_test_textdomains']);
    }
}
