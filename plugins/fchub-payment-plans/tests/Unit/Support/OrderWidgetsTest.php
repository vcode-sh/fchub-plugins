<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\FluentCart\OrderWidgets;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;

final class OrderWidgetsTest extends PluginTestCase
{
    private Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new Clock(new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC')));
    }

    public function testEscapesHostileScheduleMetaTruncatesLongValuesAndSkipsNonPlanOrders(): void
    {
        $widgets = new OrderWidgets(clock: $this->clock);

        self::assertSame('', $widgets->renderStatus($this->orderWithMeta([
            Constants::ORDER_META_ROLE => 'deposit',
        ])));

        $html = $widgets->renderStatus(new Order([
            'currency' => 'EUR',
            Constants::ORDER_META_SCHEDULE_ID => '42"><script>alert(1)</script>',
            'meta' => [
                Constants::ORDER_META_SCHEDULE_ID => '42"><script>alert(1)</script>',
                Constants::ORDER_META_ROLE => 'deposit"><strong>due</strong>',
                Constants::ORDER_META_SNAPSHOT => [
                    'projection_mode' => 'manual_payment_link',
                    'currency' => 'EUR',
                    'balance_amount' => 25000,
                    'due_at_local' => '2026-09-15 09:30:00',
                    'due_timezone' => 'Europe/Warsaw',
                ],
            ],
        ]));

        self::assertStringContainsString('Payment plan', $html);
        self::assertStringContainsString('250.00 EUR', $html);
        self::assertStringContainsString('42&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<strong>', $html);

        $longScheduleId = str_repeat('<b data-raw="1">unsafe</b>', 20);
        $truncatedHtml = $widgets->renderStatus($this->orderWithMeta([
            Constants::ORDER_META_SCHEDULE_ID => $longScheduleId,
            Constants::ORDER_META_ROLE => 'deposit',
            Constants::ORDER_META_SNAPSHOT => [
                'projection_mode' => 'manual_payment_link',
                'currency' => 'EUR',
                'balance_amount' => 25000,
                'due_at_local' => '2026-09-15 09:30:00',
                'due_timezone' => 'Europe/Warsaw',
            ],
        ]));

        self::assertStringContainsString('&lt;b data-raw=&quot;1&quot;&gt;unsafe&lt;/b&gt;', $truncatedHtml);
        self::assertStringContainsString('...', $truncatedHtml);
        self::assertStringNotContainsString($longScheduleId, $truncatedHtml);
        self::assertStringNotContainsString('<b data-raw="1">unsafe</b>', $truncatedHtml);
    }

    public function testCustomerOrderPanelRendersActionableLinkWhenPayableAndHidesLinkBeforeWindow(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);

        $payableBalance = new Order([
            'id' => 950,
            'uuid' => 'balance-order-950',
            'payment_status' => 'pending',
        ]);
        $payableScheduleId = $schedules->insert([
            'uuid' => 'schedule-payable',
            'status' => 'manual_required',
            'customer_id' => 45,
            'deposit_order_id' => 900,
            'balance_order_id' => $payableBalance->id,
            'product_id' => 12,
            'variation_id' => 34,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'created_at_gmt' => '2026-09-01 07:30:00',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
        ]);
        $payableDeposit = new Order([
            'id' => 900,
            'currency' => 'EUR',
            'meta' => [
                Constants::ORDER_META_SCHEDULE_ID => $payableScheduleId,
                Constants::ORDER_META_ROLE => 'deposit',
            ],
        ]);

        $widgets = new OrderWidgets($schedules, clock: $this->clock);
        $payableHtml = $widgets->renderCustomerOrderPanel($payableDeposit);

        self::assertStringContainsString('Ready to pay', $payableHtml);
        self::assertStringContainsString('250.00 EUR', $payableHtml);
        self::assertStringContainsString('Sep 15, 2026', $payableHtml);
        self::assertStringNotContainsString('09:30', $payableHtml);
        self::assertStringNotContainsString('Europe/Warsaw', $payableHtml);
        self::assertStringContainsString('Manual payment link', $payableHtml);
        self::assertStringContainsString('fluent-cart=custom_checkout', $payableHtml);
        self::assertStringContainsString(rawurlencode($payableBalance->uuid), $payableHtml);

        // Pre-created balance order before its payable_from_gmt must not expose a dead payment link.
        $futureBalance = new Order([
            'id' => 952,
            'uuid' => 'balance-order-952',
            'payment_status' => 'pending',
        ]);
        $futureScheduleId = $schedules->insert([
            'uuid' => 'schedule-future',
            'status' => 'pending',
            'customer_id' => 45,
            'deposit_order_id' => 901,
            'balance_order_id' => $futureBalance->id,
            'product_id' => 12,
            'variation_id' => 34,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-16 07:30:00',
            'due_at_local' => '2026-09-16 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
            'config' => [
                'balance_order' => [
                    'payable_from_gmt' => '2026-09-16 07:30:00',
                    'expires_at_gmt' => '2026-10-16 07:30:00',
                    'precreated_at_gmt' => '2026-09-15 07:30:00',
                ],
            ],
        ]);
        $futureDeposit = new Order([
            'id' => 901,
            'currency' => 'EUR',
            'meta' => [
                Constants::ORDER_META_SCHEDULE_ID => $futureScheduleId,
                Constants::ORDER_META_ROLE => 'deposit',
            ],
        ]);

        $futureHtml = $widgets->renderCustomerOrderPanel($futureDeposit);
        self::assertStringContainsString('Remaining balance scheduled', $futureHtml);
        self::assertStringContainsString('Available on Sep 16, 2026', $futureHtml);
        self::assertStringNotContainsString('Pay remaining balance', $futureHtml);
        self::assertStringNotContainsString('fluent-cart=custom_checkout', $futureHtml);
    }

    public function testCustomerOrderSectionPartsAppendWithoutClobberingExistingHtml(): void
    {
        $order = new Order([
            'id' => 901,
            'currency' => 'EUR',
            'meta' => [
                Constants::ORDER_META_SNAPSHOT => [
                    'projection_mode' => 'manual_payment_link',
                    'currency' => 'EUR',
                    'balance_amount' => 25000,
                    'due_at_local' => '2026-09-15 09:30:00',
                    'due_timezone' => 'Europe/Warsaw',
                    'collection_mode' => 'manual_only',
                ],
            ],
        ]);

        $parts = (new OrderWidgets(clock: $this->clock))->customerOrderDetailsSectionParts(
            ['after_summary' => '<p>Existing</p>'],
            ['order' => $order],
        );

        self::assertStringContainsString('<p>Existing</p>', $parts['after_summary']);
        self::assertStringContainsString('Payment plan', $parts['after_summary']);
        self::assertStringContainsString('250.00 EUR', $parts['after_summary']);
    }

    public function testProjectedOrderMarkerDoesNotInventDataAndRecoversBrokenZeroBalanceSnapshot(): void
    {
        $unlinkedOrder = new Order([
            'id' => 902,
            'currency' => 'EUR',
            'order_items' => [
                (object) [
                    'other_info' => ['fchub_payment_plan_projected' => 'yes'],
                ],
            ],
        ]);

        $unlinkedHtml = (new OrderWidgets(clock: $this->clock))->renderCustomerOrderPanel($unlinkedOrder);
        self::assertStringContainsString('No upcoming payment', $unlinkedHtml);
        self::assertStringContainsString('Not scheduled', $unlinkedHtml);

        $wpdb = new FakeWpdb();
        $productPlans = new ProductPlanConfigRepository($wpdb);
        $wpdb->tables[$wpdb->prefix . 'fct_product_details'][] = [
            'post_id' => 596,
            'min_price' => 180000,
            'max_price' => 180000,
            'variation_type' => 'simple',
        ];
        $productPlans->save(596, PlanConfig::fromArray([
            'enabled' => true,
            'plan_kind' => 'deposit',
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-08-01',
            'timezone' => 'Europe/Warsaw',
            'late_purchase_policy' => 'pay_full_now',
            'deposit_type' => 'fixed',
            'deposit_amount' => 50000,
            'balance_type' => 'remaining',
            'collection_mode' => 'manual_only',
            'texts' => [
                'default_locale' => 'en_US',
                'label' => ['en_US' => 'Workshop deposit'],
            ],
        ])->toArray());

        $brokenSnapshotOrder = new Order([
            'id' => 903,
            'currency' => 'EUR',
            'payment_method' => 'offline_payment',
            'meta' => [
                Constants::ORDER_META_SNAPSHOT => [
                    'projection_mode' => 'manual_payment_link',
                    'currency' => 'EUR',
                    'product_total' => 50000,
                    'deposit_amount' => 50000,
                    'balance_amount' => 0,
                    'due_at_local' => '2026-08-01 10:47:21',
                    'due_timezone' => 'Europe/Warsaw',
                    'collection_mode' => 'manual_only',
                ],
            ],
            'order_items' => [
                (object) [
                    'post_id' => 596,
                    'object_id' => 433,
                    'post_title' => 'Workshop',
                    'quantity' => 1,
                    'line_total' => 50000,
                    'other_info' => ['fchub_payment_plan_projected' => 'yes'],
                ],
            ],
        ]);

        $recoveredHtml = (new OrderWidgets(
            productPlans: $productPlans,
            clock: new Clock(new DateTimeImmutable('2026-05-05 08:47:21', new DateTimeZone('UTC'))),
        ))->renderCustomerOrderPanel($brokenSnapshotOrder);

        self::assertStringContainsString('1,300.00 EUR', $recoveredHtml);
        self::assertStringContainsString('Aug 1, 2026', $recoveredHtml);
        self::assertStringNotContainsString('No upcoming payment', $recoveredHtml);
    }

    public function testDepositAndBalanceOrdersCrossLinkCorrectlyInAdminAndCustomerViews(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $depositOrder = new Order([
            'id' => 910,
            'invoice_no' => 'INV-910',
            'currency' => 'EUR',
            'order_items' => [
                (object) ['post_title' => 'Retreat Ticket', 'payment_type' => 'onetime'],
            ],
        ]);
        $balanceOrder = new Order([
            'id' => 911,
            'invoice_no' => 'INV-911',
            'currency' => 'EUR',
            'payment_status' => 'pending',
        ]);
        $scheduleId = $schedules->insert([
            'uuid' => 'sched-uuid-910',
            'status' => 'pending',
            'customer_id' => 55,
            'deposit_order_id' => $depositOrder->id,
            'balance_order_id' => $balanceOrder->id,
            'product_id' => 12,
            'variation_id' => 34,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'created_at_gmt' => '2026-09-01 07:30:00',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
            'config' => [
                'balance_order' => ['payable_from_gmt' => '2026-09-15 07:30:00'],
            ],
        ]);
        $depositOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $scheduleId);
        $depositOrder->updateMeta(Constants::ORDER_META_ROLE, 'deposit');
        $balanceOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $scheduleId);
        $balanceOrder->updateMeta(Constants::ORDER_META_ROLE, 'balance');

        $widgets = new OrderWidgets(
            $schedules,
            clock: new Clock(new DateTimeImmutable('2026-09-14 08:00:00', new DateTimeZone('UTC'))),
        );

        $adminDepositHtml = $widgets->renderStatus($depositOrder);
        self::assertStringNotContainsString('Not available', $adminDepositHtml);
        self::assertStringContainsString('admin.php?page=fchub-payment-plans#/schedules/sched-uuid-910', $adminDepositHtml);
        self::assertStringContainsString('admin.php?page=fluent-cart#/orders/911/view', $adminDepositHtml);
        self::assertStringContainsString('Balance order', $adminDepositHtml);
        self::assertStringNotContainsString('Original order', $adminDepositHtml);

        $adminBalanceHtml = $widgets->renderStatus($balanceOrder);
        self::assertStringContainsString('admin.php?page=fluent-cart#/orders/910/view', $adminBalanceHtml);
        self::assertStringContainsString('Original order', $adminBalanceHtml);
        self::assertStringContainsString('#INV-910', $adminBalanceHtml);

        $customerDepositHtml = $widgets->renderCustomerOrderPanel($depositOrder);
        self::assertStringNotContainsString('Original order', $customerDepositHtml);
        self::assertStringNotContainsString('From order #INV-910', $customerDepositHtml);

        $customerBalanceHtml = $widgets->renderCustomerOrderPanel($balanceOrder);
        self::assertStringContainsString('Original order', $customerBalanceHtml);
        self::assertStringContainsString('From order #INV-910', $customerBalanceHtml);
    }

    public function testFluentCartAdminWidgetSlotsRenderExpectedContractsAndSkipWhenUnrelated(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $productPlans = new ProductPlanConfigRepository($wpdb);
        $widgets = new OrderWidgets($schedules, productPlans: $productPlans, clock: $this->clock);

        // Single order page main.
        $order = new Order([
            'id' => 920,
            'currency' => 'EUR',
            'meta' => [
                Constants::ORDER_META_ROLE => 'deposit',
                Constants::ORDER_META_SNAPSHOT => [
                    'projection_mode' => 'manual_payment_link',
                    'currency' => 'EUR',
                    'balance_amount' => 15000,
                    'due_at_local' => '2026-10-01 10:00:00',
                    'due_timezone' => 'UTC',
                ],
            ],
        ]);
        $orderWidgets = $widgets->singleOrderPageMain([], ['order_id' => 920, 'order' => $order]);
        self::assertCount(1, $orderWidgets);
        self::assertSame('Payment plan', $orderWidgets[0]['title']);
        self::assertSame('Deposit and scheduled balance', $orderWidgets[0]['sub_title']);
        self::assertSame('Deposit and scheduled balance', $orderWidgets[0]['subtitle']);
        self::assertSame('html', $orderWidgets[0]['type']);
        self::assertStringContainsString('150.00 EUR', (string) $orderWidgets[0]['content']);

        // Customer page main: empty returns untouched, seeded renders table & pluralization.
        self::assertSame([], $widgets->customerPageMain([], ['customer_id' => 77]));

        new Order([
            'id' => 930,
            'invoice_no' => 'INV-930',
            'order_items' => [(object) ['post_title' => 'Masterclass Pass', 'payment_type' => 'onetime']],
        ]);
        new Order(['id' => 931, 'invoice_no' => 'INV-931']);

        $schedules->insert([
            'uuid' => 'cust-sched-77',
            'status' => 'pending',
            'customer_id' => 77,
            'deposit_order_id' => 930,
            'balance_order_id' => 931,
            'fluentcart_subscription_id' => 501,
            'product_id' => 15,
            'variation_id' => 16,
            'currency' => 'EUR',
            'product_total' => 50000,
            'deposit_amount' => 20000,
            'balance_amount' => 30000,
            'due_at_gmt' => '2026-10-15 10:00:00',
            'due_at_local' => '2026-10-15 12:00:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
        ]);

        $customerWidgets = $widgets->customerPageMain([], [
            'customer_id' => 77,
            'customer' => (object) ['id' => 77],
        ]);
        self::assertCount(1, $customerWidgets);
        self::assertSame('1 payment plan schedule', $customerWidgets[0]['subtitle']);
        self::assertStringContainsString('Masterclass Pass', (string) $customerWidgets[0]['content']);
        self::assertStringContainsString('300.00 EUR', (string) $customerWidgets[0]['content']);
        self::assertStringContainsString('#/schedules/cust-sched-77', (string) $customerWidgets[0]['content']);
        self::assertStringContainsString('#/orders/930/view', (string) $customerWidgets[0]['content']);
        self::assertStringContainsString('#/orders/931/view', (string) $customerWidgets[0]['content']);

        // Single subscription page: unlinked skipped, linked rendered.
        self::assertSame([], $widgets->singleSubscriptionPage([], ['subscription_id' => 999]));
        $subWidgets = $widgets->singleSubscriptionPage([], [
            'subscription_id' => 501,
            'subscription' => (object) ['id' => 501],
        ]);
        self::assertCount(1, $subWidgets);
        self::assertStringContainsString('300.00 EUR', (string) $subWidgets[0]['content']);
        self::assertStringContainsString('#/schedules/cust-sched-77', (string) $subWidgets[0]['content']);

        // Single product page: disabled prompt vs enabled summary card.
        $disabledProduct = $widgets->singleProductPage([], ['product_id' => 301]);
        self::assertCount(1, $disabledProduct);
        self::assertStringContainsString('Set up a payment plan', (string) $disabledProduct[0]['content']);
        self::assertStringContainsString('#/products/301/payment-plan', (string) $disabledProduct[0]['content']);

        $productPlans->save(302, PlanConfig::fromArray([
            'enabled' => true,
            'deposit_type' => 'percent',
            'deposit_percent' => 40,
            'due_rule_type' => 'relative_days',
            'relative_days' => 30,
            'collection_mode' => 'prefer_auto',
        ])->toArray());
        $enabledProduct = $widgets->singleProductPage([], ['product_id' => 302]);
        self::assertCount(1, $enabledProduct);
        self::assertStringContainsString('40%', (string) $enabledProduct[0]['content']);
        self::assertStringContainsString('30 days after purchase', (string) $enabledProduct[0]['content']);
        self::assertStringContainsString('Automatic collection', (string) $enabledProduct[0]['content']);
        self::assertStringContainsString('#/products/302/payment-plan', (string) $enabledProduct[0]['content']);
    }

    public function testOrderSnapshotRecoveryMultipliesUnitPriceByQuantityWhenRecoveringMultiUnitOrders(): void
    {
        $wpdb = new FakeWpdb();
        $wpdb->tables[$wpdb->prefix . 'fct_product_variations'] = [[
            'id' => 811,
            'post_id' => 810,
            'item_price' => 50000,
            'payment_type' => 'onetime',
            'item_status' => 'active',
        ]];
        $productPlans = new ProductPlanConfigRepository($wpdb);
        $productPlans->save(810, PlanConfig::fromArray([
            'enabled' => true,
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'balance_type' => 'remaining',
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-12-01',
            'collection_mode' => 'manual_only',
        ])->toArray());

        $recovery = new \FChubPaymentPlans\FluentCart\OrderSnapshotRecovery(
            productPlans: $productPlans,
            clock: new Clock(new DateTimeImmutable('2026-09-15 10:00:00', new DateTimeZone('UTC'))),
        );

        // Quantity 3 * 50000 unit price = 150000 total; deposit paid = 60000 -> recovered balance = 90000.
        $order = new Order([
            'id' => 9810,
            'currency' => 'EUR',
            'total_amount' => 60000,
            'order_items' => [
                (object) [
                    'post_id' => 810,
                    'object_id' => 811,
                    'quantity' => 3,
                    'line_total' => 60000,
                    'other_info' => ['fchub_payment_plan_projected' => 'yes'],
                ],
            ],
        ]);

        $resolved = $recovery->resolveForOrder($order);
        self::assertSame(150000, $resolved['snapshot']['product_total'] ?? null);
        self::assertSame(60000, $resolved['snapshot']['deposit_amount'] ?? null);
        self::assertSame(90000, $resolved['snapshot']['balance_amount'] ?? null);
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function orderWithMeta(array $meta): object
    {
        return new class ($meta) {
            /** @param array<string, mixed> $meta */
            public function __construct(private readonly array $meta)
            {
            }

            public function getMeta(string $key, mixed $default = ''): mixed
            {
                return $this->meta[$key] ?? $default;
            }
        };
    }
}
