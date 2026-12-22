<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Storage\ScheduleRepository;

/**
 * Queues the jobs that open plans are missing. Version 1.1.0 queued one job per type for the whole shop, so every
 * other plan lost its due processing and most of its reminders. Migrations runs this once after the update.
 */
final readonly class ScheduleJobRestorer
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private ScheduleRepository $schedules,
        private ScheduleLockManager $locks,
        private ScheduleJobScheduler $jobs,
        private DueScheduleProcessor $dueProcessor,
    ) {
    }

    /**
     * @return bool False when some plans could not be checked, because Action Scheduler is not running yet or another
     *              process holds the plan. Running it again is safe: existing jobs are kept.
     */
    public function restore(): bool
    {
        $complete = true;
        $lastId = 0;

        while (($batch = $this->schedules->findOpenAfter($lastId, self::BATCH_SIZE)) !== []) {
            if (did_action('action_scheduler_init') === 0) {
                return false;
            }

            foreach ($batch as $schedule) {
                $lastId = (int) $schedule['id'];
                $complete = $this->restoreFor($lastId) && $complete;
            }
        }

        return $complete;
    }

    private function restoreFor(int $scheduleId): bool
    {
        return $this->locks->withLock(
            $scheduleId,
            function () use ($scheduleId): bool {
                $schedule = $this->schedules->find($scheduleId);
                if (is_array($schedule) && ! ScheduleStatus::fromSlug((string) $schedule['status'])?->isClosed()) {
                    $this->jobs->scheduleFor($schedule, $this->needsDueJob($schedule));
                }

                return true;
            },
            static fn (): bool => false,
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function needsDueJob(array $schedule): bool
    {
        if ((string) $schedule['due_at_gmt'] > gmdate('Y-m-d H:i:s')) {
            return true;
        }

        // A planned retry does the work of the due job, at its own time.
        return (string) $schedule['status'] !== ScheduleStatus::RetryScheduled->value
            && $this->dueProcessor->needsProcessing($schedule);
    }
}
