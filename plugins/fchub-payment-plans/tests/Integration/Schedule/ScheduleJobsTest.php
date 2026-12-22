<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Bootstrap\Plugin;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Bootstrap\Services;
use FChubPaymentPlans\Domain\Schedule\DueScheduleProcessor;
use FChubPaymentPlans\Domain\Schedule\ScheduleJobScheduler;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\Migrations;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class ScheduleJobsTest extends PluginTestCase
{
    private ServiceContainer $container;
    private ScheduleRepository $schedules;
    private EventRepository $events;

    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'buyer@example.com'];
        $GLOBALS['_fchub_payment_plans_test_did_actions']['action_scheduler_init'] = 1;
        update_option(Constants::OPTION_DB_VERSION, '1.1.0');

        $this->container = new ServiceContainer();
        Services::register($this->container);
        $this->schedules = $this->container->get(ScheduleRepository::class);
        $this->events = $this->container->get(EventRepository::class);
    }

    public function testEveryPlanGetsItsDueJobAndAllItsRemindersExactlyOnce(): void
    {
        $jobs = new ScheduleJobScheduler();
        $plans = [$this->plan('plan-a', '+20 days'), $this->plan('plan-b', '+30 days'), $this->plan('plan-c', '+40 days')];

        foreach ($plans as $plan) {
            self::assertCount(7, $jobs->scheduleFor($plan));
            self::assertSame([], $jobs->scheduleFor($plan), 'The same job is never queued twice.');
            self::assertSame([
                'due',
                'overdue 1',
                'overdue 3',
                'overdue 7',
                'upcoming 1',
                'upcoming 14',
                'upcoming 7',
            ], $this->jobsOf((string) $plan['uuid']));
        }
    }

    public function testReminderDatesAlreadyPastAreNotQueued(): void
    {
        (new ScheduleJobScheduler())->scheduleFor($this->plan('plan-late', '-2 days'));

        self::assertSame(['due', 'overdue 3', 'overdue 7'], $this->jobsOf('plan-late'));
    }

    public function testUpdateFrom110RestoresMissingJobsOnce(): void
    {
        $this->plan('future', '+20 days');
        $this->plan('missed-due', '-2 days');
        $this->plan('missed-due-overdue', '-2 days', ['status' => ScheduleStatus::Overdue->value]);
        $linkSent = $this->plan('link-sent', '-2 days', ['status' => ScheduleStatus::ManualRequired->value]);
        $overdueLinkSent = $this->plan('overdue-link-sent', '-2 days', ['status' => ScheduleStatus::Overdue->value]);
        foreach ([$linkSent, $overdueLinkSent] as $plan) {
            $this->events->record((int) $plan['id'], 'balance_payment_link_sent', 'Sent when due.');
        }
        $this->plan('retrying', '-2 days', [
            'status' => ScheduleStatus::RetryScheduled->value,
            'collection_engine' => 'fluentcart_subscription',
            'next_retry_at_gmt' => $this->gmt('+1 day'),
        ]);
        foreach (['paid', 'canceled', 'expired', 'failed'] as $status) {
            $this->plan($status, '+20 days', ['status' => $status]);
        }
        // The one due job 1.1.0 did manage to queue.
        as_schedule_single_action(
            strtotime('+20 days'),
            Constants::ACTION_PROCESS_DUE,
            ['schedule_uuid' => 'future'],
            Constants::ACTION_GROUP,
        );

        $this->migrate();

        self::assertSame(
            ['due', 'overdue 1', 'overdue 3', 'overdue 7', 'upcoming 1', 'upcoming 14', 'upcoming 7'],
            $this->jobsOf('future'),
        );
        self::assertSame(['due', 'overdue 3', 'overdue 7'], $this->jobsOf('missed-due'));
        self::assertSame(['due', 'overdue 3', 'overdue 7'], $this->jobsOf('missed-due-overdue'));
        self::assertSame(['overdue 3', 'overdue 7'], $this->jobsOf('link-sent'));
        self::assertSame(['overdue 3', 'overdue 7'], $this->jobsOf('overdue-link-sent'));
        self::assertSame(['overdue 3', 'overdue 7', 'retry'], $this->jobsOf('retrying'));
        foreach (['paid', 'canceled', 'expired', 'failed'] as $status) {
            self::assertSame([], $this->jobsOf($status));
        }

        $GLOBALS['_fchub_payment_plans_test_scheduled_actions'] = [];
        $this->migrate();
        self::assertSame([], $GLOBALS['_fchub_payment_plans_test_scheduled_actions'], 'The repair runs once.');
    }

    public function testActivatingTheUpdatedPluginRestoresMissingJobsToo(): void
    {
        $this->plan('future', '+20 days');

        Plugin::activate();

        self::assertCount(7, $this->jobsOf('future'));
        self::assertSame(Constants::DB_VERSION, get_option(Constants::OPTION_DB_VERSION));
    }

    public function testUpdateIsRepeatedUntilTheQueueIsReadyAndNoPlanIsLocked(): void
    {
        $plan = $this->plan('waiting', '+20 days');

        $GLOBALS['_fchub_payment_plans_test_did_actions'] = [];
        $this->migrate();
        self::assertSame([], $this->jobsOf('waiting'));
        self::assertSame('1.1.0', get_option(Constants::OPTION_DB_VERSION));

        $GLOBALS['_fchub_payment_plans_test_did_actions']['action_scheduler_init'] = 1;
        $this->schedules->update((int) $plan['id'], ['locked_at_gmt' => gmdate('Y-m-d H:i:s'), 'lock_token' => 'other-process']);
        $this->migrate();
        self::assertSame([], $this->jobsOf('waiting'));
        self::assertSame('1.1.0', get_option(Constants::OPTION_DB_VERSION));

        $this->schedules->update((int) $plan['id'], ['locked_at_gmt' => null, 'lock_token' => null]);
        $this->migrate();
        self::assertCount(7, $this->jobsOf('waiting'));
        self::assertSame(Constants::DB_VERSION, get_option(Constants::OPTION_DB_VERSION));
    }

    public function testRestoredDueJobSendsOneLinkForAnOverduePlanAndNoneOnceTheLinkHasExpired(): void
    {
        $processor = $this->container->get(DueScheduleProcessor::class);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $overdue = $this->plan('overdue', '-2 days', ['status' => ScheduleStatus::Overdue->value]);
        self::assertTrue($processor->process($overdue, $now));
        self::assertFalse($processor->process($this->fresh($overdue), $now));
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail']);

        $expired = $this->plan('link-ended', '-40 days', ['expires_at_gmt' => $this->gmt('-10 days')]);
        self::assertFalse($processor->process($expired, $now));
        self::assertSame(ScheduleStatus::Expired->value, $this->fresh($expired)['status']);
        self::assertCount(1, $GLOBALS['_fchub_payment_plans_test_mail'], 'A dead link is never emailed.');
    }

    public function testLateDueJobDoesNotCancelAPlannedAutomaticRetry(): void
    {
        $retrying = $this->plan('retrying', '-1 day', [
            'status' => ScheduleStatus::RetryScheduled->value,
            'collection_engine' => 'fluentcart_subscription',
            'next_retry_at_gmt' => $this->gmt('+1 day'),
        ]);

        $this->container->get(DueScheduleProcessor::class)
            ->process($retrying, new DateTimeImmutable('now', new DateTimeZone('UTC')));

        self::assertSame(ScheduleStatus::RetryScheduled->value, $this->fresh($retrying)['status']);
    }

    private function migrate(): void
    {
        $this->container->get(Migrations::class)->migrate();
    }

    /**
     * @return list<string> Queued jobs of one plan, for example "due" or "overdue 3".
     */
    private function jobsOf(string $uuid): array
    {
        $names = [];
        foreach ($GLOBALS['_fchub_payment_plans_test_scheduled_actions'] as $action) {
            $args = $action['args'];
            if ($args['schedule_uuid'] !== $uuid) {
                continue;
            }

            $names[] = match ($action['hook']) {
                Constants::ACTION_PROCESS_DUE => 'due',
                Constants::ACTION_PROCESS_RETRY => 'retry',
                default => $args['kind'] . ' ' . ($args['days_before'] ?? $args['days_after']),
            };
        }
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function plan(string $uuid, string $due, array $overrides = []): array
    {
        static $orderId = 5000;

        $id = $this->schedules->insert($overrides + [
            'uuid' => $uuid,
            'status' => ScheduleStatus::Pending->value,
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => ++$orderId,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => $this->gmt($due),
            'due_at_local' => $this->gmt($due),
            'due_timezone' => 'UTC',
            'collection_mode' => 'prefer_auto',
            'collection_engine' => 'native_payment_link',
            'config' => ['checkout_snapshot' => ['product_id' => 100, 'variation_id' => 200, 'balance_amount' => 25000, 'currency' => 'EUR']],
        ]);

        return $this->fresh(['id' => $id]);
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function fresh(array $plan): array
    {
        $fresh = $this->schedules->find((int) $plan['id']);
        self::assertIsArray($fresh);

        return $fresh;
    }

    private function gmt(string $when): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime($when));
    }
}
