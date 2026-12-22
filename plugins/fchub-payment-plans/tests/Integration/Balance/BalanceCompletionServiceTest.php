<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Balance;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Balance\BalanceCompletionService;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Balance\NativeBalancePaymentLinkGuard;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\NativeBalancePaymentHooks;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;

final class BalanceCompletionServiceTest extends PluginTestCase
{
    private FakeWpdb $wpdb;
    private ScheduleRepository $schedules;
    private EventRepository $events;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $this->schedules = new ScheduleRepository($this->wpdb);
        $this->events = new EventRepository($this->wpdb);
    }

    public function testMarksSchedulePaidOnceAndIgnoresDuplicatePaymentCallbacks(): void
    {
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'paid-buyer@example.com'];
        [$schedule, $balanceOrder] = $this->scheduleAndOrder();
        $service = new BalanceCompletionService($this->schedules, $this->events);

        self::assertTrue($service->recordPaidBalanceOrder($balanceOrder, (object) ['id' => 7001], '2026-09-15 08:00:00'));
        self::assertFalse($service->recordPaidBalanceOrder($balanceOrder, (object) ['id' => 7002], '2026-09-15 08:05:00'));

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::Paid->value, $updated['status']);
        self::assertSame(7001, $updated['balance_transaction_id']);
        self::assertSame('2026-09-15 08:00:00', $updated['paid_at_gmt']);
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertSame('paid-buyer@example.com', $GLOBALS['_fchub_payment_plans_test_mail'][0]['to']);
        self::assertStringContainsString('250.00 EUR', $GLOBALS['_fchub_payment_plans_test_mail'][0]['message']);
    }

    public function testRejectsUnpaidUnlinkedUnderpaidWrongRoleAndTerminalSchedules(): void
    {
        [$schedule, $balanceOrder] = $this->scheduleAndOrder();
        $service = new BalanceCompletionService($this->schedules, $this->events);

        $unpaid = $this->cloneOrder($balanceOrder, ['id' => 901, 'payment_status' => 'pending', 'total_paid' => 0]);
        $unlinked = $this->cloneOrder($balanceOrder, ['id' => 902]);
        $unlinked->updateMeta(Constants::ORDER_META_SCHEDULE_ID, 999999);
        $underpaid = $this->cloneOrder($balanceOrder, ['id' => 903, 'payment_status' => 'paid', 'total_paid' => 24999]);
        $depositRole = $this->cloneOrder($balanceOrder, ['id' => 905, 'payment_status' => 'paid', 'total_paid' => 25000]);
        $depositRole->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Deposit->value);

        $canceled = $this->cloneOrder($balanceOrder, ['id' => 904, 'payment_status' => 'paid', 'total_paid' => 25000]);
        $canceledScheduleId = $this->schedules->insert(array_replace($this->baseSchedule(), [
            'uuid' => 'schedule-canceled',
            'deposit_order_id' => 992,
            'balance_order_id' => 904,
            'status' => ScheduleStatus::Canceled->value,
        ]));
        $canceled->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $canceledScheduleId);

        foreach ([$unpaid, $unlinked, $underpaid, $depositRole, $canceled] as $order) {
            self::assertFalse($service->recordPaidBalanceOrder($order, (object) ['id' => 7009], '2026-09-15 08:00:00'));
        }

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::Pending->value, $updated['status']);
        self::assertNull($updated['balance_transaction_id']);
        self::assertNull($updated['paid_at_gmt']);
        self::assertSame(ScheduleStatus::Canceled->value, $this->schedules->find($canceledScheduleId)['status']);
    }

    public function testConfirmedPaymentSettlesAnExpiredScheduleAndStopsItsLinkedSubscription(): void
    {
        [$schedule, $balanceOrder] = $this->scheduleAndOrder();
        $subscription = new Subscription(['id' => 801, 'status' => 'active']);
        $this->schedules->update((int) $schedule['id'], [
            'status' => ScheduleStatus::Expired->value,
            'fluentcart_subscription_id' => 801,
        ]);
        $service = new BalanceCompletionService($this->schedules, $this->events);

        self::assertTrue($service->recordPaidBalanceOrder($balanceOrder, (object) ['id' => 7001], '2026-12-15 08:00:00'));

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::Paid->value, $updated['status']);
        self::assertSame('2026-12-15 08:00:00', $updated['paid_at_gmt']);
        self::assertSame('canceled', $subscription->status);
        self::assertSame('canceled', $updated['native_subscription_status']);
    }

    public function testConfirmedPaymentStillSettlesWhenTheSubscriptionCannotBeCanceledAndTellsStaff(): void
    {
        [$schedule, $balanceOrder] = $this->scheduleAndOrder();
        $subscription = new Subscription(['id' => 802, 'status' => 'active']);
        $subscription->cancelRemoteError = new \WP_Error('gateway_error', 'Gateway timeout');
        $this->schedules->update((int) $schedule['id'], ['fluentcart_subscription_id' => 802]);
        $service = new BalanceCompletionService($this->schedules, $this->events);

        self::assertTrue($service->recordPaidBalanceOrder($balanceOrder, (object) ['id' => 7001], '2026-09-15 08:00:00'));

        self::assertSame(ScheduleStatus::Paid->value, $this->schedules->find((int) $schedule['id'])['status']);
        self::assertContains('subscription_cancel_failed', array_column($this->events->listForSchedule((int) $schedule['id']), 'event_type'));
    }

    /**
     * FluentCart lets a "failed" order be paid again, so a checkout left open must be refused once the plan is closed.
     */
    public function testAnOpenCheckoutCannotPayAClosedPlanButCanStillPayAnExpiredOne(): void
    {
        [$schedule, $balanceOrder] = $this->scheduleAndOrder();
        $hooks = new NativeBalancePaymentHooks(
            $this->schedules,
            $this->events,
            new Clock(new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('UTC'))),
            new NativeBalanceOrderFactory($this->schedules),
            new NativeBalancePaymentLinkGuard($this->schedules),
            new BalanceCompletionService($this->schedules, $this->events),
        );
        CartHelper::$cart = (object) ['order_id' => $balanceOrder->id];

        $expected = [
            ScheduleStatus::Pending->value => true,
            ScheduleStatus::Expired->value => true,
            ScheduleStatus::Paid->value => false,
            ScheduleStatus::Canceled->value => false,
        ];
        foreach ($expected as $status => $allowed) {
            $this->schedules->update((int) $schedule['id'], ['status' => $status]);
            $result = $hooks->refuseClosedPlanCheckout(true);
            self::assertSame($allowed, $result === true, $status);
            self::assertSame(! $allowed, $result instanceof \WP_Error, $status);
        }

        // The plan moved on to a newer balance order; paying the old one would charge twice.
        $this->schedules->update((int) $schedule['id'], ['status' => ScheduleStatus::Pending->value, 'balance_order_id' => 999]);
        self::assertInstanceOf(\WP_Error::class, $hooks->refuseClosedPlanCheckout(true));

        // Other checkouts and earlier refusals pass through.
        $refusal = new \WP_Error('other', 'Other');
        self::assertSame($refusal, $hooks->refuseClosedPlanCheckout($refusal));
        CartHelper::$cart = (object) ['order_id' => null];
        self::assertTrue($hooks->refuseClosedPlanCheckout(true));
        CartHelper::$cart = null;
        self::assertTrue($hooks->refuseClosedPlanCheckout(true));
    }

    public function testCancelUnpaidBalanceOrderCancelsPendingOrderAndNeverCancelsPaidOrder(): void
    {
        $service = new BalanceCompletionService($this->schedules, $this->events);

        $pendingOrder = new Order([
            'id' => 920,
            'status' => 'pending',
            'payment_status' => 'pending',
            'type' => 'payment',
            'total_amount' => 25000,
            'total_paid' => 0,
        ]);
        $pendingId = $this->schedules->insert(array_replace($this->baseSchedule(), [
            'uuid' => 'sched-cancel-pending',
            'deposit_order_id' => 995,
            'balance_order_id' => 920,
        ]));
        $pendingOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $pendingId);
        $pendingOrder->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);

        $result = $service->cancelUnpaidBalanceOrder($this->schedules->find($pendingId), 'admin_canceled');
        self::assertSame('canceled', $pendingOrder->status);
        self::assertSame('failed', $pendingOrder->payment_status);
        self::assertNotSame('', $result);

        // Already-paid balance order MUST NOT be canceled.
        $paidOrder = new Order([
            'id' => 921,
            'status' => 'completed',
            'payment_status' => 'paid',
            'type' => 'payment',
            'total_amount' => 25000,
            'total_paid' => 25000,
        ]);
        $paidId = $this->schedules->insert(array_replace($this->baseSchedule(), [
            'uuid' => 'sched-skip-paid',
            'deposit_order_id' => 996,
            'balance_order_id' => 921,
        ]));
        $paidOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $paidId);
        $paidOrder->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);

        $service->cancelUnpaidBalanceOrder($this->schedules->find($paidId), 'admin_canceled');
        self::assertSame('completed', $paidOrder->status);
        self::assertSame('paid', $paidOrder->payment_status);
    }

    public function testFullRefundOnPaidBalanceOrderLogsEventAndReopensManualCollectionIdempotently(): void
    {
        [$schedule, $balanceOrder] = $this->scheduleAndOrder();
        $service = new BalanceCompletionService($this->schedules, $this->events);
        $hooks = new NativeBalancePaymentHooks(
            $this->schedules,
            $this->events,
            new Clock(new DateTimeImmutable('2026-09-16 10:00:00', new DateTimeZone('UTC'))),
            new NativeBalanceOrderFactory($this->schedules),
            new NativeBalancePaymentLinkGuard($this->schedules),
            $service,
        );
        $hooks->register();

        $service->recordPaidBalanceOrder($balanceOrder, (object) ['id' => 7001], '2026-09-15 08:00:00');
        self::assertSame(ScheduleStatus::Paid->value, $this->schedules->find((int) $schedule['id'])['status']);

        do_action('fluent_cart/order_fully_refunded', ['order' => $balanceOrder]);
        do_action('fluent_cart/order_fully_refunded', ['order' => $balanceOrder]);

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::ManualRequired->value, $updated['status']);
        self::assertNull($updated['paid_at_gmt']);
        self::assertNull($updated['balance_transaction_id']);

        $refundEvents = array_values(array_filter(
            $this->events->listForSchedule((int) $schedule['id']),
            static fn (array $event): bool => (string) ($event['event_type'] ?? '') === 'balance_order_refunded',
        ));
        self::assertCount(1, $refundEvents);
        self::assertSame($balanceOrder->id, $refundEvents[0]['context']['order_id']);
    }

    /**
     * @return array{0: array<string, mixed>, 1: Order}
     */
    private function scheduleAndOrder(): array
    {
        $order = new Order([
            'id' => 900,
            'customer_id' => 301,
            'user_id' => 401,
            'uuid' => 'balance-order-900',
            'status' => 'processing',
            'payment_status' => 'paid',
            'type' => 'payment',
            'currency' => 'EUR',
            'total_amount' => 25000,
            'total_paid' => 25000,
        ]);
        $id = $this->schedules->insert($this->baseSchedule());
        $schedule = $this->schedules->find($id);
        self::assertNotNull($schedule);
        $order->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $id);
        $order->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);

        return [$schedule, $order];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function cloneOrder(Order $order, array $overrides = []): Order
    {
        $clone = new Order(array_replace([
            'id' => $order->id,
            'customer_id' => $order->customer_id,
            'user_id' => $order->user_id,
            'uuid' => $order->uuid . '-clone',
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'type' => $order->type,
            'currency' => $order->currency,
            'total_amount' => $order->total_amount,
            'total_paid' => $order->total_paid,
        ], $overrides));
        $clone->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $order->getMeta(Constants::ORDER_META_SCHEDULE_ID));
        $clone->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);

        return $clone;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseSchedule(): array
    {
        return [
            'uuid' => 'schedule-balance-completion',
            'status' => ScheduleStatus::Pending->value,
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => 991,
            'balance_order_id' => 900,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_engine' => 'native_payment_link',
        ];
    }
}
