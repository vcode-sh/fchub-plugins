<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;

spl_autoload_register(static function (string $class): void {
    $prefix = 'FChubPaymentPlans\\';

    if (! str_starts_with($class, $prefix)) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = dirname(__DIR__, 3) . '/app/' . str_replace('\\', '/', $relativeClass) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});

abstract class DomainTestCase extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    protected function validEnabledConfig(array $overrides = []): array
    {
        return array_replace_recursive([
            'enabled' => true,
            'plan_kind' => 'event',
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-09-15',
            'due_time' => '09:30',
            'timezone' => 'Europe/Warsaw',
            'late_purchase_policy' => 'pay_full_now',
            'capacity_policy' => 'use_fluentcart_stock',
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'balance_type' => 'remaining',
            'collection_mode' => 'prefer_auto',
            'native_bill_times' => 1,
            'payment_link_ttl_days' => 30,
            'texts' => [
                'default_locale' => 'en_US',
                'label' => [
                    'en_US' => 'Deposit + balance',
                    'pl_PL' => 'Zaliczka i reszta',
                ],
                'checkout_disclosure' => [
                    'en_US' => 'Pay the deposit today and the balance on the due date.',
                ],
                'consent_text' => [
                    'en_US' => 'I authorise the scheduled balance collection.',
                ],
            ],
        ], $overrides);
    }
}
