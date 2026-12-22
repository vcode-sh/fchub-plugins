<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Schedule\DueScheduleProcessor;
use FChubPaymentPlans\Domain\Schedule\LinkedSubscriptionCanceler;
use FChubPaymentPlans\Domain\Schedule\ScheduleJobScheduler;
use FChubPaymentPlans\Domain\Schedule\ScheduleLockManager;
use FChubPaymentPlans\Domain\Schedule\ScheduleReminderService;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;

final readonly class ScheduleRuntimeHooks
{
    public function __construct(
        private ScheduleRepository $schedules,
        private EventRepository $events,
        private Clock $clock,
        private DueScheduleProcessor $dueProcessor,
        private ScheduleReminderService $reminders,
        private ?ScheduleLockManager $locks = null,
        private LinkedSubscriptionCanceler $subscriptionCanceler = new LinkedSubscriptionCanceler(),
        private ScheduleJobScheduler $jobScheduler = new ScheduleJobScheduler(),
    ) {
    }

    public function register(): void
    {
        add_action(Constants::ACTION_PROCESS_DUE, [$this, 'processDueSchedule'], 10, 1);
        add_action(Constants::ACTION_SEND_REMINDER, [$this, 'sendReminder'], 10, 3);
        add_action(Constants::ACTION_PROCESS_RETRY, [$this, 'processRetry'], 10, 1);
    }

    public function processDueSchedule(mixed $args = null): void
    {
        $schedule = $this->scheduleFromArgs($args);
        if (is_array($schedule)) {
            $this->dueProcessor->process($schedule, $this->clock->now());
        }
    }

    public function sendReminder(mixed $args = null, mixed $kindOrDays = null, mixed $daysArg = null): void
    {
        $uuid = $this->uuid($args);
        if (is_array($args)) {
            $kind = (string) ($args['kind'] ?? '') === 'overdue' ? 'overdue' : 'upcoming';
            $days = (int) ($args[$kind === 'overdue' ? 'days_after' : 'days_before'] ?? 0);
        } elseif ($kindOrDays === 'overdue' || $kindOrDays === 'upcoming') {
            $kind = $kindOrDays;
            $days = is_numeric($daysArg) ? (int) $daysArg : 0;
        } else {
            // Backward compatibility for legacy positional upcoming reminder args: ($uuid, $daysBefore).
            $kind = 'upcoming';
            $days = is_numeric($kindOrDays) ? (int) $kindOrDays : (is_numeric($daysArg) ? (int) $daysArg : 0);
        }

        $this->reminders->send($uuid, $kind, $days);
    }

    public function processRetry(mixed $args = null): void
    {
        $initial = $this->scheduleFromArgs($args);
        if (! is_array($initial) || (string) ($initial['status'] ?? '') !== ScheduleStatus::RetryScheduled->value) {
            return;
        }

        $scheduleId = (int) $initial['id'];
        $now = $this->clock->now();

        $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $now): void {
                $schedule = $this->schedules->find($scheduleId);
                if (! is_array($schedule) || (string) ($schedule['status'] ?? '') !== ScheduleStatus::RetryScheduled->value) {
                    return;
                }

                if ((string) ($schedule['collection_engine'] ?? '') === 'fluentcart_subscription') {
                    if ((string) ($schedule['collection_mode'] ?? '') === 'require_auto') {
                        $this->schedules->update($scheduleId, [
                            'status' => ScheduleStatus::Failed->value,
                            'next_retry_at_gmt' => null,
                        ]);
                        $this->events->record(
                            $scheduleId,
                            'retry_failed_require_auto',
                            'Automatic retry needs gateway/operator recovery; manual fallback is disabled.',
                            [],
                            'warning',
                        );

                        return;
                    }

                    $cancelOutcome = $this->cancelLinkedSubscription($schedule, 'fallback_to_manual_payment_link');
                    if ($cancelOutcome === LinkedSubscriptionCanceler::FAILED) {
                        $this->schedules->update($scheduleId, [
                            'status' => ScheduleStatus::Failed->value,
                            'next_retry_at_gmt' => null,
                        ]);
                        $this->jobScheduler->unscheduleFor($schedule);
                        $this->events->record(
                            $scheduleId,
                            'subscription_cancel_failed',
                            'Remote subscription cancellation failed; aborted fallback to manual payment link to prevent double-charging.',
                            [
                                'reason' => 'fallback_to_manual_payment_link',
                                'fluentcart_subscription_id' => (int) ($schedule['fluentcart_subscription_id'] ?? 0),
                            ],
                            'error',
                        );

                        return;
                    }

                    $update = [
                        'collection_engine' => 'native_payment_link',
                        'next_retry_at_gmt' => null,
                    ];
                    if ($cancelOutcome === LinkedSubscriptionCanceler::CANCELED) {
                        $update['native_subscription_status'] = 'canceled';
                    }

                    $this->schedules->update($scheduleId, $update);
                    $schedule = $this->schedules->find($scheduleId) ?? $schedule;
                }

                $this->dueProcessor->process($schedule, $now);
            },
            static function (): void {
            },
            $now,
        );
    }

    private function locks(): ScheduleLockManager
    {
        return $this->locks ?? new ScheduleLockManager($this->schedules);
    }

    /**
     * @param array<string, mixed> $schedule
     * @return LinkedSubscriptionCanceler::ALREADY_INACTIVE|LinkedSubscriptionCanceler::CANCELED|LinkedSubscriptionCanceler::FAILED
     */
    private function cancelLinkedSubscription(array $schedule, string $reason): string
    {
        return $this->subscriptionCanceler->cancel($schedule, $reason);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scheduleFromArgs(mixed $args): ?array
    {
        $uuid = $this->uuid($args);

        return $uuid !== '' ? $this->schedules->findByUuid($uuid) : null;
    }

    private function uuid(mixed $args): string
    {
        if (is_string($args)) {
            return trim($args);
        }

        return is_array($args) && is_scalar($args['schedule_uuid'] ?? null)
            ? trim((string) $args['schedule_uuid'])
            : '';
    }
}
