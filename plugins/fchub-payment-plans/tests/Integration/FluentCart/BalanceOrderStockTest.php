<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\FluentCart;

use FChubPaymentPlans\Bootstrap\Modules\CheckoutModule;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Bootstrap\Services;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;
use PHPUnit\Framework\Attributes\DataProvider;

final class BalanceOrderStockTest extends PluginTestCase
{
    private const HELD_BY_DEPOSIT = [
        'held_by_deposit_order' => ['committed' => 1],
        7 => ['on_hold' => 0, 'committed' => 0],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $container = new ServiceContainer();
        Services::register($container);
        (new CheckoutModule())->register($container);
    }

    #[DataProvider('stockEvents')]
    public function testBalanceOrderIsRecordedAsHoldingNothingBeforeFluentCartCountsStock(string $event): void
    {
        foreach (['balance', 'renewal_balance'] as $role) {
            $order = $this->order($role);
            $seenByFluentCart = null;
            $GLOBALS['_fchub_payment_plans_test_actions'][$event][] = [
                'callback' => static function () use ($order, &$seenByFluentCart): void {
                    $seenByFluentCart = $order->getMeta('stock_movement');
                },
                'priority' => 10,
                'acceptedArgs' => 1,
            ];

            do_action($event, ['order' => $order]);

            self::assertEquals(self::HELD_BY_DEPOSIT, $seenByFluentCart);
        }
    }

    /**
     * @return list<array{string}>
     */
    public static function stockEvents(): array
    {
        return [
            ['fluent_cart/order_created'],
            ['fluent_cart/order_paid'],
            ['fluent_cart/order_status_changed'],
            ['fluent_cart/shipping_status_changed'],
            ['fluent_cart/order_refunded'],
        ];
    }

    public function testDepositAndOrdinaryOrdersAreLeftToFluentCart(): void
    {
        foreach (['deposit', ''] as $role) {
            $order = $this->order($role);
            do_action('fluent_cart/order_created', ['order' => $order]);
            self::assertNull($order->getMeta('stock_movement'));
        }
    }

    public function testUnitsABalanceOrderTookBeforeTheUpdateStayOnRecordSoThatFluentCartCanReturnThem(): void
    {
        $order = $this->order('balance');
        $order->updateMeta('stock_movement', [7 => ['on_hold' => 1]]);

        do_action('fluent_cart/order_status_changed', ['order' => $order, 'new_status' => 'canceled']);

        self::assertSame([7 => ['on_hold' => 1]], $order->getMeta('stock_movement'));
    }

    private function order(string $role): Order
    {
        $order = new Order(['id' => 70, 'order_items' => [(object) ['id' => 7, 'object_id' => 200]]]);
        if ($role !== '') {
            $order->updateMeta(Constants::ORDER_META_ROLE, $role);
        }

        return $order;
    }
}
