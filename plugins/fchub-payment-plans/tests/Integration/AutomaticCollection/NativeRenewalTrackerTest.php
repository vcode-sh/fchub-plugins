<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\AutomaticCollection;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\AutomaticCollection\NativeRenewalTracker;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\RetryPlanner;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\NativeRenewalHooks;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;

final class NativeRenewalTrackerTest extends PluginTestCase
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

    public function testNativeRenewalMarksSchedulePaidExactlyOnceAndClassifiesRenewalOrder(): void
    {
        $schedule = $this->automaticSchedule();
        $subscription = new Subscription(['id' => 501, 'uuid' => 'sub-501', 'status' => 'active']);
        $order = new Order([
            'id' => 8801,
            'type' => 'renewal',
            'payment_status' => 'paid',
            'total_amount' => 25000,
            'total_paid' => 25000,
        ]);
        $tracker = $this->tracker();
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));

        self::assertTrue($tracker->renewed([
            'subscription' => $subscription,
            'order' => $order,
            'transaction' => (object) ['id' => 9901],
        ], $now));
        self::assertFalse($tracker->renewed([
            'subscription' => $subscription,
            'order' => $order,
            'transaction' => (object) ['id' => 9902],
        ], $now->modify('+5 minutes')));

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::Paid->value, $updated['status']);
        self::assertSame(8801, $updated['native_renewal_order_id']);
        self::assertSame(9901, $updated['balance_transaction_id']);
        self::assertSame('2026-09-15 08:00:00', $updated['paid_at_gmt']);
        self::assertSame((int) $schedule['id'], $order->getMeta(Constants::ORDER_META_SCHEDULE_ID));
        self::assertSame(PaymentPlanOrderRole::RenewalBalance->value, $order->getMeta(Constants::ORDER_META_ROLE));
        self::assertSame(1, $this->eventCount((int) $schedule['id'], 'native_renewal_paid'));
    }

    public function testNativeSubscriptionFailurePlansRetryWithoutLeakingUnsafeReason(): void
    {
        $schedule = $this->automaticSchedule([
            'uuid' => 'schedule-native-failure',
            'deposit_order_id' => 992,
            'attempt_count' => 0,
        ]);
        $subscription = new Subscription(['id' => 501, 'uuid' => 'sub-501', 'status' => 'canceled']);

        self::assertTrue($this->tracker()->stopped([
            'subscription' => $subscription,
            'reason' => '<script>alert(1)</script>Gateway token failed',
        ], 'native_subscription_canceled', new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'))));

        $updated = $this->schedules->find((int) $schedule['id']);
        $event = $this->events->listForSchedule((int) $schedule['id'])[0];

        self::assertSame(ScheduleStatus::RetryScheduled->value, $updated['status']);
        self::assertSame(1, $updated['attempt_count']);
        self::assertSame('2026-09-16 08:00:00', $updated['next_retry_at_gmt']);
        self::assertSame('Gateway token failed', $event['context']['reason']);
        self::assertStringNotContainsString('<script', wp_json_encode($event));
        self::assertNotFalse(as_has_scheduled_action(
            Constants::ACTION_PROCESS_RETRY,
            ['schedule_uuid' => 'schedule-native-failure'],
            Constants::ACTION_GROUP,
        ));
    }

    public function testRetryPlannerStopsOnceAllConfiguredAttemptsAreExhausted(): void
    {
        $schedule = $this->automaticSchedule([
            'uuid' => 'schedule-native-retries-exhausted',
            'deposit_order_id' => 995,
            'attempt_count' => 3,
        ]);
        $subscription = new Subscription(['id' => 501, 'uuid' => 'sub-501', 'status' => 'past_due']);

        self::assertTrue($this->tracker()->stopped([
            'subscription' => $subscription,
            'reason' => 'Card declined again',
        ], 'native_subscription_payment_failed', new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'))));

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::ManualRequired->value, $updated['status']);
        self::assertNull($updated['next_retry_at_gmt']);
    }

    public function testExhaustedNativeSubscriptionFailureFallsBackToManualWhenAllowed(): void
    {
        $schedule = $this->automaticSchedule([
            'uuid' => 'schedule-native-manual-fallback',
            'attempt_count' => 0,
            'config' => [
                'checkout_snapshot' => [
                    'retry_days_after_failure' => [0, -1, 'never'],
                ],
            ],
        ]);
        $subscription = new Subscription(['id' => 501, 'uuid' => 'sub-501', 'status' => 'past_due']);

        self::assertTrue($this->tracker()->stopped([
            'subscription' => $subscription,
            'reason' => 'Card declined',
        ], 'native_subscription_payment_failed', new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'))));

        $updated = $this->schedules->find((int) $schedule['id']);
        $event = $this->events->listForSchedule((int) $schedule['id'])[0];

        self::assertSame(ScheduleStatus::ManualRequired->value, $updated['status']);
        self::assertSame(1, $updated['attempt_count']);
        self::assertNull($updated['next_retry_at_gmt']);
        self::assertTrue($event['context']['fallback_allowed']);
        self::assertSame(ScheduleStatus::ManualRequired->value, $event['context']['next_status']);
    }

    public function testExhaustedNativeSubscriptionFailureStaysBlockedWhenAutomaticIsRequired(): void
    {
        $schedule = $this->automaticSchedule([
            'uuid' => 'schedule-native-require-auto-failure',
            'collection_mode' => 'require_auto',
            'attempt_count' => 0,
            'config' => [
                'checkout_snapshot' => [
                    'retry_days_after_failure' => [0, -1, 'never'],
                ],
            ],
        ]);
        $subscription = new Subscription(['id' => 501, 'uuid' => 'sub-501', 'status' => 'past_due']);

        self::assertTrue($this->tracker()->stopped([
            'subscription' => $subscription,
            'reason' => 'Card declined',
        ], 'native_subscription_payment_failed', new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'))));

        $updated = $this->schedules->find((int) $schedule['id']);
        $event = $this->events->listForSchedule((int) $schedule['id'])[0];

        self::assertSame(ScheduleStatus::Failed->value, $updated['status']);
        self::assertSame(1, $updated['attempt_count']);
        self::assertNull($updated['next_retry_at_gmt']);
        self::assertFalse($event['context']['fallback_allowed']);
        self::assertSame(ScheduleStatus::Failed->value, $event['context']['next_status']);
    }

    public function testSubscriptionEotOnCompletedTimesOneSubscriptionMarksSchedulePaid(): void
    {
        $schedule = $this->automaticSchedule([
            'uuid' => 'schedule-eot-paid',
            'deposit_order_id' => 991,
        ]);
        $parentOrder = new Order([
            'id' => 991,
            'type' => 'subscription',
            'payment_status' => 'paid',
            'total_amount' => 20000,
            'total_paid' => 20000,
        ]);
        $renewalOrder = new Order([
            'id' => 8810,
            'parent_id' => 991,
            'type' => 'renewal',
            'payment_status' => 'paid',
            'total_amount' => 25000,
            'total_paid' => 25000,
            'latest_transaction' => (object) ['id' => 9955],
        ]);
        $subscription = new Subscription([
            'id' => 501,
            'uuid' => 'sub-501',
            'status' => 'completed',
            'bill_times' => 1,
            'bill_count' => 1,
        ]);
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));
        $hooks = new NativeRenewalHooks($this->tracker(), new Clock($now));
        $hooks->register();

        // SubscriptionEOT passes parent deposit order as 'order', not the renewal order.
        do_action('fluent_cart/subscription_eot', [
            'subscription' => $subscription,
            'order' => $parentOrder,
        ]);

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::Paid->value, $updated['status']);
        self::assertSame(8810, $updated['native_renewal_order_id']);
        self::assertSame(9955, $updated['balance_transaction_id']);
        self::assertSame(PaymentPlanOrderRole::RenewalBalance->value, $renewalOrder->getMeta(Constants::ORDER_META_ROLE));
        self::assertSame(0, $this->eventCount((int) $schedule['id'], 'native_subscription_eot'));
        self::assertSame(1, $this->eventCount((int) $schedule['id'], 'native_renewal_paid'));
    }

    public function testSubscriptionEotWithoutCompletionStillTriggersStoppedRecovery(): void
    {
        $schedule = $this->automaticSchedule([
            'uuid' => 'schedule-eot-unpaid',
            'deposit_order_id' => 996,
        ]);
        $subscription = new Subscription([
            'id' => 501,
            'uuid' => 'sub-501',
            'status' => 'expired',
            'bill_times' => 1,
            'bill_count' => 0,
        ]);
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));

        self::assertTrue($this->tracker()->handleEot([
            'subscription' => $subscription,
            'reason' => 'Reached end of term without payment',
        ], $now));

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::RetryScheduled->value, $updated['status']);
        self::assertSame(1, $this->eventCount((int) $schedule['id'], 'native_subscription_eot'));
    }

    public function testAutomaticPaymentSettlesAnExpiredScheduleWhileAFailureLeavesItExpired(): void
    {
        $now = new DateTimeImmutable('2026-12-15 08:00:00', new DateTimeZone('UTC'));
        $schedule = $this->automaticSchedule(['uuid' => 'schedule-expired-auto', 'status' => ScheduleStatus::Expired->value]);
        $id = (int) $schedule['id'];

        // A failed charge must not reopen collection behind the shop's back.
        self::assertFalse($this->tracker()->stopped(
            ['subscription' => new Subscription(['id' => 501, 'status' => 'past_due'])],
            'native_subscription_payment_failed',
            $now,
        ));
        self::assertSame(ScheduleStatus::Expired->value, $this->schedules->find($id)['status']);

        $order = new Order(['id' => 8831, 'type' => 'renewal', 'payment_status' => 'paid', 'total_amount' => 25000, 'total_paid' => 25000]);
        self::assertTrue($this->tracker()->renewed(['subscription' => new Subscription(['id' => 501]), 'order' => $order], $now));
        self::assertSame(ScheduleStatus::Paid->value, $this->schedules->find($id)['status']);

        // The end-of-term event is the only one FluentCart sends in store-managed mode.
        $this->schedules->update($id, ['status' => ScheduleStatus::Expired->value]);
        $completed = new Subscription(['id' => 501, 'status' => 'completed', 'bill_times' => 1, 'bill_count' => 1]);
        self::assertTrue($this->tracker()->handleEot(['subscription' => $completed], $now));
        self::assertSame(ScheduleStatus::Paid->value, $this->schedules->find($id)['status']);

        $this->schedules->update($id, ['status' => ScheduleStatus::Canceled->value]);
        self::assertFalse($this->tracker()->handleEot(['subscription' => $completed], $now));
        self::assertSame(ScheduleStatus::Canceled->value, $this->schedules->find($id)['status']);
    }

    public function testRenewedExtractsTransactionIdFromOrderTransactionsWhenOmittedFromEventData(): void
    {
        $schedule = $this->automaticSchedule(['uuid' => 'schedule-tx-fallback']);
        $subscription = new Subscription(['id' => 501, 'uuid' => 'sub-501', 'status' => 'completed']);
        $order = new Order([
            'id' => 8822,
            'type' => 'renewal',
            'payment_status' => 'paid',
            'total_amount' => 25000,
            'total_paid' => 25000,
            'transactions' => [
                (object) ['id' => 9101, 'transaction_type' => 'charge', 'status' => 'succeeded'],
                (object) ['id' => 9102, 'transaction_type' => 'refund', 'status' => 'refunded'],
            ],
        ]);
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));

        self::assertTrue($this->tracker()->renewed([
            'subscription' => $subscription,
            'order' => $order,
        ], $now));

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(9101, $updated['balance_transaction_id']);
    }

    public function testFluentCart235FailureHooksAreRegisteredAndDoubleExpirationIsDeduplicated(): void
    {
        $schedule = $this->automaticSchedule(['uuid' => 'schedule-dedupe-exp']);
        $subscription = new Subscription(['id' => 501, 'uuid' => 'sub-501', 'status' => 'expired']);
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));
        $hooks = new NativeRenewalHooks($this->tracker(), new Clock($now));
        $hooks->register();

        foreach (
            [
            'fluent_cart/subscription_renewal_failed',
            'fluent_cart/payments/subscription_expiring',
            'fluent_cart/subscription_past_due',
            'fluent_cart/payments/subscription_failing',
            ] as $hook
        ) {
            self::assertArrayHasKey($hook, $GLOBALS['_fchub_payment_plans_test_actions']);
        }

        // SubscriptionService fires both expiration hooks back-to-back.
        do_action('fluent_cart/payments/subscription_expired', ['subscription' => $subscription]);
        do_action('fluent_cart/subscription_expired_validity', ['subscription' => $subscription]);

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(1, $updated['attempt_count']);
        self::assertSame(1, $this->eventCount((int) $schedule['id'], 'native_subscription_expired'));
    }

    public function testStoppedDoesNotReopenAlreadyPaidOrCanceledSchedules(): void
    {
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));

        $paid = $this->automaticSchedule([
            'uuid' => 'schedule-already-paid',
            'deposit_order_id' => 998,
            'fluentcart_subscription_id' => 601,
            'status' => ScheduleStatus::Paid->value,
        ]);
        $canceled = $this->automaticSchedule([
            'uuid' => 'schedule-already-canceled',
            'deposit_order_id' => 999,
            'fluentcart_subscription_id' => 602,
            'status' => ScheduleStatus::Canceled->value,
        ]);

        self::assertFalse($this->tracker()->stopped([
            'subscription' => new Subscription(['id' => 601, 'status' => 'canceled']),
            'reason' => 'Late cancellation webhook',
        ], 'native_subscription_canceled', $now));
        self::assertFalse($this->tracker()->stopped([
            'subscription' => new Subscription(['id' => 602, 'status' => 'expired']),
            'reason' => 'Late expiry webhook',
        ], 'native_subscription_expired', $now));

        self::assertSame(ScheduleStatus::Paid->value, $this->schedules->find((int) $paid['id'])['status']);
        self::assertSame(ScheduleStatus::Canceled->value, $this->schedules->find((int) $canceled['id'])['status']);
    }

    private function tracker(): NativeRenewalTracker
    {
        return new NativeRenewalTracker($this->schedules, $this->events, new RetryPlanner());
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function automaticSchedule(array $overrides = []): array
    {
        $id = $this->schedules->insert(array_replace_recursive([
            'uuid' => 'schedule-native-renewal',
            'status' => ScheduleStatus::AutoScheduled->value,
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => 991,
            'fluentcart_subscription_id' => 501,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_mode' => 'prefer_auto',
            'collection_engine' => 'fluentcart_subscription',
            'config' => [
                'checkout_snapshot' => [
                    'fingerprint' => 'phase-5-native-renewal',
                    'retry_days_after_failure' => [1, 3, 7],
                ],
            ],
        ], $overrides));

        $schedule = $this->schedules->find($id);
        self::assertIsArray($schedule);

        return $schedule;
    }

    private function eventCount(int $scheduleId, string $type): int
    {
        return count(array_filter(
            $this->events->listForSchedule($scheduleId),
            static fn (array $event): bool => (string) ($event['event_type'] ?? '') === $type,
        ));
    }
}
