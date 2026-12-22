<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use FChubPaymentPlans\FluentCart\CheckoutLineItemDisplayHooks;
use FChubPaymentPlans\FluentCart\PaymentPlanDisplay;
use FChubPaymentPlans\Support\MoneyFormatter;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class CheckoutLineItemDisplayHooksTest extends PluginTestCase
{
    public function testTrialInfoIsRemovedOnlyForProjectedPaymentPlanItems(): void
    {
        $hooks = new CheckoutLineItemDisplayHooks(new MoneyFormatter());

        self::assertSame('', $hooks->filterTrialInfo('Free Trial: 88 days', [
            'fchub_payment_plan_projected' => 'yes',
            'fchub_payment_plan' => ['deposit_amount' => 50000],
        ]));
        self::assertSame('Free Trial: 88 days', $hooks->filterTrialInfo('Free Trial: 88 days', [
            'payment_type' => 'subscription',
        ]));
        self::assertSame('Free Trial: 88 days', $hooks->filterTrialInfo('Free Trial: 88 days', []));
    }

    public function testRendersEscapedPaymentPlanMetaAndDueTodayForProjectedItems(): void
    {
        $hooks = new CheckoutLineItemDisplayHooks(new MoneyFormatter());
        $event = [
            'item' => [
                'other_info' => [
                    'payment_type' => 'subscription',
                    'fchub_payment_plan_projected' => 'yes',
                    'fchub_payment_plan' => [
                        'plan_label' => 'VIP <script>alert(1)</script> Deposit',
                        'currency' => 'EUR',
                        'deposit_amount' => 50000,
                        'balance_amount' => 130000,
                        'due_at_local' => '2026-08-01 00:00:00',
                        'due_timezone' => 'Europe/Warsaw',
                    ],
                ],
            ],
        ];

        ob_start();
        $hooks->renderPaymentPlanMeta($event);
        $metaHtml = (string) ob_get_clean();

        ob_start();
        $hooks->renderDueTodayTotal($event);
        $totalHtml = (string) ob_get_clean();

        self::assertStringContainsString('1,300.00 EUR', $metaHtml);
        self::assertStringContainsString('Aug 1, 2026', $metaHtml);
        self::assertStringNotContainsString('<script>', $metaHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $metaHtml);
        self::assertStringContainsString('data-fchub-payment-plan-line-total', $totalHtml);
        self::assertStringContainsString('500.00 EUR', $totalHtml);
    }

    public function testSkipsRegularSubscriptionsFullPaymentAndZeroBalanceItems(): void
    {
        $hooks = new CheckoutLineItemDisplayHooks(new MoneyFormatter());
        $cases = [
            ['item' => ['other_info' => ['payment_type' => 'subscription']]],
            [
                'item' => [
                    'other_info' => [
                        'fchub_payment_plan_projected' => 'yes',
                        'fchub_payment_plan' => [
                            'projection_mode' => 'full_payment',
                            'currency' => 'EUR',
                            'deposit_amount' => 45000,
                            'balance_amount' => 0,
                        ],
                    ],
                ],
            ],
            [
                'item' => [
                    'other_info' => [
                        'fchub_payment_plan_projected' => 'yes',
                        'fchub_payment_plan' => [
                            'projection_mode' => 'manual_payment_link',
                            'currency' => 'EUR',
                            'deposit_amount' => 45000,
                            'balance_amount' => 0,
                        ],
                    ],
                ],
            ],
        ];

        foreach ($cases as $event) {
            ob_start();
            $hooks->renderPaymentPlanMeta($event);
            self::assertSame('', (string) ob_get_clean());

            ob_start();
            $hooks->renderDueTodayTotal($event);
            self::assertSame('', (string) ob_get_clean());
        }
    }

    public function testPaymentPlanDisplayEscapesOutputHandlesCollectionEnginesAndOmitsInlineStyles(): void
    {
        $display = new PaymentPlanDisplay(new MoneyFormatter());

        self::assertSame('Automatic collection', $display->collectionLabel('', 'fluentcart_subscription'));
        self::assertSame('Automatic collection', $display->collectionLabel('', 'native_subscription'));
        self::assertSame('Manual payment link', $display->collectionLabel('manual_only', 'native_payment_link'));

        $html = $display->checkoutSummaryHtml([
            'projection_mode' => 'manual_payment_link',
            'plan_label' => '<b>VIP</b> Deposit',
            'currency' => 'USD',
            'deposit_amount' => 20000,
            'balance_amount' => 80000,
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);

        self::assertStringContainsString('&lt;b&gt;VIP&lt;/b&gt; Deposit', $html);
        self::assertStringNotContainsString('<b>VIP</b>', $html);
        self::assertStringContainsString('800.00 USD', $html);
        self::assertStringContainsString('Sep 15, 2026', $html);
        self::assertStringNotContainsString('style=', $html);
    }
}
