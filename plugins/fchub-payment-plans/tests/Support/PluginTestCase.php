<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Support;

use PHPUnit\Framework\TestCase;

abstract class PluginTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        fchub_payment_plans_reset_test_environment();
    }
}
