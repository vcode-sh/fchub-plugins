<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Schedule\DepositScheduleCreator;
use FChubPaymentPlans\Domain\Schedule\ScheduleJobScheduler;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatePolicy;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\DepositScheduleHooks;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;

final class DepositScheduleHooksTest extends PluginTestCase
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

    public function testPaidDepositCreatesOneScheduleAndDuplicatePaymentEventsAreIdempotent(): void
    {
        $this->registerHooks();
        $snapshot = $this->checkoutSnapshot();
        $order = $this->depositOrder($snapshot, ['id' => 991, 'uuid' => 'order-991']);

        $this->captureDraftOrder($order, $snapshot);
        do_action('fluent_cart/order_paid_done', [
            'order' => $order,
            'transaction' => (object) ['id' => 7001],
        ]);

        $schedule = $this->scheduleForOrder($order);
        $actionsAfterFirstPaidEvent = $this->scheduledActions();

        self::assertSame(1, $this->scheduleRowCount());
        self::assertSame(ScheduleStatus::Pending->value, $schedule['status']);
        self::assertSame($order->id, $schedule['deposit_order_id']);
        self::assertSame(45000, $schedule['product_total']);
        self::assertSame(20000, $schedule['deposit_amount']);
        self::assertSame(25000, $schedule['balance_amount']);
        self::assertSame('2026-09-15 10:00:00', $schedule['due_at_gmt']);
        self::assertSame('2026-09-15 12:00:00', $schedule['due_at_local']);
        self::assertSame($schedule['id'], $order->getMeta(Constants::ORDER_META_SCHEDULE_ID));
        self::assertSame('deposit', $order->getMeta(Constants::ORDER_META_ROLE));
        self::assertNotSame([], $actionsAfterFirstPaidEvent);

        do_action('fluent_cart/order_paid_done', [
            'order' => $order,
            'transaction' => (object) ['id' => 7002],
        ]);

        self::assertSame(1, $this->scheduleRowCount());
        self::assertSame($schedule['id'], $this->scheduleForOrder($order)['id']);
        self::assertSame($actionsAfterFirstPaidEvent, $this->scheduledActions());
        self::assertArrayNotHasKey('fluent_cart/payments/after_payment_paid', $GLOBALS['_fchub_payment_plans_test_actions']);
    }

    public function testNonPaymentPlanOrderDoesNotCreateScheduleOrPolluteOrderMeta(): void
    {
        $this->registerHooks();
        $regularOrder = new Order([
            'id' => 880,
            'uuid' => 'regular-880',
            'payment_status' => 'paid',
            'total_amount' => 10000,
            'total_paid' => 10000,
        ]);

        do_action('fluent_cart/order_paid_done', ['order' => $regularOrder]);

        self::assertSame(0, $this->scheduleRowCount());
        self::assertSame('', $regularOrder->getMeta(Constants::ORDER_META_SCHEDULE_ID, ''));
        self::assertSame('', $regularOrder->getMeta(Constants::ORDER_META_ROLE, ''));
    }

    public function testNativeSubscriptionScheduleLinksSubscriptionIdentity(): void
    {
        $this->registerHooks();
        $snapshot = $this->checkoutSnapshot([
            'collection_mode' => 'prefer_auto',
            'projection_mode' => 'native_subscription',
            'payment_method' => 'stripe',
            'gateway_supports_subscriptions' => true,
        ]);
        $order = $this->depositOrder($snapshot, [
            'id' => 992,
            'uuid' => 'order-992',
            'type' => 'subscription',
        ]);
        $subscription = new Subscription([
            'id' => 501,
            'uuid' => 'sub-501-uuid',
            'status' => 'active',
            'parent_order_id' => $order->id,
            'customer_id' => $order->customer_id,
        ]);

        $this->captureDraftOrder($order, $snapshot);
        do_action('fluent_cart/order_paid_done', [
            'order' => $order,
            'subscription' => $subscription,
            'transaction' => (object) ['id' => 7003],
        ]);
        do_action('fluent_cart/subscription_activated', [
            'order' => $order,
            'subscription' => $subscription,
            'customer' => $order->customer,
        ]);

        $schedule = $this->scheduleForOrder($order);
        self::assertSame(ScheduleStatus::AutoScheduled->value, $schedule['status']);
        self::assertSame(501, $schedule['fluentcart_subscription_id']);
        self::assertSame('sub-501-uuid', $schedule['native_subscription_uuid']);
        self::assertSame('fluentcart_subscription', $schedule['collection_engine']);
        self::assertSame($schedule['id'], $subscription->getMeta(Constants::ORDER_META_SCHEDULE_ID));
    }

    public function testEarlyPaymentAndImmediateLatePurchasePrecreateBalanceOrdersCorrectly(): void
    {
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'late-buyer@example.com'];
        $this->registerHooks();

        // Early payment allowed -> precreates balance order payable from created_at_gmt, stays Pending.
        $earlySnapshot = $this->checkoutSnapshot(['allow_early_payment' => true]);
        $earlyOrder = $this->depositOrder($earlySnapshot, ['id' => 998, 'uuid' => 'order-998']);
        $this->captureDraftOrder($earlyOrder, $earlySnapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $earlyOrder, 'transaction' => (object) ['id' => 7004]]);

        $earlySchedule = $this->scheduleForOrder($earlyOrder);
        self::assertSame(ScheduleStatus::Pending->value, $earlySchedule['status']);
        self::assertGreaterThan(0, (int) $earlySchedule['balance_order_id']);
        self::assertSame($earlySchedule['created_at_gmt'], $earlySchedule['config']['balance_order']['payable_from_gmt']);

        // Immediate late purchase -> ManualRequired + balance order + immediate payment link email.
        $lateSnapshot = $this->checkoutSnapshot([
            'projection_mode' => 'immediate_manual_payment_link',
            'late_purchase_policy' => 'deposit_with_immediate_balance_link',
            'due_at_gmt' => '2026-04-01 07:30:00',
            'due_at_local' => '2026-04-01 09:30:00',
            'due_rule_value' => '2026-04-01',
            'late_purchase' => [
                'late' => true,
                'policy' => 'deposit_with_immediate_balance_link',
                'action' => 'create_immediate_balance_link',
            ],
        ]);
        $lateOrder = $this->depositOrder($lateSnapshot, ['id' => 995, 'uuid' => 'order-995']);
        $this->captureDraftOrder($lateOrder, $lateSnapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $lateOrder, 'transaction' => (object) ['id' => 7009]]);

        $lateSchedule = $this->scheduleForOrder($lateOrder);
        self::assertSame(ScheduleStatus::ManualRequired->value, $lateSchedule['status']);
        self::assertGreaterThan(0, (int) $lateSchedule['balance_order_id']);
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertSame('late-buyer@example.com', $GLOBALS['_fchub_payment_plans_test_mail'][0]['to']);
    }

    public function testFullPaymentAndBalanceSettlementOrdersNeverCreateNewSchedules(): void
    {
        $this->registerHooks();

        $fullSnapshot = $this->checkoutSnapshot([
            'projection_mode' => 'full_payment',
            'deposit_amount' => 45000,
            'balance_amount' => 0,
        ]);
        $fullOrder = $this->depositOrder($fullSnapshot, ['id' => 996, 'uuid' => 'order-996', 'total_amount' => 45000, 'total_paid' => 45000]);
        $this->captureDraftOrder($fullOrder, $fullSnapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $fullOrder]);

        self::assertSame(0, $this->scheduleRowCount());
        self::assertSame($fullSnapshot, $fullOrder->getMeta(Constants::ORDER_META_SNAPSHOT));
        self::assertSame('', $fullOrder->getMeta(Constants::ORDER_META_SCHEDULE_ID, ''));

        $balanceOrder = $this->depositOrder($this->checkoutSnapshot(), ['id' => 999, 'uuid' => 'order-999', 'total_paid' => 25000]);
        $balanceOrder->updateMeta(Constants::ORDER_META_ROLE, 'balance');
        $balanceOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, 8);
        do_action('fluent_cart/order_paid_done', ['order' => $balanceOrder, 'transaction' => (object) ['id' => 7005]]);

        self::assertSame(0, $this->scheduleRowCount());
        self::assertSame('balance', $balanceOrder->getMeta(Constants::ORDER_META_ROLE));
        self::assertSame(8, $balanceOrder->getMeta(Constants::ORDER_META_SCHEDULE_ID));
    }

    public function testManualSubscriptionFallbackSwitchesPreferAutoScheduleToManualPaymentLink(): void
    {
        $this->registerHooks();
        $snapshot = $this->checkoutSnapshot([
            'collection_mode' => 'prefer_auto',
            'projection_mode' => 'native_subscription',
            'payment_method' => 'redsys',
            'gateway_supports_subscriptions' => true,
        ]);
        $order = $this->depositOrder($snapshot, ['id' => 1001, 'uuid' => 'order-1001', 'payment_method' => 'redsys']);
        $subscription = (object) ['id' => 501, 'uuid' => 'sub-501', 'status' => 'active', 'collection_method' => 'manual'];

        $this->captureDraftOrder($order, $snapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $order, 'transaction' => (object) ['id' => 7010]]);
        do_action('fluent_cart/subscription_activated', ['order' => $order, 'subscription' => $subscription]);

        $schedule = $this->scheduleForOrder($order);
        self::assertSame('native_payment_link', $schedule['collection_engine']);
        self::assertSame(ScheduleStatus::ManualRequired->value, $schedule['status']);
        self::assertGreaterThan(0, (int) $schedule['balance_order_id']);
    }

    public function testDraftCaptureFallsBackToProjectedCartItemSnapshotAndPreventsShippingDoubleChargeIdempotently(): void
    {
        $this->registerHooks();
        $snapshot = $this->checkoutSnapshot([
            'collection_mode' => 'prefer_auto',
            'projection_mode' => 'native_subscription',
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
        ]);
        $order = $this->depositOrder($snapshot, [
            'id' => 1012,
            'uuid' => 'order-1012',
            'shipping_total' => 1500,
            'shipping_tax' => 0,
            'tax_behavior' => 0,
        ]);
        $subscription = new Subscription([
            'id' => 612,
            'parent_order_id' => 1012,
            'recurring_total' => 26500,
            'recurring_amount' => 26500,
            'signup_fee' => 20000,
        ]);

        // Empty checkout_data forces fallback to cart_items[0].other_info.fchub_payment_plan.
        $payload = [
            'order' => $order,
            'cart' => (object) ['checkout_data' => []],
            'cart_items' => [[
                'other_info' => [
                    'fchub_payment_plan' => $snapshot,
                    'fchub_payment_plan_projected' => 'yes',
                ],
            ]],
        ];

        do_action('fluent_cart/order/after_items_calculated', $payload);
        do_action('fluent_cart/order/after_items_calculated', $payload);

        self::assertSame($snapshot, $order->getMeta(Constants::ORDER_META_SNAPSHOT));
        self::assertSame('deposit', $order->getMeta(Constants::ORDER_META_ROLE));
        self::assertSame(25000, $subscription->recurring_total);
        self::assertSame(25000, $subscription->recurring_amount);
        self::assertSame(21500, $subscription->signup_fee);
    }

    public function testDepositFullRefundAndCancellationCancelScheduleAndRemoteSubscription(): void
    {
        $this->registerHooks();

        $refundedOrder = $this->depositOrder($this->checkoutSnapshot(), ['id' => 993, 'uuid' => 'order-993']);
        $this->captureDraftOrder($refundedOrder, $this->checkoutSnapshot());
        do_action('fluent_cart/order_paid_done', ['order' => $refundedOrder]);
        do_action('fluent_cart/order_fully_refunded', ['order' => $refundedOrder, 'refunded_amount' => 20000, 'type' => 'full']);

        $refundedSchedule = $this->scheduleForOrder($refundedOrder);
        self::assertSame(ScheduleStatus::Canceled->value, $refundedSchedule['status']);
        self::assertNotNull($refundedSchedule['canceled_at_gmt']);

        // Canceled via order_status_changed_to_canceled also cancels linked active subscription without firing loops.
        $autoSnapshot = $this->checkoutSnapshot([
            'collection_mode' => 'prefer_auto',
            'projection_mode' => 'native_subscription',
            'payment_method' => 'stripe',
            'gateway_supports_subscriptions' => true,
        ]);
        $canceledOrder = $this->depositOrder($autoSnapshot, ['id' => 1010, 'uuid' => 'order-1010']);
        $subscription = new Subscription([
            'id' => 610,
            'uuid' => 'sub-610',
            'status' => 'active',
            'parent_order_id' => 1010,
        ]);
        $this->captureDraftOrder($canceledOrder, $autoSnapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $canceledOrder, 'subscription' => $subscription]);
        do_action('fluent_cart/order_status_changed_to_canceled', ['order' => $canceledOrder]);

        $canceledSchedule = $this->scheduleForOrder($canceledOrder);
        self::assertSame(ScheduleStatus::Canceled->value, $canceledSchedule['status']);
        self::assertSame('canceled', $subscription->status);
        self::assertCount(1, $subscription->remoteCancelCalls);
        self::assertFalse($subscription->remoteCancelCalls[0]['fire_hooks']);

        // When remote subscription cancel FAILS on deposit refund, schedule moves to failed (not silently canceled).
        $GLOBALS['_fchub_payment_plans_test_mail'] = [];
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'fail-cancel@example.com'];
        $failOrder = $this->depositOrder($autoSnapshot, ['id' => 1015, 'uuid' => 'order-1015']);
        $failingSub = new Subscription([
            'id' => 615,
            'uuid' => 'sub-615',
            'status' => 'active',
            'parent_order_id' => 1015,
        ]);
        $failingSub->cancelRemoteError = new \WP_Error('gateway_error', 'Unable to reach Stripe');
        $this->captureDraftOrder($failOrder, $autoSnapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $failOrder, 'subscription' => $failingSub]);
        do_action('fluent_cart/order_fully_refunded', ['order' => $failOrder, 'refunded_amount' => 20000, 'type' => 'full']);

        $failedSchedule = $this->scheduleForOrder($failOrder);
        self::assertSame(ScheduleStatus::Failed->value, $failedSchedule['status']);
        self::assertCount(0, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertContains(
            'subscription_cancel_failed',
            array_column($this->events->listForSchedule((int) $failedSchedule['id']), 'event_type'),
        );
        self::assertFalse(as_has_scheduled_action(
            Constants::ACTION_PROCESS_DUE,
            ['schedule_uuid' => (string) $failedSchedule['uuid']],
            Constants::ACTION_GROUP,
        ));

        // Locked schedule prevents handleSubscriptionActivated from overwriting a concurrent cancel/refund.
        $lockedOrder = $this->depositOrder($autoSnapshot, ['id' => 1016, 'uuid' => 'order-1016']);
        $this->captureDraftOrder($lockedOrder, $autoSnapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $lockedOrder]);
        $lockedSchedule = $this->scheduleForOrder($lockedOrder);
        $this->schedules->update((int) $lockedSchedule['id'], [
            'status' => ScheduleStatus::Pending->value,
            'locked_at_gmt' => '2026-04-24 09:59:00',
            'lock_token' => 'concurrent-cancel-worker',
        ]);
        do_action('fluent_cart/subscription_activated', [
            'order' => $lockedOrder,
            'subscription' => new Subscription(['id' => 616, 'uuid' => 'sub-616', 'status' => 'active']),
        ]);
        self::assertSame(ScheduleStatus::Pending->value, $this->scheduleForOrder($lockedOrder)['status']);
    }

    public function testReplayOfPaidDepositAndLateSubscriptionActivatedNeverOverwriteTerminalPaidSchedule(): void
    {
        $this->registerHooks();
        $snapshot = $this->checkoutSnapshot();
        $order = $this->depositOrder($snapshot, ['id' => 1011, 'uuid' => 'order-1011']);
        $subscription = new Subscription(['id' => 611, 'uuid' => 'sub-611', 'status' => 'active', 'parent_order_id' => 1011]);

        $this->captureDraftOrder($order, $snapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $order, 'transaction' => (object) ['id' => 7011]]);

        $schedule = $this->scheduleForOrder($order);
        $this->schedules->update((int) $schedule['id'], ['status' => ScheduleStatus::Paid->value]);

        // Replay of order_paid_done must NOT revert status from paid to pending or log duplicate deposit_paid.
        do_action('fluent_cart/order_paid_done', ['order' => $order, 'subscription' => $subscription]);
        // Late subscription_activated must NOT reopen terminal paid schedule.
        do_action('fluent_cart/subscription_activated', ['order' => $order, 'subscription' => $subscription]);

        $after = $this->scheduleForOrder($order);
        self::assertSame(ScheduleStatus::Paid->value, $after['status']);
        self::assertSame(611, $after['fluentcart_subscription_id']);

        $depositEvents = array_values(array_filter(
            $this->events->listForSchedule((int) $schedule['id']),
            static fn (array $e): bool => (string) ($e['event_type'] ?? '') === 'deposit_paid',
        ));
        self::assertCount(1, $depositEvents);
    }

    public function testSendBalanceLinkImmediatelyDispatchesPaymentLinkEmailForFutureDueSchedule(): void
    {
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'immediate-link@example.com'];
        $this->registerHooks();

        // Default false: future due date does NOT send immediate balance link email.
        $defaultSnapshot = $this->checkoutSnapshot([
            'allow_early_payment' => true,
            'send_balance_link_immediately' => false,
        ]);
        $defaultOrder = $this->depositOrder($defaultSnapshot, ['id' => 1020, 'uuid' => 'order-1020']);
        $this->captureDraftOrder($defaultOrder, $defaultSnapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $defaultOrder, 'transaction' => (object) ['id' => 7020]]);
        self::assertCount(0, $GLOBALS['_fchub_payment_plans_test_mail']);

        // Opt-in true: future due date DOES send balance link email immediately after deposit payment.
        $immediateSnapshot = $this->checkoutSnapshot([
            'allow_early_payment' => true,
            'product_profile' => [
                'send_balance_link_immediately' => true,
            ],
        ]);
        $immediateOrder = $this->depositOrder($immediateSnapshot, ['id' => 1021, 'uuid' => 'order-1021']);
        $this->captureDraftOrder($immediateOrder, $immediateSnapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $immediateOrder, 'transaction' => (object) ['id' => 7021]]);

        $immediateSchedule = $this->scheduleForOrder($immediateOrder);
        self::assertSame(ScheduleStatus::Pending->value, $immediateSchedule['status']);
        self::assertGreaterThan(0, (int) $immediateSchedule['balance_order_id']);
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertSame('immediate-link@example.com', $GLOBALS['_fchub_payment_plans_test_mail'][0]['to']);

        $sentEvents = array_values(array_filter(
            $this->events->listForSchedule((int) $immediateSchedule['id']),
            static fn (array $e): bool => (string) ($e['event_type'] ?? '') === 'balance_payment_link_sent',
        ));
        self::assertCount(1, $sentEvents);
    }

    public function testPartialRefundCancelsScheduleOnlyWhenRefundMeetsOrExceedsDepositAmount(): void
    {
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'refund-buyer@example.com'];
        $this->registerHooks();

        // Order total is 25000 (20000 deposit + 5000 non-refundable upfront fee).
        $snapshot = $this->checkoutSnapshot([
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
        ]);
        $order = $this->depositOrder($snapshot, [
            'id' => 1030,
            'uuid' => 'order-1030',
            'total_amount' => 25000,
            'total_paid' => 25000,
            'total_refund' => 0,
        ]);
        $this->captureDraftOrder($order, $snapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $order, 'transaction' => (object) ['id' => 7030]]);

        // Partial refund smaller than deposit_amount (5000 < 20000) keeps schedule active.
        $order->total_refund = 5000;
        do_action('fluent_cart/order_partially_refunded', [
            'order' => $order,
            'refunded_amount' => 5000,
            'type' => 'partial',
        ]);
        $afterSmallRefund = $this->scheduleForOrder($order);
        self::assertSame(ScheduleStatus::Pending->value, $afterSmallRefund['status']);
        self::assertCount(0, $GLOBALS['_fchub_payment_plans_test_mail']);

        // Refunding the full deposit (20000 >= 20000, keeping 5000 fee) cancels the unpaid schedule and notifies customer.
        $order->total_refund = 20000;
        do_action('fluent_cart/order_partially_refunded', [
            'order' => $order,
            'refunded_amount' => 15000,
            'type' => 'partial',
        ]);
        $afterDepositRefund = $this->scheduleForOrder($order);
        self::assertSame(ScheduleStatus::Canceled->value, $afterDepositRefund['status']);
        self::assertNotNull($afterDepositRefund['canceled_at_gmt']);
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertSame('refund-buyer@example.com', $GLOBALS['_fchub_payment_plans_test_mail'][0]['to']);
        self::assertStringContainsString('canceled', strtolower($GLOBALS['_fchub_payment_plans_test_mail'][0]['message']));

        // Already-paid schedule must NEVER be canceled by a late partial refund on the deposit order.
        $paidOrder = $this->depositOrder($snapshot, [
            'id' => 1031,
            'uuid' => 'order-1031',
            'total_amount' => 25000,
            'total_paid' => 25000,
            'total_refund' => 20000,
        ]);
        $this->captureDraftOrder($paidOrder, $snapshot);
        do_action('fluent_cart/order_paid_done', ['order' => $paidOrder, 'transaction' => (object) ['id' => 7031]]);
        $paidSchedule = $this->scheduleForOrder($paidOrder);
        $this->schedules->update((int) $paidSchedule['id'], ['status' => ScheduleStatus::Paid->value]);

        do_action('fluent_cart/order_partially_refunded', [
            'order' => $paidOrder,
            'refunded_amount' => 20000,
            'type' => 'partial',
        ]);
        self::assertSame(ScheduleStatus::Paid->value, $this->scheduleForOrder($paidOrder)['status']);
    }

    private function registerHooks(): DepositScheduleHooks
    {
        $hooks = new DepositScheduleHooks(
            $this->schedules,
            new Clock(new DateTimeImmutable('2026-04-24 10:00:00', new DateTimeZone('UTC'))),
            $this->events,
            new DepositScheduleCreator(),
            new ScheduleStatePolicy(),
            new ScheduleJobScheduler(),
        );
        $hooks->register();

        return $hooks;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function captureDraftOrder(Order $order, array $snapshot): void
    {
        do_action('fluent_cart/order/after_items_calculated', [
            'order' => $order,
            'cart' => (object) ['checkout_data' => ['fchub_payment_plan' => $snapshot]],
            'cart_items' => [['other_info' => ['fchub_payment_plan' => $snapshot]]],
        ]);
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $overrides
     */
    private function depositOrder(array $snapshot, array $overrides = []): Order
    {
        return new Order(array_replace([
            'id' => 991,
            'customer_id' => 301,
            'user_id' => 401,
            'uuid' => 'order-991',
            'status' => 'processing',
            'payment_status' => 'paid',
            'type' => $snapshot['projection_mode'] === 'native_subscription' ? 'subscription' : 'payment',
            'currency' => $snapshot['currency'],
            'total_amount' => $snapshot['deposit_amount'],
            'total_paid' => $snapshot['deposit_amount'],
            'customer' => (object) ['id' => 301, 'user_id' => 401],
            'order_items' => [
                (object) [
                    'id' => 1,
                    'post_id' => $snapshot['product_id'],
                    'object_id' => $snapshot['variation_id'],
                    'quantity' => $snapshot['original_quantity'],
                    'payment_type' => $snapshot['projection_mode'] === 'native_subscription' ? 'subscription' : 'onetime',
                    'unit_price' => $snapshot['deposit_amount'],
                    'subtotal' => $snapshot['deposit_amount'],
                    'line_total' => $snapshot['deposit_amount'],
                    'other_info' => [
                        'fchub_payment_plan' => $snapshot,
                        'fchub_payment_plan_projected' => 'yes',
                    ],
                    'line_meta' => ['fchub_payment_plan' => $snapshot],
                ],
            ],
        ], $overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function checkoutSnapshot(array $overrides = []): array
    {
        return array_replace_recursive([
            'version' => 1,
            'fingerprint' => 'phase-3-proof-fingerprint',
            'product_id' => 100,
            'variation_id' => 200,
            'original_quantity' => 1,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'collection_mode' => 'manual_only',
            'allow_early_payment' => false,
            'projection_mode' => 'manual_payment_link',
            'payment_method' => 'offline_payment',
            'gateway_supports_subscriptions' => false,
            'trial_days' => 144,
            'plan_kind' => 'event',
            'due_rule_type' => 'fixed_date',
            'due_rule_value' => '2026-09-15',
            'late_purchase_policy' => 'pay_full_now',
            'capacity_policy' => 'none',
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'product_profile' => [
                'plan_kind' => 'event',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'late_purchase_policy' => 'pay_full_now',
                'capacity_policy' => 'none',
            ],
            'late_purchase' => [
                'late' => false,
                'policy' => 'pay_full_now',
                'action' => 'allow_deposit',
            ],
            'disclosure' => [
                'text' => 'Pay the deposit today and the balance on the due date.',
                'requested_locale' => 'en_US',
                'source_locale' => 'en_US',
                'fallback_used' => false,
            ],
            'consent' => [
                'text' => 'I authorise the scheduled balance collection.',
                'requested_locale' => 'en_US',
                'source_locale' => 'en_US',
                'fallback_used' => false,
                'version' => 1,
                'captured_at_gmt' => '2026-04-24 10:00:00',
            ],
            'errors' => [],
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleForOrder(Order $order): array
    {
        $schedule = $this->schedules->findByDepositOrderId($order->id);
        self::assertNotNull($schedule);

        return $schedule;
    }

    private function scheduleRowCount(): int
    {
        return count($this->wpdb->tables[$this->schedules->table()] ?? []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function scheduledActions(): array
    {
        return $GLOBALS['_fchub_payment_plans_test_scheduled_actions'] ?? [];
    }
}
