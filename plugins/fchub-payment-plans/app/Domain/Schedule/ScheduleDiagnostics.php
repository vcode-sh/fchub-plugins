<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Support\Redactor;

final readonly class ScheduleDiagnostics
{
    public function __construct(
        private EventRepository $events,
        private Redactor $redactor = new Redactor(),
    ) {
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    public function forSchedule(array $schedule): array
    {
        $status = (string) ($schedule['status'] ?? '');
        $events = array_map(
            fn (array $event): array => $this->redactor->event($event),
            $this->events->listForSchedule((int) ($schedule['id'] ?? 0), 25),
        );

        return [
            'status' => $status,
            'collection_engine' => (string) ($schedule['collection_engine'] ?? ''),
            'next_action' => $this->nextAction($schedule),
            'locked' => trim((string) ($schedule['locked_at_gmt'] ?? '')) !== '',
            'next_retry_at_gmt' => $schedule['next_retry_at_gmt'] ?? null,
            'recent_events' => $events,
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function nextAction(array $schedule): string
    {
        $status = ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''));

        return match ($status) {
            ScheduleStatus::Paid => 'No action required. Balance is paid.',
            ScheduleStatus::Canceled => 'No action required. Schedule is canceled.',
            ScheduleStatus::Expired => 'Set a new due date to reopen the payment link, mark the balance as paid, or cancel the schedule.',
            ScheduleStatus::RetryScheduled => 'Wait for the scheduled retry or run admin retry now.',
            ScheduleStatus::ManualRequired => 'Send or copy the native FluentCart balance payment link.',
            ScheduleStatus::Failed => 'Review the audit events and choose retry, payment link, cancel, or mark paid.',
            ScheduleStatus::AutoScheduled,
            ScheduleStatus::Due => 'Wait for FluentCart renewal proof or recover through manual fallback if the subscription fails.',
            default => 'Wait for due processing.',
        };
    }
}
