<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Domain\Balance\BalanceCompletionService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\FluentCart\OrderActivityLogger;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\Hooks;

final readonly class ScheduleRecoveryService
{
    public function __construct(
        private ScheduleRepository $schedules,
        private EventRepository $events,
        private RetryPlanner $retries,
        private NativeBalanceOrderFactory $orders,
        private ?BalanceOrderLinkService $links = null,
        private BalanceOrderSchedulePolicy $policy = new BalanceOrderSchedulePolicy(),
        private ScheduleJobScheduler $jobScheduler = new ScheduleJobScheduler(),
        private ?BalanceCompletionService $balanceCompletion = null,
        private OrderActivityLogger $activityLogger = new OrderActivityLogger(),
        private ?ScheduleEmailService $emails = null,
        private ?ScheduleLockManager $locks = null,
        private LinkedSubscriptionCanceler $subscriptionCanceler = new LinkedSubscriptionCanceler(),
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function retry(string $uuid, \DateTimeImmutable $now, int $actorId = 0): ?array
    {
        return $this->withMutableScheduleLock($uuid, function (array $schedule) use ($now, $actorId): ?array {
            $this->assertLinkNotExpired($schedule, $now);
            $nextRetryAt = $this->retries->nextRetryAt($schedule, $now) ?? $this->format($now);
            $this->schedules->update((int) $schedule['id'], [
                'status' => ScheduleStatus::RetryScheduled->value,
                'next_retry_at_gmt' => $nextRetryAt,
            ]);
            $updated = $this->schedules->find((int) $schedule['id']);
            if (is_array($updated)) {
                $this->jobScheduler->scheduleRetryFor($updated);
            }
            $this->events->record((int) $schedule['id'], 'admin_retry_scheduled', 'Admin scheduled another retry for this payment plan.', [
                'next_retry_at_gmt' => $nextRetryAt,
            ], 'info', 'admin', $actorId > 0 ? $actorId : null);

            return $updated;
        }, $now);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cancel(string $uuid, \DateTimeImmutable $now, int $actorId = 0): ?array
    {
        return $this->withMutableScheduleLock($uuid, function (array $schedule) use ($now, $actorId): ?array {
            $cancelOutcome = $this->cancelLinkedSubscription($schedule, 'admin_canceled');
            if ($cancelOutcome === LinkedSubscriptionCanceler::FAILED) {
                $this->recordSubscriptionCancelFailure($schedule, 'admin_canceled', $actorId);

                throw new \DomainException(
                    'Unable to cancel the linked gateway subscription. '
                    . 'Cancel the subscription at the payment gateway before retrying to avoid double-charging.',
                );
            }

            $subscriptionCanceled = $cancelOutcome === LinkedSubscriptionCanceler::CANCELED;
            $balanceCleanup = $this->balanceCompletion()->cancelUnpaidBalanceOrder($schedule, 'admin_canceled');

            $update = [
                'status' => ScheduleStatus::Canceled->value,
                'canceled_at_gmt' => $this->format($now),
                'next_retry_at_gmt' => null,
            ];
            if ($subscriptionCanceled) {
                $update['native_subscription_status'] = 'canceled';
            }

            $this->schedules->update((int) $schedule['id'], $update);
            $this->jobScheduler->unscheduleFor($schedule);
            $this->events->record((int) $schedule['id'], 'admin_canceled', 'Admin canceled this payment plan schedule.', [
                'balance_order_cleanup' => $balanceCleanup,
                'subscription_canceled' => $subscriptionCanceled,
                'subscription_cancel_outcome' => $cancelOutcome,
            ], 'warning', 'admin', $actorId ?: null);
            $this->activityLogger->logOrder(
                (int) ($schedule['deposit_order_id'] ?? 0),
                __('Payment plan canceled by admin', Constants::TEXT_DOMAIN),
                sprintf(
                    /* translators: %d: payment plan schedule ID. */
                    __('Schedule #%d was canceled by an administrator.', Constants::TEXT_DOMAIN),
                    (int) $schedule['id'],
                ),
                'warning',
            );
            if ($subscriptionCanceled) {
                $this->activityLogger->logSubscription(
                    (int) ($schedule['fluentcart_subscription_id'] ?? 0),
                    __('Payment plan canceled by admin', Constants::TEXT_DOMAIN),
                    sprintf(
                        /* translators: %d: payment plan schedule ID. */
                        __('Schedule #%d was canceled by an administrator.', Constants::TEXT_DOMAIN),
                        (int) $schedule['id'],
                    ),
                    'warning',
                );
            }

            $updated = $this->schedules->find((int) $schedule['id']);
            if (is_array($updated)) {
                $this->notifyScheduleCanceled($updated, 'Admin canceled this payment plan schedule.');
            }

            return $updated;
        }, $now);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function markPaid(string $uuid, \DateTimeImmutable $now, int $actorId = 0): ?array
    {
        return $this->withMutableScheduleLock($uuid, function (array $schedule) use ($now, $actorId): ?array {
            $cancelOutcome = $this->cancelLinkedSubscription($schedule, 'admin_marked_paid');
            if ($cancelOutcome === LinkedSubscriptionCanceler::FAILED) {
                $this->recordSubscriptionCancelFailure($schedule, 'admin_marked_paid', $actorId);

                throw new \DomainException(
                    'Unable to cancel the linked gateway subscription. '
                    . 'Cancel the subscription at the payment gateway before marking paid to avoid double-charging.',
                );
            }

            $subscriptionCanceled = $cancelOutcome === LinkedSubscriptionCanceler::CANCELED;
            $balanceCleanup = $this->balanceCompletion()->cancelUnpaidBalanceOrder($schedule, 'admin_marked_paid');

            $update = [
                'status' => ScheduleStatus::Paid->value,
                'paid_at_gmt' => $this->format($now),
                'next_retry_at_gmt' => null,
            ];
            if ($subscriptionCanceled) {
                $update['native_subscription_status'] = 'canceled';
            }

            $this->schedules->update((int) $schedule['id'], $update);
            $this->jobScheduler->unscheduleFor($schedule);
            $this->events->record(
                (int) $schedule['id'],
                'admin_marked_paid',
                'Admin marked the remaining balance as paid manually.',
                [
                    'balance_order_cleanup' => $balanceCleanup,
                    'subscription_canceled' => $subscriptionCanceled,
                    'subscription_cancel_outcome' => $cancelOutcome,
                ],
                'warning',
                'admin',
                $actorId ?: null,
            );
            $this->activityLogger->logOrder(
                (int) ($schedule['deposit_order_id'] ?? 0),
                __('Payment plan marked paid by admin', Constants::TEXT_DOMAIN),
                sprintf(
                    /* translators: %d: payment plan schedule ID. */
                    __('Remaining balance for schedule #%d was marked paid manually.', Constants::TEXT_DOMAIN),
                    (int) $schedule['id'],
                ),
                'info',
            );

            $updated = $this->schedules->find((int) $schedule['id']);
            if (is_array($updated)) {
                do_action(Hooks::BALANCE_PAID, $updated);
                $this->notifyBalancePaid($updated);
            }

            return $updated;
        }, $now);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function reschedule(string $uuid, string $dueAtGmt, string $dueAtLocal, string $timezone, int $actorId = 0): ?array
    {
        if ($dueAtGmt === '') {
            return null;
        }

        return $this->withMutableScheduleLock($uuid, function (array $schedule) use ($dueAtGmt, $dueAtLocal, $timezone, $actorId): ?array {
            if (ScheduleStatus::fromSlug((string) $schedule['status']) === ScheduleStatus::Expired) {
                $schedule = $this->switchToPaymentLink($schedule, $actorId);
            }

            if ($this->isActiveAutomaticSubscriptionSchedule($schedule)) {
                throw new \DomainException(
                    'Automatic gateway-managed subscriptions cannot be rescheduled remotely. Convert this schedule to manual collection first.',
                );
            }

            $this->schedules->update((int) $schedule['id'], [
                'status' => ScheduleStatus::Pending->value,
                'due_at_gmt' => $dueAtGmt,
                'due_at_local' => $dueAtLocal !== '' ? $dueAtLocal : $dueAtGmt,
                'due_timezone' => $timezone !== '' ? $timezone : 'UTC',
                'next_retry_at_gmt' => null,
            ]);
            $schedule = $this->schedules->find((int) $schedule['id']) ?? $schedule;
            $resolved = $this->policy->resolveForRescheduled($schedule, $dueAtGmt);
            $this->schedules->update((int) $schedule['id'], [
                'expires_at_gmt' => $resolved['expires_at_gmt'],
                'config' => $this->policy->withPersistedBalanceOrderConfig($resolved['config'], $resolved),
            ]);
            $updated = $this->schedules->find((int) $schedule['id']);
            if (is_array($updated)) {
                $this->jobScheduler->rescheduleFor($updated);
            }
            $this->events->record((int) $schedule['id'], 'admin_rescheduled', 'Admin rescheduled the remaining-balance due date.', [
                'due_at_gmt' => $dueAtGmt,
                'payable_from_gmt' => $resolved['payable_from_gmt'],
                'expires_at_gmt' => $resolved['expires_at_gmt'],
                'subscription_synced' => false,
            ], 'info', 'admin', $actorId ?: null);
            $this->activityLogger->logOrder(
                (int) ($schedule['deposit_order_id'] ?? 0),
                __('Payment plan due date rescheduled', Constants::TEXT_DOMAIN),
                sprintf(
                    /* translators: 1: schedule ID, 2: new due date. */
                    __('Schedule #%1$d rescheduled to %2$s.', Constants::TEXT_DOMAIN),
                    (int) $schedule['id'],
                    $dueAtLocal !== '' ? $dueAtLocal : $dueAtGmt,
                ),
                'info',
            );

            return $updated;
        });
    }

    /**
     * @return array{schedule: array<string, mixed>, payment_link: string}|null
     */
    public function paymentLink(string $uuid, \DateTimeImmutable $now, int $actorId = 0): ?array
    {
        return $this->withMutableScheduleLock($uuid, function (array $schedule) use ($now, $actorId): array {
            $this->assertLinkNotExpired($schedule, $now);
            $result = $this->orders->createOrReuseForSchedule($schedule, false);
            $fresh = $this->schedules->find((int) $schedule['id']) ?? $schedule;
            $paymentLink = $this->deliveryLink($fresh, $result->url());
            $this->events->record((int) $schedule['id'], 'admin_payment_link_prepared', 'Admin prepared a remaining-balance payment link.', [
                'balance_order_id' => $result->orderId(),
            ], 'info', 'admin', $actorId ?: null);
            $this->activityLogger->logOrder(
                (int) ($schedule['deposit_order_id'] ?? 0),
                __('Payment plan balance link generated', Constants::TEXT_DOMAIN),
                sprintf(
                    /* translators: 1: schedule ID, 2: balance order ID. */
                    __('Remaining-balance payment link prepared for schedule #%1$d (order #%2$d).', Constants::TEXT_DOMAIN),
                    (int) $schedule['id'],
                    $result->orderId(),
                ),
                'info',
            );

            return [
                'schedule' => $this->schedules->find((int) $schedule['id']) ?? $fresh,
                'payment_link' => $paymentLink,
            ];
        });
    }

    /**
     * @return array{processed: int, created: int, reused: int, skipped: int}
     */
    public function backfillNativeBalanceOrders(int $limit = 0): array
    {
        $rows = $this->schedules->list($limit > 0 ? $limit : 5000);
        $result = [
            'processed' => 0,
            'created' => 0,
            'reused' => 0,
            'skipped' => 0,
        ];

        foreach ($rows as $schedule) {
            if (! $this->isBackfillCandidate($schedule)) {
                continue;
            }

            $result['processed']++;

            try {
                $factoryResult = $this->orders->createOrReuseForSchedule($schedule, false);
                $fresh = $this->schedules->find((int) $schedule['id']) ?? $schedule;
                $this->events->record(
                    (int) $schedule['id'],
                    'balance_order_backfilled',
                    'Remaining-balance order backfilled for an existing manual schedule.',
                    [
                        'balance_order_id' => $factoryResult->orderId(),
                        'created_new_order' => $factoryResult->createdNewOrder(),
                    ],
                    'info',
                    'system',
                );
                $result[$factoryResult->createdNewOrder() ? 'created' : 'reused']++;
                $schedule = $fresh;
            } catch (\Throwable) {
                $result['skipped']++;
            }
        }

        return $result;
    }

    /**
     * @template T
     * @param callable(array<string, mixed>): T $callback
     * @return T|null
     */
    private function withMutableScheduleLock(string $uuid, callable $callback, ?\DateTimeImmutable $now = null): mixed
    {
        $initial = $this->mutableSchedule($uuid);
        if ($initial === null) {
            return null;
        }

        return $this->locks()->withLock(
            (int) $initial['id'],
            function () use ($uuid, $callback): mixed {
                $fresh = $this->mutableSchedule($uuid);
                if ($fresh === null) {
                    return null;
                }

                return $callback($fresh);
            },
            static function (): never {
                throw new \DomainException('This payment plan schedule is currently locked by another process. Please try again.');
            },
            $now,
        );
    }

    private function locks(): ScheduleLockManager
    {
        return $this->locks ?? new ScheduleLockManager($this->schedules);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function mutableSchedule(string $uuid): ?array
    {
        $schedule = $uuid !== '' ? $this->schedules->findByUuid($uuid) : null;
        if (! is_array($schedule)) {
            return null;
        }

        return ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''))?->isFinal() ? null : $schedule;
    }

    /**
     * Handing out or emailing an expired link would send the customer to a refusal. Extending it silently would move
     * a date the shop has set, so staff are asked to choose the new one.
     *
     * @param array<string, mixed> $schedule
     */
    private function assertLinkNotExpired(array $schedule, \DateTimeImmutable $now): void
    {
        $isExpired = ScheduleStatus::fromSlug((string) ($schedule['status'] ?? '')) === ScheduleStatus::Expired
            || (! $this->isActiveAutomaticSubscriptionSchedule($schedule) && $this->policy->isExpired($schedule, $this->format($now)));

        if ($isExpired) {
            throw new \DomainException(
                __('The payment link for this schedule has expired. Set a new due date to make it work again.', Constants::TEXT_DOMAIN),
            );
        }
    }

    /**
     * An expired automatic schedule continues by payment link. The subscription goes first: as long as the card could
     * still be charged, the customer must not get a second way to pay.
     *
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private function switchToPaymentLink(array $schedule, int $actorId): array
    {
        if (! $this->isActiveAutomaticSubscriptionSchedule($schedule)) {
            return $schedule;
        }

        $outcome = $this->cancelLinkedSubscription($schedule, 'admin_rescheduled');
        if ($outcome === LinkedSubscriptionCanceler::FAILED) {
            $this->recordSubscriptionCancelFailure($schedule, 'admin_rescheduled', $actorId);

            throw new \DomainException(
                'Unable to cancel the linked gateway subscription. '
                . 'Cancel the subscription at the payment gateway before setting a new due date to avoid double-charging.',
            );
        }

        $update = ['collection_engine' => 'native_payment_link'];
        if ($outcome === LinkedSubscriptionCanceler::CANCELED) {
            $update['native_subscription_status'] = 'canceled';
        }
        $this->schedules->update((int) $schedule['id'], $update);

        return array_replace($schedule, $update);
    }

    private function format(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function deliveryLink(array $schedule, string $url): string
    {
        return $this->links instanceof BalanceOrderLinkService ? $this->links->withGuestToken($url, $schedule) : $url;
    }

    private function balanceCompletion(): BalanceCompletionService
    {
        return $this->balanceCompletion ?? new BalanceCompletionService($this->schedules, $this->events, locks: $this->locks());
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
     * @param array<string, mixed> $schedule
     */
    private function recordSubscriptionCancelFailure(array $schedule, string $reason, int $actorId): void
    {
        $this->events->record(
            (int) $schedule['id'],
            'subscription_cancel_failed',
            'Remote subscription cancellation failed; schedule status was not changed to prevent double-charging.',
            [
                'reason' => $reason,
                'fluentcart_subscription_id' => (int) ($schedule['fluentcart_subscription_id'] ?? 0),
            ],
            'error',
            'admin',
            $actorId ?: null,
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function isActiveAutomaticSubscriptionSchedule(array $schedule): bool
    {
        return (string) ($schedule['collection_engine'] ?? '') === 'fluentcart_subscription'
            || (string) ($schedule['status'] ?? '') === ScheduleStatus::AutoScheduled->value;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function isBackfillCandidate(array $schedule): bool
    {
        return (string) ($schedule['collection_engine'] ?? '') === 'native_payment_link'
            && (int) ($schedule['balance_order_id'] ?? 0) <= 0
            && ! in_array(
                ScheduleStatus::fromSlug((string) ($schedule['status'] ?? '')),
                [ScheduleStatus::Paid, ScheduleStatus::Canceled, ScheduleStatus::Expired],
                true,
            );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function notifyBalancePaid(array $schedule): void
    {
        try {
            ($this->emails ?? new ScheduleEmailService())->sendBalancePaid($schedule);
        } catch (\Throwable) {
            // Never allow email delivery errors to fail manual balance settlement.
        }
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function notifyScheduleCanceled(array $schedule, string $reason): void
    {
        try {
            ($this->emails ?? new ScheduleEmailService())->sendScheduleCanceled($schedule, $reason);
        } catch (\Throwable) {
            // Never allow email delivery errors to fail schedule cancellation.
        }
    }
}
