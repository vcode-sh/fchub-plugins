<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Balance;

use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;

final class NativeBalanceOrderFactoryTest extends PluginTestCase
{
    private FakeWpdb $wpdb;

    private ScheduleRepository $schedules;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $this->schedules = new ScheduleRepository($this->wpdb);
    }

    public function testCreatesPendingNativeBalanceOrderWithSettlementMetadataAndCheckoutLink(): void
    {
        $schedule = $this->createSchedule();
        $link = $this->factory()->createOrReuseForSchedule($schedule);
        $order = $link->order();
        $updatedSchedule = $this->schedules->find((int) $schedule['id']);

        self::assertTrue($link->createdNewOrder());
        self::assertInstanceOf(Order::class, $order);
        self::assertSame('payment', $order->type);
        self::assertSame('pending', $order->status);
        self::assertSame('pending', $order->payment_status);
        self::assertSame(301, $order->customer_id);
        self::assertSame(401, $order->user_id);
        self::assertSame('EUR', $order->currency);
        self::assertSame(25000, $order->total_amount);
        self::assertSame(0, $order->total_paid);
        self::assertStringContainsString('fluent-cart=custom_checkout', $link->url());
        self::assertStringContainsString(rawurlencode($order->uuid), $link->url());
        self::assertSame((int) $order->id, $updatedSchedule['balance_order_id']);
        self::assertSame((int) $schedule['id'], $order->getMeta(Constants::ORDER_META_SCHEDULE_ID));
        self::assertSame(PaymentPlanOrderRole::Balance->value, $order->getMeta(Constants::ORDER_META_ROLE));
        self::assertSame($schedule['config']['checkout_snapshot'], $order->getMeta(Constants::ORDER_META_SNAPSHOT));
        self::assertSame((int) $order->id, OrderItem::$records[0]['order_id']);
        self::assertSame(100, OrderItem::$records[0]['post_id']);
        self::assertSame(200, OrderItem::$records[0]['object_id']);
        self::assertArrayNotHasKey('is_custom', OrderItem::$records[0]);
        self::assertTrue(OrderItem::$records[0]['other_info']['is_custom']);
        self::assertSame('yes', OrderItem::$records[0]['other_info']['fchub_payment_plan_balance'][Constants::BALANCE_ORDER_SETTLEMENT_KEY]);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $updatedSchedule['config']['balance_order']['precreated_at_gmt']);
        self::assertSame('2026-09-15 07:30:00', $updatedSchedule['config']['balance_order']['payable_from_gmt']);
        self::assertSame([
            'schedule_id' => (int) $schedule['id'],
            'amount' => 25000,
            'currency' => 'EUR',
            'due_at_gmt' => '2026-09-15 07:30:00',
        ], $order->getMeta(Constants::BALANCE_ORDER_META_CHECKOUT));
    }

    public function testReusesUnpaidBalanceOrderIdempotentlyAndJsonEncodesOtherInfo(): void
    {
        $schedule = $this->createSchedule();
        $factory = $this->factory();

        $first = $factory->createOrReuseForSchedule($schedule);
        $second = $factory->createOrReuseForSchedule($this->schedules->find((int) $schedule['id']));

        self::assertFalse($second->createdNewOrder());
        self::assertSame($first->order()->id, $second->order()->id);
        self::assertSame($first->url(), $second->url());
        self::assertCount(1, Order::$records);

        $otherInfo = OrderItem::$records[0]['other_info'] ?? null;
        self::assertIsString($otherInfo);
        $decoded = json_decode($otherInfo, true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['is_custom']);
        self::assertSame('yes', $decoded['fchub_payment_plan_balance'][Constants::BALANCE_ORDER_SETTLEMENT_KEY]);
    }

    public function testRejectsPaidScheduleWithDomainException(): void
    {
        $schedule = $this->createSchedule([
            'status' => ScheduleStatus::Paid->value,
            'collection_engine' => 'fluentcart_subscription',
            'native_renewal_order_id' => 778,
            'paid_at_gmt' => '2026-09-15 08:00:00',
        ]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('paid');

        $this->factory()->createOrReuseForSchedule($schedule);
    }

    public function testInheritsOrderModeAndTaxBehaviorFromDepositOrderOrTaxSettingsFallback(): void
    {
        // Deposit order with test mode + exclusive tax (tax_behavior = 1).
        new Order([
            'id' => 995,
            'uuid' => 'deposit-order-995',
            'mode' => 'test',
            'tax_behavior' => 1,
            'payment_status' => 'paid',
        ]);
        $exclusive = $this->factory()->createOrReuseForSchedule($this->createSchedule([
            'uuid' => 'schedule-exclusive-tax',
            'deposit_order_id' => 995,
        ]));
        self::assertSame('test', $exclusive->order()->mode);
        self::assertSame(1, $exclusive->order()->tax_behavior);

        // Deposit order with inclusive tax (tax_behavior = 2).
        new Order([
            'id' => 996,
            'uuid' => 'deposit-order-996',
            'mode' => 'live',
            'tax_behavior' => 2,
            'payment_status' => 'paid',
        ]);
        $inclusive = $this->factory()->createOrReuseForSchedule($this->createSchedule([
            'uuid' => 'schedule-inclusive-tax',
            'deposit_order_id' => 996,
        ]));
        self::assertSame(2, $inclusive->order()->tax_behavior);

        // Missing deposit order falls back to FluentCart tax configuration option.
        update_option('fluent_cart_tax_configuration_settings', [
            'enable_tax' => 'yes',
            'tax_inclusion' => 'excluded',
        ]);
        $fallbackExclusive = $this->factory()->createOrReuseForSchedule($this->createSchedule([
            'uuid' => 'schedule-fallback-exclusive',
            'deposit_order_id' => 1991,
        ]));
        self::assertSame(1, $fallbackExclusive->order()->tax_behavior);

        update_option('fluent_cart_tax_configuration_settings', [
            'enable_tax' => 'yes',
            'tax_inclusion' => 'included',
        ]);
        $fallbackInclusive = $this->factory()->createOrReuseForSchedule($this->createSchedule([
            'uuid' => 'schedule-fallback-inclusive',
            'deposit_order_id' => 1992,
        ]));
        self::assertSame(2, $fallbackInclusive->order()->tax_behavior);

        update_option('fluent_cart_tax_configuration_settings', [
            'enable_tax' => 'no',
            'tax_inclusion' => 'excluded',
        ]);
        $fallbackDisabled = $this->factory()->createOrReuseForSchedule($this->createSchedule([
            'uuid' => 'schedule-fallback-disabled',
            'deposit_order_id' => 1993,
        ]));
        self::assertSame(0, $fallbackDisabled->order()->tax_behavior);
    }

    public function testReusesExclusiveTaxBalanceOrderWhenTotalEqualsSubtotalPlusTaxAndRejectsMismatchedTotals(): void
    {
        $schedule = $this->createSchedule([
            'uuid' => 'schedule-exclusive-reuse',
            'deposit_order_id' => 2010,
            'balance_amount' => 25000,
        ]);
        $factory = $this->factory();

        $first = $factory->createOrReuseForSchedule($schedule);
        $order = $first->order();

        // Simulate FluentCart applying 23% exclusive VAT (5750) at checkout: subtotal=25000, tax_total=5750, total_amount=30750.
        $order->subtotal = 25000;
        $order->tax_total = 5750;
        $order->total_amount = 30750;

        $reused = $factory->createOrReuseForSchedule($this->schedules->find((int) $schedule['id']));
        self::assertFalse($reused->createdNewOrder(), 'Exclusive-tax balance order with subtotal + tax_total == total_amount must be reused.');
        self::assertSame($order->id, $reused->order()->id);

        // Tampered / inconsistent total_amount (does not match balance_amount or subtotal + tax_total) must NOT be reused.
        $order->total_amount = 31000;
        $minted = $factory->createOrReuseForSchedule($this->schedules->find((int) $schedule['id']));
        self::assertTrue($minted->createdNewOrder(), 'Mismatched total_amount must trigger minting a fresh balance order.');
        self::assertNotSame($order->id, $minted->order()->id);
        self::assertSame(25000, $minted->order()->total_amount);

        // Zero tax_total with mismatched total_amount must also NOT be reused.
        $minted->order()->subtotal = 25000;
        $minted->order()->tax_total = 0;
        $minted->order()->total_amount = 26000;
        $mintedAgain = $factory->createOrReuseForSchedule($this->schedules->find((int) $schedule['id']));
        self::assertTrue($mintedAgain->createdNewOrder());
        self::assertNotSame($minted->order()->id, $mintedAgain->order()->id);
    }

    public function testDoesNotReuseCanceledFailedOrRefundedBalanceOrders(): void
    {
        $schedule = $this->createSchedule();
        $factory = $this->factory();

        $first = $factory->createOrReuseForSchedule($schedule);
        $first->order()->status = 'canceled';
        $first->order()->payment_status = 'failed';

        $second = $factory->createOrReuseForSchedule($this->schedules->find((int) $schedule['id']));
        self::assertTrue($second->createdNewOrder());
        self::assertNotSame($first->order()->id, $second->order()->id);

        $second->order()->payment_status = 'refunded';
        $third = $factory->createOrReuseForSchedule($this->schedules->find((int) $schedule['id']));
        self::assertTrue($third->createdNewOrder());
        self::assertNotSame($second->order()->id, $third->order()->id);
    }

    private function factory(): NativeBalanceOrderFactory
    {
        return new NativeBalanceOrderFactory($this->schedules);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function createSchedule(array $overrides = []): array
    {
        $id = $this->schedules->insert(array_replace_recursive([
            'uuid' => 'schedule-manual-balance',
            'status' => ScheduleStatus::Pending->value,
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => 991,
            'product_id' => 100,
            'variation_id' => 200,
            'plan_kind' => 'event',
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
            'expires_at_gmt' => '2026-09-16 07:30:00',
            'config' => [
                'checkout_snapshot' => [
                    'fingerprint' => 'phase-4-balance-snapshot',
                    'product_id' => 100,
                    'variation_id' => 200,
                    'balance_amount' => 25000,
                    'currency' => 'EUR',
                    'product_profile' => [
                        'allow_early_payment' => false,
                        'payment_link_ttl_days' => 30,
                    ],
                ],
            ],
        ], $overrides));

        $schedule = $this->schedules->find($id);
        self::assertNotNull($schedule);

        return $schedule;
    }
}
