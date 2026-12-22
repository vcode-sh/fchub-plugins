<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\AutomaticCollection\NativeRenewalTracker;
use FChubPaymentPlans\Domain\Balance\BalanceCompletionService;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\Domain\Schedule\DueScheduleProcessor;
use FChubPaymentPlans\Domain\Schedule\LinkedSubscriptionCanceler;
use FChubPaymentPlans\Domain\Schedule\RetryPlanner;
use FChubPaymentPlans\Domain\Schedule\ScheduleJobScheduler;
use FChubPaymentPlans\Domain\Schedule\ScheduleLockManager;
use FChubPaymentPlans\Domain\Schedule\ScheduleRecoveryService;
use FChubPaymentPlans\Domain\Schedule\ScheduleReminderService;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\ScheduleRuntimeHooks;
use FChubPaymentPlans\Storage\AttemptRepository;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;

final class SchedulePhase5RuntimeTest extends PluginTestCase
{
    private FakeWpdb $wpdb;
    private ScheduleRepository $schedules;
    private AttemptRepository $attempts;
    private EventRepository $events;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'buyer@example.com'];
        $this->schedules = new ScheduleRepository($this->wpdb);
        $this->attempts = new AttemptRepository($this->wpdb);
        $this->events = new EventRepository($this->wpdb);
    }

    public function testManualDueJobCreatesOneNativeBalanceLinkReleasesLockAndIgnoresDuplicateOrLockedRuns(): void
    {
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));
        $schedule = $this->schedule();
        $processor = $this->dueProcessor($now);

        self::assertTrue($processor->process($schedule, $now));
        self::assertFalse($processor->process($this->schedules->find((int) $schedule['id']), $now));

        $updated = $this->schedules->find((int) $schedule['id']);
        self::assertSame(ScheduleStatus::ManualRequired->value, $updated['status']);
        self::assertSame(1, $updated['balance_order_id']);
        self::assertSame(1, $updated['attempt_count']);
        self::assertNull($updated['locked_at_gmt']);
        self::assertNull($updated['lock_token']);
        self::assertCount(1, Order::$records);
        self::assertCount(1, $this->attempts->listForSchedule((int) $schedule['id']));
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertSame(1, $this->eventCount((int) $schedule['id'], 'balance_payment_link_sent'));

        // Active lock held by another worker skips processing without minting a second order.
        $lockedSchedule = $this->schedule([
            'uuid' => 'schedule-locked',
            'deposit_order_id' => 999,
            'locked_at_gmt' => '2026-09-15 07:59:00',
            'lock_token' => 'other-worker-token',
        ]);
        self::assertFalse($processor->process($lockedSchedule, $now));
        self::assertSame(ScheduleStatus::Pending->value, $this->schedules->find((int) $lockedSchedule['id'])['status']);
    }

    public function testRemindersDedupeSkipTerminalSchedulesAndExpirePastExpiryWindow(): void
    {
        $beforeDueClock = new Clock(new DateTimeImmutable('2026-09-14 07:30:00', new DateTimeZone('UTC')));
        $reminders = new ScheduleReminderService(
            $this->schedules,
            $this->events,
            new ScheduleEmailService(clock: $beforeDueClock),
            clock: $beforeDueClock,
        );

        $active = $this->schedule(['uuid' => 'schedule-reminder', 'deposit_order_id' => 992]);
        self::assertTrue($reminders->send('schedule-reminder', 'upcoming', 1));
        self::assertFalse($reminders->send('schedule-reminder', 'upcoming', 1));

        $paid = $this->schedule([
            'uuid' => 'schedule-paid-reminder',
            'deposit_order_id' => 993,
            'status' => ScheduleStatus::Paid->value,
        ]);
        self::assertFalse($reminders->send((string) $paid['uuid'], 'overdue', 3));
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertStringContainsString('250.00 EUR', $GLOBALS['_fchub_payment_plans_test_mail'][0]['message']);
        self::assertSame(1, $this->eventCount((int) $active['id'], 'schedule_reminder_sent'));

        // Past expires_at_gmt marks schedule expired and suppresses overdue mail.
        $expiredClock = new Clock(new DateTimeImmutable('2026-09-17 08:00:00', new DateTimeZone('UTC')));
        $expiredReminders = new ScheduleReminderService(
            $this->schedules,
            $this->events,
            new ScheduleEmailService(clock: $expiredClock),
            clock: $expiredClock,
        );
        $expiring = $this->schedule([
            'uuid' => 'schedule-expired-reminder',
            'deposit_order_id' => 997,
            'expires_at_gmt' => '2026-09-16 07:30:00',
        ]);

        self::assertFalse($expiredReminders->send('schedule-expired-reminder', 'overdue', 2));
        self::assertSame(ScheduleStatus::Expired->value, $this->schedules->find((int) $expiring['id'])['status']);
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertSame(1, $this->eventCount((int) $expiring['id'], 'schedule_expired'));
    }

    public function testActionSchedulerPositionalArgumentsWorkForDueReminderAndRetryHooks(): void
    {
        $now = new DateTimeImmutable('2026-09-16 08:00:00', new DateTimeZone('UTC'));
        $clock = new Clock($now);

        $dueSchedule = $this->schedule([
            'uuid' => 'schedule-pos-due',
            'deposit_order_id' => 995,
            'expires_at_gmt' => '2026-09-30 07:30:00',
        ]);
        $upcoming = $this->schedule([
            'uuid' => 'schedule-pos-upcoming',
            'deposit_order_id' => 998,
            'due_at_gmt' => '2026-09-23 07:30:00',
            'expires_at_gmt' => '2026-09-30 07:30:00',
        ]);
        $retrySchedule = $this->schedule([
            'uuid' => 'schedule-pos-retry',
            'deposit_order_id' => 996,
            'status' => ScheduleStatus::RetryScheduled->value,
            'collection_mode' => 'prefer_auto',
            'collection_engine' => 'fluentcart_subscription',
            'next_retry_at_gmt' => '2026-09-15 07:30:00',
            'expires_at_gmt' => '2026-09-30 07:30:00',
        ]);

        $hooks = new ScheduleRuntimeHooks(
            $this->schedules,
            $this->events,
            $clock,
            $this->dueProcessor($now),
            new ScheduleReminderService($this->schedules, $this->events, new ScheduleEmailService(clock: $clock), clock: $clock),
        );
        $hooks->register();

        do_action(Constants::ACTION_PROCESS_DUE, 'schedule-pos-due');
        do_action(Constants::ACTION_SEND_REMINDER, 'schedule-pos-due', 'overdue', 1);
        do_action(Constants::ACTION_SEND_REMINDER, 'schedule-pos-upcoming', 7);
        do_action(Constants::ACTION_PROCESS_RETRY, 'schedule-pos-retry');

        self::assertSame(ScheduleStatus::Overdue->value, $this->schedules->find((int) $dueSchedule['id'])['status']);
        self::assertSame(ScheduleStatus::ManualRequired->value, $this->schedules->find((int) $retrySchedule['id'])['status']);
        self::assertSame(1, $this->eventCount((int) $dueSchedule['id'], 'schedule_reminder_sent'));
        self::assertSame(1, $this->eventCount((int) $upcoming['id'], 'schedule_reminder_sent'));
    }

    public function testRemindersMissedDuringAPauseCollapseIntoTheMostRecentOne(): void
    {
        $clock = new Clock(new DateTimeImmutable('2026-09-19 08:00:00', new DateTimeZone('UTC')));
        $reminders = new ScheduleReminderService($this->schedules, $this->events, new ScheduleEmailService(clock: $clock), clock: $clock);
        $this->schedule(['uuid' => 'schedule-paused', 'deposit_order_id' => 999, 'expires_at_gmt' => '2026-10-15 07:30:00']);

        $sent = [];
        foreach ([['upcoming', 14], ['upcoming', 7], ['upcoming', 1], ['overdue', 1], ['overdue', 3]] as [$kind, $days]) {
            $sent[$kind . $days] = $reminders->send('schedule-paused', $kind, $days);
        }

        self::assertSame(['overdue3'], array_keys(array_filter($sent)));
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);
    }

    public function testJobSchedulerRespectsExplicitEmptyReminderListsAndRescheduleReplacesStaleJobs(): void
    {
        $futureDue = gmdate('Y-m-d H:i:s', time() + (60 * DAY_IN_SECONDS));
        $laterDue = gmdate('Y-m-d H:i:s', time() + (90 * DAY_IN_SECONDS));

        $schedule = $this->schedule([
            'uuid' => 'schedule-empty-reminders',
            'deposit_order_id' => 998,
            'due_at_gmt' => $futureDue,
        ]);
        $schedule['config']['checkout_snapshot']['reminder_days_before'] = [];
        $schedule['config']['checkout_snapshot']['overdue_days_after'] = [];

        $scheduler = new ScheduleJobScheduler();
        $ids = $scheduler->scheduleFor($schedule);

        self::assertCount(1, $ids);
        $actions = array_values($GLOBALS['_fchub_payment_plans_test_scheduled_actions']);
        self::assertCount(1, $actions);
        self::assertSame(Constants::ACTION_PROCESS_DUE, $actions[0]['hook']);

        // Rescheduling replaces the old due action instead of leaving duplicates.
        $schedule['due_at_gmt'] = $laterDue;
        $scheduler->rescheduleFor($schedule);
        $afterReschedule = array_values($GLOBALS['_fchub_payment_plans_test_scheduled_actions']);
        self::assertCount(1, $afterReschedule);
        self::assertSame(strtotime($laterDue . ' UTC'), $afterReschedule[0]['timestamp']);
    }

    public function testRetryFallbackCancelsSubscriptionForPreferAutoAndMarksFailedForRequireAuto(): void
    {
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));
        $clock = new Clock($now);
        $hooks = new ScheduleRuntimeHooks(
            $this->schedules,
            $this->events,
            $clock,
            $this->dueProcessor($now),
            new ScheduleReminderService($this->schedules, $this->events, new ScheduleEmailService(clock: $clock), clock: $clock),
        );

        // 1. prefer_auto -> cancels subscription remotely and falls back to manual payment link.
        $preferAuto = $this->schedule([
            'uuid' => 'schedule-auto-retry',
            'deposit_order_id' => 994,
            'status' => ScheduleStatus::RetryScheduled->value,
            'collection_mode' => 'prefer_auto',
            'collection_engine' => 'fluentcart_subscription',
            'fluentcart_subscription_id' => 501,
            'next_retry_at_gmt' => '2026-09-15 07:30:00',
        ]);
        $subscription = new Subscription(['id' => 501, 'status' => 'active', 'parent_order_id' => 994]);

        $hooks->processRetry(['schedule_uuid' => 'schedule-auto-retry']);

        $updatedPrefer = $this->schedules->find((int) $preferAuto['id']);
        self::assertSame(ScheduleStatus::ManualRequired->value, $updatedPrefer['status']);
        self::assertSame('native_payment_link', $updatedPrefer['collection_engine']);
        self::assertSame('canceled', $updatedPrefer['native_subscription_status']);
        self::assertSame('canceled', $subscription->status);
        self::assertCount(1, $subscription->remoteCancelCalls);
        self::assertSame(1, $updatedPrefer['balance_order_id']);
        self::assertNull($updatedPrefer['next_retry_at_gmt']);

        // 2. require_auto -> stays failed and does NOT mint a manual balance order.
        $requireAuto = $this->schedule([
            'uuid' => 'schedule-require-auto-retry',
            'deposit_order_id' => 998,
            'status' => ScheduleStatus::RetryScheduled->value,
            'collection_mode' => 'require_auto',
            'collection_engine' => 'fluentcart_subscription',
            'next_retry_at_gmt' => '2026-09-15 07:30:00',
        ]);

        $hooks->processRetry(['schedule_uuid' => 'schedule-require-auto-retry']);

        $updatedRequire = $this->schedules->find((int) $requireAuto['id']);
        self::assertSame(ScheduleStatus::Failed->value, $updatedRequire['status']);
        self::assertNull($updatedRequire['balance_order_id'] ?? null);
        self::assertCount(1, Order::$records);

        // 3. prefer_auto when remote subscription cancel FAILS -> aborts manual fallback and marks failed.
        $failingSub = new Subscription(['id' => 502, 'status' => 'active', 'parent_order_id' => 999]);
        $failingSub->cancelRemoteError = new \WP_Error('stripe_down', 'Stripe unreachable');
        $failingSchedule = $this->schedule([
            'uuid' => 'schedule-cancel-fail-retry',
            'deposit_order_id' => 999,
            'status' => ScheduleStatus::RetryScheduled->value,
            'collection_mode' => 'prefer_auto',
            'collection_engine' => 'fluentcart_subscription',
            'fluentcart_subscription_id' => 502,
            'next_retry_at_gmt' => '2026-09-15 07:30:00',
        ]);
        as_schedule_single_action(
            time() + 3600,
            Constants::ACTION_PROCESS_DUE,
            ['schedule_uuid' => 'schedule-cancel-fail-retry'],
            Constants::ACTION_GROUP,
        );

        $hooks->processRetry(['schedule_uuid' => 'schedule-cancel-fail-retry']);

        $updatedFailed = $this->schedules->find((int) $failingSchedule['id']);
        self::assertSame(ScheduleStatus::Failed->value, $updatedFailed['status']);
        self::assertSame('fluentcart_subscription', $updatedFailed['collection_engine']);
        self::assertNull($updatedFailed['balance_order_id'] ?? null);
        self::assertCount(1, Order::$records);
        self::assertSame(1, $this->eventCount((int) $failingSchedule['id'], 'subscription_cancel_failed'));
        self::assertFalse(as_has_scheduled_action(
            Constants::ACTION_PROCESS_DUE,
            ['schedule_uuid' => 'schedule-cancel-fail-retry'],
            Constants::ACTION_GROUP,
        ));

        // Failed schedule must not be resurrected by DueScheduleProcessor or ScheduleReminderService.
        self::assertFalse($this->dueProcessor($now)->process($updatedFailed, $now));
        self::assertSame(ScheduleStatus::Failed->value, $this->schedules->find((int) $failingSchedule['id'])['status']);
        $reminders = new ScheduleReminderService(
            $this->schedules,
            $this->events,
            new ScheduleEmailService(clock: $clock),
            clock: $clock,
        );
        self::assertFalse($reminders->send('schedule-cancel-fail-retry', 'overdue', 1));
        self::assertSame(ScheduleStatus::Failed->value, $this->schedules->find((int) $failingSchedule['id'])['status']);
    }

    public function testLinkedSubscriptionCancelerHandlesVendorResultWpErrorAndStillActiveDeferredCancel(): void
    {
        $canceler = new LinkedSubscriptionCanceler();

        // 1. FluentCart returns ['subscription' => $sub, 'vendor_result' => WP_Error].
        $vendorFailSub = new Subscription(['id' => 881, 'status' => 'active']);
        $vendorFailSub->cancelRemoteResult = [
            'subscription' => $vendorFailSub,
            'vendor_result' => new \WP_Error('stripe_api_error', 'Remote cancel failed'),
        ];
        self::assertSame(
            LinkedSubscriptionCanceler::FAILED,
            $canceler->cancel(['fluentcart_subscription_id' => 881], 'test'),
        );

        // 2. vendor_result WP_Error with already-cancelled code -> already_inactive.
        $alreadySub = new Subscription(['id' => 882, 'status' => 'active']);
        $alreadySub->cancelRemoteResult = [
            'subscription' => $alreadySub,
            'vendor_result' => new \WP_Error('subscription_already_cancelled', 'Already canceled at gateway'),
        ];
        self::assertSame(
            LinkedSubscriptionCanceler::ALREADY_INACTIVE,
            $canceler->cancel(['fluentcart_subscription_id' => 882], 'test'),
        );

        // 3. Deferred period-end cancel leaves returned subscription status still active/trialing -> failed.
        $deferredSub = new Subscription(['id' => 883, 'status' => 'active']);
        $deferredSub->cancelRemoteResult = [
            'subscription' => (object) ['id' => 883, 'status' => 'active'],
            'vendor_result' => ['cancel_at_period_end' => true],
        ];
        self::assertSame(
            LinkedSubscriptionCanceler::FAILED,
            $canceler->cancel(['fluentcart_subscription_id' => 883], 'test'),
        );
    }

    public function testScheduleLockPreventsConcurrentMutationsAcrossServicesAndRemindersResetAfterReschedule(): void
    {
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));
        $clock = new Clock($now);
        $locks = new ScheduleLockManager($this->schedules);

        // Lock held by another worker (current UTC timestamp so even services using wall-clock now see it as fresh).
        $freshLockedAt = gmdate('Y-m-d H:i:s');
        $locked = $this->schedule([
            'uuid' => 'schedule-locked-all',
            'deposit_order_id' => 1101,
            'status' => ScheduleStatus::RetryScheduled->value,
            'fluentcart_subscription_id' => 810,
            'locked_at_gmt' => $freshLockedAt,
            'lock_token' => 'other-worker-lock',
        ]);
        $balanceOrder = new Order([
            'id' => 1102,
            'status' => 'pending',
            'payment_status' => 'paid',
            'total_amount' => 25000,
            'total_paid' => 25000,
        ]);
        $balanceOrder->updateMeta(Constants::ORDER_META_ROLE, 'balance');
        $balanceOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, (int) $locked['id']);
        $this->schedules->update((int) $locked['id'], ['balance_order_id' => 1102]);

        $factory = new NativeBalanceOrderFactory($this->schedules, $this->attempts, $this->events, locks: $locks);
        $completion = new BalanceCompletionService($this->schedules, $this->events, locks: $locks);
        $tracker = new NativeRenewalTracker($this->schedules, $this->events, new RetryPlanner(), locks: $locks);
        $recovery = new ScheduleRecoveryService($this->schedules, $this->events, new RetryPlanner(), $factory, locks: $locks);

        // BalanceCompletionService returns false while locked.
        self::assertFalse($completion->recordPaidBalanceOrder($balanceOrder));
        self::assertSame(ScheduleStatus::RetryScheduled->value, $this->schedules->find((int) $locked['id'])['status']);

        // NativeRenewalTracker returns false while locked.
        $lockTime = new DateTimeImmutable($freshLockedAt, new DateTimeZone('UTC'));
        self::assertFalse($tracker->stopped(
            ['subscription' => (object) ['id' => 810, 'status' => 'failing']],
            'native_subscription_failing',
            $lockTime,
        ));

        // NativeBalanceOrderFactory throws DomainException while locked.
        try {
            $factory->createOrReuseForSchedule($locked);
            self::fail('Expected locked createOrReuseForSchedule to throw DomainException.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('locked', strtolower($e->getMessage()));
        }

        // ScheduleRecoveryService throws DomainException while locked.
        try {
            $recovery->cancel('schedule-locked-all', new DateTimeImmutable($freshLockedAt, new DateTimeZone('UTC')));
            self::fail('Expected locked recovery action to throw DomainException.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('locked', strtolower($e->getMessage()));
        }

        // Reminders include due_at_gmt in dedupe key so rescheduled schedules still send reminders.
        $reminderClock = new Clock(new DateTimeImmutable('2026-09-14 07:30:00', new DateTimeZone('UTC')));
        $reminders = new ScheduleReminderService(
            $this->schedules,
            $this->events,
            new ScheduleEmailService(clock: $reminderClock),
            clock: $reminderClock,
        );
        $reschedulable = $this->schedule(['uuid' => 'schedule-reminder-reschedule', 'deposit_order_id' => 1103]);
        self::assertTrue($reminders->send('schedule-reminder-reschedule', 'upcoming', 1));
        self::assertFalse($reminders->send('schedule-reminder-reschedule', 'upcoming', 1));

        $this->schedules->update((int) $reschedulable['id'], [
            'due_at_gmt' => '2026-10-15 07:30:00',
            'expires_at_gmt' => '2026-10-30 07:30:00',
        ]);
        self::assertTrue($reminders->send('schedule-reminder-reschedule', 'upcoming', 1));
    }

    private function dueProcessor(DateTimeImmutable $now): DueScheduleProcessor
    {
        return new DueScheduleProcessor(
            $this->schedules,
            $this->events,
            new ScheduleLockManager($this->schedules),
            new NativeBalanceOrderFactory($this->schedules, $this->attempts, $this->events),
            new ScheduleEmailService(clock: new Clock($now)),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function schedule(array $overrides = []): array
    {
        $id = $this->schedules->insert(array_replace_recursive([
            'uuid' => 'schedule-phase-5',
            'status' => ScheduleStatus::Pending->value,
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => 991,
            'product_id' => 100,
            'variation_id' => 200,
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
                    'fingerprint' => 'phase-5-runtime',
                    'product_id' => 100,
                    'variation_id' => 200,
                    'balance_amount' => 25000,
                    'currency' => 'EUR',
                    'reminder_days_before' => [1],
                    'overdue_days_after' => [3],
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
            $this->events->listForSchedule($scheduleId, 100),
            static fn (array $event): bool => (string) ($event['event_type'] ?? '') === $type,
        ));
    }
}
