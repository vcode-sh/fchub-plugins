<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Support\Constants;

final readonly class ScheduleJobScheduler
{
    /**
     * Queues every job the schedule still lacks. Reminders whose date has passed are left out: sent late, they would
     * reach the customer all at once.
     *
     * @param array<string, mixed> $schedule
     * @param bool $withDueJob False when the balance has already been processed as due.
     * @return list<int>
     */
    public function scheduleFor(array $schedule, bool $withDueJob = true): array
    {
        $uuid = $this->stringValue($schedule['uuid'] ?? '');
        $dueAt = $this->timestamp($schedule['due_at_gmt'] ?? null);

        if ($uuid === '' || $dueAt === null || ! function_exists('as_schedule_single_action')) {
            return [];
        }

        $ids = [];
        if ($withDueJob) {
            $ids[] = $this->scheduleOnce($dueAt, Constants::ACTION_PROCESS_DUE, ['schedule_uuid' => $uuid]);
        }

        foreach ($this->reminderDays($schedule) as $daysBefore) {
            $when = $dueAt - ($daysBefore * DAY_IN_SECONDS);
            if ($when <= time()) {
                continue;
            }

            $ids[] = $this->scheduleOnce($when, Constants::ACTION_SEND_REMINDER, [
                'schedule_uuid' => $uuid,
                'kind' => 'upcoming',
                'days_before' => $daysBefore,
            ]);
        }

        foreach ($this->overdueDays($schedule) as $daysAfter) {
            $when = $dueAt + ($daysAfter * DAY_IN_SECONDS);
            if ($when <= time()) {
                continue;
            }

            $ids[] = $this->scheduleOnce($when, Constants::ACTION_SEND_REMINDER, [
                'schedule_uuid' => $uuid,
                'kind' => 'overdue',
                'days_after' => $daysAfter,
            ]);
        }

        $retryAt = $this->timestamp($schedule['next_retry_at_gmt'] ?? null);
        if ($retryAt !== null) {
            $ids[] = $this->scheduleOnce($retryAt, Constants::ACTION_PROCESS_RETRY, ['schedule_uuid' => $uuid]);
        }

        return array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
    }

    /**
     * Whether a later message of the same plan is due already. After a pause in the site's scheduled tasks all missed
     * reminders run together, and only the most recent one still tells the customer something true.
     *
     * @param array<string, mixed> $schedule
     */
    public function isReminderSuperseded(array $schedule, string $kind, int $days, int $now): bool
    {
        $dueAt = $this->timestamp($schedule['due_at_gmt'] ?? null);
        if ($dueAt === null) {
            return false;
        }

        if ($kind !== 'overdue') {
            $later = [$dueAt, ...array_map(static fn (int $day): int => $dueAt - $day * DAY_IN_SECONDS, $this->reminderDays($schedule))];
        } else {
            $later = array_map(static fn (int $day): int => $dueAt + $day * DAY_IN_SECONDS, $this->overdueDays($schedule));
        }
        $own = $dueAt + ($kind === 'overdue' ? $days : -$days) * DAY_IN_SECONDS;

        return array_filter($later, static fn (int $when): bool => $when > $own && $when <= $now) !== [];
    }

    /**
     * Unschedule all pending due, retry, and reminder actions for the schedule.
     *
     * @param array<string, mixed> $schedule
     */
    public function unscheduleFor(array $schedule): void
    {
        $uuid = $this->stringValue($schedule['uuid'] ?? '');
        if ($uuid === '') {
            return;
        }

        $this->unschedule(Constants::ACTION_PROCESS_DUE, ['schedule_uuid' => $uuid]);
        $this->unschedule(Constants::ACTION_PROCESS_RETRY, ['schedule_uuid' => $uuid]);

        foreach ($this->reminderDays($schedule) as $daysBefore) {
            $this->unschedule(Constants::ACTION_SEND_REMINDER, [
                'schedule_uuid' => $uuid,
                'kind' => 'upcoming',
                'days_before' => $daysBefore,
            ]);
            $this->unschedule(Constants::ACTION_SEND_REMINDER, [
                'schedule_uuid' => $uuid,
                'days_before' => $daysBefore,
            ]);
        }

        foreach ($this->overdueDays($schedule) as $daysAfter) {
            $this->unschedule(Constants::ACTION_SEND_REMINDER, [
                'schedule_uuid' => $uuid,
                'kind' => 'overdue',
                'days_after' => $daysAfter,
            ]);
        }
    }

    /**
     * Unschedule pending actions for the schedule and enqueue fresh jobs for its updated dates.
     *
     * @param array<string, mixed> $schedule
     * @return list<int>
     */
    public function rescheduleFor(array $schedule): array
    {
        $uuid = $this->stringValue($schedule['uuid'] ?? '');
        if ($uuid === '') {
            return [];
        }

        $this->unscheduleFor($schedule);

        return $this->scheduleFor($schedule);
    }

    /**
     * Unschedule any pending retry job and enqueue a fresh one for next_retry_at_gmt.
     *
     * @param array<string, mixed> $schedule
     */
    public function scheduleRetryFor(array $schedule): int
    {
        $uuid = $this->stringValue($schedule['uuid'] ?? '');
        $retryAt = $this->timestamp($schedule['next_retry_at_gmt'] ?? null);
        if ($uuid === '' || $retryAt === null || ! function_exists('as_schedule_single_action')) {
            return 0;
        }

        $this->unschedule(Constants::ACTION_PROCESS_RETRY, ['schedule_uuid' => $uuid]);

        return $this->scheduleOnce($retryAt, Constants::ACTION_PROCESS_RETRY, ['schedule_uuid' => $uuid]);
    }

    /**
     * @param array<string, mixed> $args
     */
    private function unschedule(string $hook, array $args): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions($hook, $args, Constants::ACTION_GROUP);

            return;
        }

        if (! function_exists('as_unschedule_action')) {
            return;
        }

        while (as_unschedule_action($hook, $args, Constants::ACTION_GROUP) !== null) {
            // Remove all matching queued occurrences.
        }
    }

    /**
     * Action Scheduler's own "unique" flag is of no use here: it allows one open action per hook and group, whatever
     * the arguments, so a second plan or a second reminder would get no job. Two requests may still queue the same job
     * at the same moment. That is harmless: the due, retry and reminder handlers do their work once, under the
     * schedule's lock.
     *
     * @param array<string, mixed> $args
     */
    private function scheduleOnce(int $timestamp, string $hook, array $args): int
    {
        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action($hook, $args, Constants::ACTION_GROUP)) {
            return 0;
        }

        return (int) as_schedule_single_action($timestamp, $hook, $args, Constants::ACTION_GROUP);
    }

    /**
     * @param array<string, mixed> $schedule
     * @return list<int>
     */
    private function reminderDays(array $schedule): array
    {
        return $this->positiveDays($schedule, 'reminder_days_before', [14, 7, 1]);
    }

    /**
     * @param array<string, mixed> $schedule
     * @return list<int>
     */
    private function overdueDays(array $schedule): array
    {
        return $this->positiveDays($schedule, 'overdue_days_after', [1, 3, 7]);
    }

    /**
     * @param array<string, mixed> $schedule
     * @param list<int> $default
     * @return list<int>
     */
    private function positiveDays(array $schedule, string $key, array $default): array
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $snapshot = is_array($config['checkout_snapshot'] ?? null) ? $config['checkout_snapshot'] : [];
        $profile = is_array($snapshot['product_profile'] ?? null) ? $snapshot['product_profile'] : [];
        $days = $snapshot[$key] ?? $profile[$key] ?? $default;

        if (! is_array($days)) {
            return [];
        }

        $normalized = [];
        foreach ($days as $day) {
            if (is_numeric($day) && (int) $day > 0) {
                $normalized[] = (int) $day;
            }
        }

        return array_values(array_unique($normalized));
    }

    private function timestamp(mixed $date): ?int
    {
        if (! is_scalar($date) || trim((string) $date) === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable((string) $date, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
