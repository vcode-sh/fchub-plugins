<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;

final readonly class DueScheduleProcessor
{
    public function __construct(
        private ScheduleRepository $schedules,
        private EventRepository $events,
        private ScheduleLockManager $locks,
        private NativeBalanceOrderFactory $orders,
        private ScheduleEmailService $emails,
        private BalanceOrderSchedulePolicy $policy = new BalanceOrderSchedulePolicy(),
    ) {
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function process(array $schedule, \DateTimeImmutable $now): bool
    {
        if (! $this->needsProcessing($schedule)) {
            return false;
        }

        $scheduleId = (int) ($schedule['id'] ?? 0);

        return $this->locks->withLock(
            $scheduleId,
            function () use ($scheduleId, $now): bool {
                $fresh = $this->schedules->find($scheduleId);
                if (! is_array($fresh) || ! $this->needsProcessing($fresh)) {
                    return false;
                }

                return (string) ($fresh['collection_engine'] ?? '') === 'fluentcart_subscription'
                    ? $this->markAutomaticDue($fresh)
                    : $this->prepareManualBalance($fresh, $now);
            },
            static fn (): bool => false,
            $now,
        );
    }

    /**
     * Whether a schedule that has reached its due date still waits for its due processing.
     *
     * @param array<string, mixed> $schedule
     */
    public function needsProcessing(array $schedule): bool
    {
        $status = ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''));
        if ($status?->isClosed()) {
            return false;
        }

        $scheduleId = (int) ($schedule['id'] ?? 0);
        if ($status === ScheduleStatus::ManualRequired) {
            return ! $this->paymentLinkAlreadyProcessed($scheduleId);
        }

        if ((string) ($schedule['collection_engine'] ?? '') === 'fluentcart_subscription') {
            // Later stages of an automatic renewal must not fall back to "due": that would drop a planned retry.
            return ! in_array($status, [ScheduleStatus::Due, ScheduleStatus::RetryScheduled, ScheduleStatus::Overdue], true);
        }

        return $status !== ScheduleStatus::Overdue
            || ! $this->paymentLinkAlreadyProcessed($scheduleId, (string) ($schedule['due_at_gmt'] ?? ''));
    }

    private function paymentLinkAlreadyProcessed(int $scheduleId, string $sinceGmt = ''): bool
    {
        if ($scheduleId <= 0) {
            return true;
        }

        foreach ($this->events->listForSchedule($scheduleId, 200) as $event) {
            if (
                in_array((string) ($event['event_type'] ?? ''), [
                'balance_payment_link_sent',
                'balance_payment_link_delivery_skipped',
                ], true)
                && (string) ($event['created_at_gmt'] ?? '') >= $sinceGmt
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function markAutomaticDue(array $schedule): bool
    {
        if ((string) ($schedule['status'] ?? '') !== ScheduleStatus::Due->value) {
            $this->schedules->update((int) $schedule['id'], ['status' => ScheduleStatus::Due->value]);
            $this->events->record(
                (int) $schedule['id'],
                'native_subscription_due',
                'Automatic balance is due and waiting for the renewal payment to land.',
            );
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function prepareManualBalance(array $schedule, \DateTimeImmutable $now): bool
    {
        if ($this->policy->isExpired($schedule, $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'))) {
            $this->schedules->update((int) $schedule['id'], [
                'status' => ScheduleStatus::Expired->value,
                'next_retry_at_gmt' => null,
            ]);
            $this->events->record(
                (int) $schedule['id'],
                'schedule_expired',
                'The payment link had expired before the balance was processed as due, so no link was sent.',
                [],
                'warning',
            );

            return false;
        }

        $result = $this->orders->createOrReuseForSchedule($schedule);
        $updatedSchedule = $this->schedules->find((int) $schedule['id']) ?? $schedule;
        $resolved = $this->policy->resolveForSchedule($updatedSchedule);
        $config = $this->policy->withPersistedBalanceOrderConfig($resolved['config'], $resolved);

        $this->schedules->update((int) $schedule['id'], [
            'status' => ScheduleStatus::ManualRequired->value,
            'expires_at_gmt' => $resolved['expires_at_gmt'],
            'config' => $config,
        ]);

        $sent = $this->emails->sendPaymentLink(
            $this->schedules->find((int) $schedule['id']) ?? $updatedSchedule,
            $result->url(),
        );
        $this->events->record(
            (int) $schedule['id'],
            'balance_payment_available',
            'Remaining balance is now ready to pay.',
            [
                'balance_order_id' => $result->orderId(),
                'payable_from_gmt' => $resolved['payable_from_gmt'],
            ],
        );
        $this->events->record(
            (int) $schedule['id'],
            $sent ? 'balance_payment_link_sent' : 'balance_payment_link_delivery_skipped',
            $sent
                ? 'Remaining-balance payment link sent to the customer.'
                : 'Remaining-balance payment link is ready, but no customer email address was available.',
            [
                'balance_order_id' => $result->orderId(),
                'sent' => $sent,
            ],
            $sent ? 'info' : 'warning',
        );

        return true;
    }
}
