<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;

final readonly class ScheduleReminderService
{
    public function __construct(
        private ScheduleRepository $schedules,
        private EventRepository $events,
        private ScheduleEmailService $emails,
        private BalanceOrderSchedulePolicy $policy = new BalanceOrderSchedulePolicy(),
        private Clock $clock = new Clock(),
        private ?ScheduleLockManager $locks = null,
        private ScheduleJobScheduler $jobs = new ScheduleJobScheduler(),
    ) {
    }

    public function send(string $uuid, string $kind, int $days): bool
    {
        $initial = $uuid !== '' ? $this->schedules->findByUuid($uuid) : null;
        if (! is_array($initial) || $this->isTerminal($initial)) {
            return false;
        }

        $scheduleId = (int) $initial['id'];
        $now = $this->clock->now();

        return $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $kind, $days): bool {
                $schedule = $this->schedules->find($scheduleId);
                if (! is_array($schedule) || $this->isTerminal($schedule)) {
                    return false;
                }

                $nowGmt = $this->nowGmt();
                if ($this->policy->isExpired($schedule, $nowGmt)) {
                    $this->schedules->update($scheduleId, [
                        'status' => ScheduleStatus::Expired->value,
                        'next_retry_at_gmt' => null,
                    ]);
                    $this->events->record(
                        $scheduleId,
                        'schedule_expired',
                        'Payment plan schedule expired before reminder delivery.',
                        ['checked_at_gmt' => $nowGmt],
                        'warning',
                    );

                    return false;
                }

                $kind = $kind === 'overdue' ? 'overdue' : 'upcoming';
                $daysNormalized = max(0, $days);
                $dueAtGmt = is_scalar($schedule['due_at_gmt'] ?? null) ? trim((string) $schedule['due_at_gmt']) : '';
                $legacyKey = $kind . ':' . $daysNormalized;
                $dedupeKey = $dueAtGmt !== '' ? $legacyKey . ':' . $dueAtGmt : $legacyKey;
                if (
                    $this->alreadySent($scheduleId, $dedupeKey, $legacyKey)
                    || $this->jobs->isReminderSuperseded($schedule, $kind, $daysNormalized, $this->clock->now()->getTimestamp())
                ) {
                    return false;
                }

                if (
                    $kind === 'overdue'
                    && $this->isPastDue($schedule, $nowGmt)
                    && (string) ($schedule['status'] ?? '') !== ScheduleStatus::Overdue->value
                ) {
                    $this->schedules->update($scheduleId, [
                        'status' => ScheduleStatus::Overdue->value,
                    ]);
                    $schedule['status'] = ScheduleStatus::Overdue->value;
                    $this->events->record(
                        $scheduleId,
                        'schedule_marked_overdue',
                        'Payment plan balance passed its due date and is now overdue.',
                        ['marked_at_gmt' => $nowGmt],
                        'warning',
                    );
                }

                $sent = $this->emails->sendReminder($schedule, $kind, $daysNormalized);
                $this->events->record(
                    $scheduleId,
                    'schedule_reminder_sent',
                    'Payment plan reminder delivery processed.',
                    [
                        'dedupe_key' => $dedupeKey,
                        'kind' => $kind,
                        'days' => $daysNormalized,
                        'sent' => $sent,
                    ],
                    $sent ? 'info' : 'warning',
                );

                return $sent;
            },
            static fn (): bool => false,
            $now,
        );
    }

    private function locks(): ScheduleLockManager
    {
        return $this->locks ?? new ScheduleLockManager($this->schedules);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function isPastDue(array $schedule, string $nowGmt): bool
    {
        $dueAtGmt = is_scalar($schedule['due_at_gmt'] ?? null) ? trim((string) $schedule['due_at_gmt']) : '';

        return $dueAtGmt !== '' && $dueAtGmt <= $nowGmt;
    }

    private function nowGmt(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function isTerminal(array $schedule): bool
    {
        return ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''))?->isClosed() ?? false;
    }

    private function alreadySent(int $scheduleId, string $dedupeKey, string $legacyKey): bool
    {
        $events = $this->events->listForSchedule($scheduleId, 200);
        $wasRescheduled = false;
        $hasLegacyMatch = false;

        foreach ($events as $event) {
            $type = (string) ($event['event_type'] ?? '');
            if ($type === 'admin_rescheduled') {
                $wasRescheduled = true;
                continue;
            }

            if ($type !== 'schedule_reminder_sent') {
                continue;
            }

            $context = is_array($event['context'] ?? null) ? $event['context'] : [];
            $recordedKey = (string) ($context['dedupe_key'] ?? '');
            if ($recordedKey === $dedupeKey) {
                return true;
            }
            if ($recordedKey === $legacyKey) {
                $hasLegacyMatch = true;
            }
        }

        return ! $wasRescheduled && $hasLegacyMatch;
    }
}
