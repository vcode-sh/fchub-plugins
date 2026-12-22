<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\AutomaticCollection;

use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\Domain\Schedule\RetryPlanner;
use FChubPaymentPlans\Domain\Schedule\ScheduleJobScheduler;
use FChubPaymentPlans\Domain\Schedule\ScheduleLockManager;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\OrderActivityLogger;
use FChubPaymentPlans\FluentCart\PaymentPlanOrderMeta;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;

final readonly class NativeRenewalTracker
{
    public function __construct(
        private ScheduleRepository $schedules,
        private EventRepository $events,
        private RetryPlanner $retries,
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private ScheduleJobScheduler $jobScheduler = new ScheduleJobScheduler(),
        private OrderActivityLogger $activityLogger = new OrderActivityLogger(),
        private ?ScheduleEmailService $emails = null,
        private ?ScheduleLockManager $locks = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renewed(array $data, \DateTimeImmutable $now): bool
    {
        $initial = $this->scheduleFromData($data);
        $order = $data['order'] ?? null;
        if (! is_array($initial) || ! is_object($order)) {
            return false;
        }

        $scheduleId = (int) $initial['id'];

        return $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $data, $order, $now): bool {
                $schedule = $this->schedules->find($scheduleId);
                if (! is_array($schedule) || ! $this->paidEnough($order, $schedule)) {
                    return false;
                }

                if ($this->status($schedule)?->isFinal()) {
                    return false;
                }

                $transactionId = $this->resolveTransactionId($data['transaction'] ?? null, $order);

                $this->orderMeta->writeRenewal($order, $scheduleId, $this->snapshot($schedule));
                $this->schedules->update($scheduleId, [
                    'status' => ScheduleStatus::Paid->value,
                    'native_renewal_order_id' => $this->intProperty($order, 'id'),
                    'balance_transaction_id' => $transactionId,
                    'native_subscription_status' => $this->nullableString($this->property($data['subscription'] ?? null, 'status')),
                    'paid_at_gmt' => $this->format($now),
                    'next_retry_at_gmt' => null,
                ]);
                $this->events->record($scheduleId, 'native_renewal_paid', 'Native FluentCart renewal paid the scheduled balance.', [
                    'renewal_order_id' => $this->intProperty($order, 'id'),
                    'transaction_id' => $transactionId,
                ]);
                $renewalOrderId = $this->intProperty($order, 'id');
                $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
                $this->activityLogger->logOrder(
                    $order,
                    __('Automatic payment plan balance collected', Constants::TEXT_DOMAIN),
                    sprintf(
                        /* translators: %d: payment plan schedule ID. */
                        __('Automatic renewal collected the remaining balance for schedule #%d.', Constants::TEXT_DOMAIN),
                        $scheduleId,
                    ),
                    'info',
                );
                if ($depositOrderId > 0 && $depositOrderId !== $renewalOrderId) {
                    $this->activityLogger->logOrder(
                        $depositOrderId,
                        __('Automatic payment plan balance collected', Constants::TEXT_DOMAIN),
                        sprintf(
                            /* translators: 1: renewal order ID, 2: schedule ID. */
                            __('Automatic renewal order #%1$d settled schedule #%2$d.', Constants::TEXT_DOMAIN),
                            $renewalOrderId,
                            $scheduleId,
                        ),
                        'info',
                    );
                }
                $subscriptionTarget = is_object($data['subscription'] ?? null)
                    ? $data['subscription']
                    : (int) ($schedule['fluentcart_subscription_id'] ?? 0);
                $this->activityLogger->logSubscription(
                    $subscriptionTarget,
                    __('Automatic payment plan balance collected', Constants::TEXT_DOMAIN),
                    sprintf(
                        /* translators: %d: payment plan schedule ID. */
                        __('Schedule #%d completed via automatic renewal.', Constants::TEXT_DOMAIN),
                        $scheduleId,
                    ),
                    'info',
                );

                $updatedSchedule = $this->schedules->find($scheduleId) ?? array_replace($schedule, [
                    'status' => ScheduleStatus::Paid->value,
                    'native_renewal_order_id' => $renewalOrderId,
                    'balance_transaction_id' => $transactionId,
                    'paid_at_gmt' => $this->format($now),
                ]);
                $this->notifyBalancePaid($updatedSchedule);

                return true;
            },
            static fn (): bool => false,
            $now,
        );
    }

    /**
     * FluentCart 2.3.5 marks a times=1 subscription completed and dispatches
     * subscription_eot when the single renewal succeeds (skipping subscription_renewed
     * in Store-Managed mode and firing EOT before renewed in Gateway-Managed mode).
     *
     * @param array<string, mixed> $data
     */
    public function handleEot(array $data, \DateTimeImmutable $now): bool
    {
        $initial = $this->scheduleFromData($data);
        if (! is_array($initial)) {
            return false;
        }

        $scheduleId = (int) $initial['id'];

        return $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $data, $now): bool {
                $schedule = $this->schedules->find($scheduleId);
                if (! is_array($schedule) || $this->status($schedule)?->isFinal()) {
                    return false;
                }

                $subscription = $data['subscription'] ?? null;
                $order = $data['order'] ?? null;

                if (is_object($order) && $this->isRenewalOrderForSchedule($order, $schedule) && $this->paidEnough($order, $schedule)) {
                    return $this->renewed($data, $now);
                }

                $renewalOrder = $this->findPaidRenewalOrder($schedule);
                if ($renewalOrder !== null) {
                    return $this->renewed([
                        'subscription' => $subscription,
                        'order' => $renewalOrder,
                        'transaction' => $data['transaction'] ?? null,
                    ], $now);
                }

                if ($this->subscriptionCompletedByPayment($subscription)) {
                    $transactionId = $this->resolveTransactionId($data['transaction'] ?? null, null, $subscription);

                    $this->schedules->update($scheduleId, [
                        'status' => ScheduleStatus::Paid->value,
                        'balance_transaction_id' => $transactionId,
                        'native_subscription_status' => $this->nullableString($this->property($subscription, 'status')) ?? 'completed',
                        'paid_at_gmt' => $this->format($now),
                        'next_retry_at_gmt' => null,
                    ]);
                    $this->events->record($scheduleId, 'native_renewal_paid', 'Native FluentCart subscription completed at end of term.', [
                        'renewal_order_id' => null,
                        'transaction_id' => $transactionId,
                        'source' => 'subscription_eot',
                    ]);
                    $this->activityLogger->logOrder(
                        (int) ($schedule['deposit_order_id'] ?? 0),
                        __('Automatic payment plan balance collected', Constants::TEXT_DOMAIN),
                        sprintf(
                            /* translators: %d: payment plan schedule ID. */
                            __('Subscription completed at end of term for schedule #%d.', Constants::TEXT_DOMAIN),
                            $scheduleId,
                        ),
                        'info',
                    );
                    $this->activityLogger->logSubscription(
                        is_object($subscription) ? $subscription : (int) ($schedule['fluentcart_subscription_id'] ?? 0),
                        __('Automatic payment plan balance collected', Constants::TEXT_DOMAIN),
                        sprintf(
                            /* translators: %d: payment plan schedule ID. */
                            __('Subscription completed payment plan schedule #%d.', Constants::TEXT_DOMAIN),
                            $scheduleId,
                        ),
                        'info',
                    );

                    $updatedSchedule = $this->schedules->find($scheduleId) ?? array_replace($schedule, [
                        'status' => ScheduleStatus::Paid->value,
                        'balance_transaction_id' => $transactionId,
                        'paid_at_gmt' => $this->format($now),
                    ]);
                    $this->notifyBalancePaid($updatedSchedule);

                    return true;
                }

                return $this->stopped($data, 'native_subscription_eot', $now);
            },
            static fn (): bool => false,
            $now,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public function stopped(array $data, string $eventType, \DateTimeImmutable $now): bool
    {
        $initial = $this->scheduleFromData($data);
        if (! is_array($initial)) {
            return false;
        }

        $scheduleId = (int) $initial['id'];

        return $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $data, $eventType, $now): bool {
                $schedule = $this->schedules->find($scheduleId);
                // A failure after expiry changes nothing: staff decide what happens to an expired schedule.
                if (! is_array($schedule) || $this->status($schedule)?->isFinal() || $this->status($schedule) === ScheduleStatus::Expired) {
                    return false;
                }

                if ($this->isDuplicateStopEvent($scheduleId, $eventType, $now)) {
                    return false;
                }

                $nextRetryAt = $this->retries->nextRetryAt($schedule, $now);
                $fallbackAllowed = (string) ($schedule['collection_mode'] ?? '') !== 'require_auto';
                $status = $nextRetryAt !== null
                    ? ScheduleStatus::RetryScheduled
                    : ($fallbackAllowed ? ScheduleStatus::ManualRequired : ScheduleStatus::Failed);

                $this->schedules->update($scheduleId, [
                    'status' => $status->value,
                    'native_subscription_status' => $this->nullableString($this->property($data['subscription'] ?? null, 'status')),
                    'next_retry_at_gmt' => $nextRetryAt,
                    'attempt_count' => (int) ($schedule['attempt_count'] ?? 0) + 1,
                ]);
                if ($nextRetryAt !== null) {
                    $updated = $this->schedules->find($scheduleId) ?? array_replace($schedule, [
                        'status' => $status->value,
                        'next_retry_at_gmt' => $nextRetryAt,
                    ]);
                    $this->jobScheduler->scheduleRetryFor($updated);
                }
                $this->events->record($scheduleId, $eventType, 'Native FluentCart subscription needs recovery.', [
                    'next_status' => $status->value,
                    'next_retry_at_gmt' => $nextRetryAt,
                    'fallback_allowed' => $fallbackAllowed,
                    'reason' => $this->safeReason($data['reason'] ?? ''),
                    'stopped_at_gmt' => $this->format($now),
                ], 'warning');
                $recoveryDescription = sprintf(
                    /* translators: 1: schedule ID, 2: next schedule status. */
                    __('Automatic balance collection stopped for schedule #%1$d; moved to %2$s.', Constants::TEXT_DOMAIN),
                    $scheduleId,
                    $status->value,
                );
                $this->activityLogger->logOrder(
                    (int) ($schedule['deposit_order_id'] ?? 0),
                    __('Automatic payment plan collection failed', Constants::TEXT_DOMAIN),
                    $recoveryDescription,
                    'warning',
                );
                $this->activityLogger->logSubscription(
                    is_object($data['subscription'] ?? null)
                        ? $data['subscription']
                        : (int) ($schedule['fluentcart_subscription_id'] ?? 0),
                    __('Automatic payment plan collection failed', Constants::TEXT_DOMAIN),
                    $recoveryDescription,
                    'warning',
                );

                return true;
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
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function scheduleFromData(array $data): ?array
    {
        $subscription = $data['subscription'] ?? null;
        $order = $data['order'] ?? null;

        $subscriptionId = $this->intProperty($subscription, 'id');
        if ($subscriptionId > 0) {
            $schedule = $this->schedules->findBySubscriptionId($subscriptionId);
            if (is_array($schedule)) {
                return $schedule;
            }
        }

        if (is_object($order)) {
            $scheduleId = $this->orderMeta->scheduleId($order);
            if ($scheduleId > 0) {
                return $this->schedules->find($scheduleId);
            }
        }

        $orderId = $this->intProperty($order, 'id');

        return $orderId > 0 ? $this->schedules->findByRenewalOrderId($orderId) : null;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function status(array $schedule): ?ScheduleStatus
    {
        return ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''));
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function paidEnough(object $order, array $schedule): bool
    {
        return (string) $this->property($order, 'payment_status') === 'paid'
            && (int) $this->property($order, 'total_paid') >= (int) ($schedule['balance_amount'] ?? 0);
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private function snapshot(array $schedule): array
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];

        return is_array($config['checkout_snapshot'] ?? null) ? $config['checkout_snapshot'] : [];
    }

    private function property(mixed $object, string $property): mixed
    {
        return is_object($object) && isset($object->{$property}) ? $object->{$property} : null;
    }

    private function intProperty(mixed $object, string $property): int
    {
        $value = $this->property($object, $property);

        return is_numeric($value) ? (int) $value : 0;
    }

    private function transactionId(mixed $transaction): ?int
    {
        $id = $this->intProperty($transaction, 'id');

        return $id > 0 ? $id : null;
    }

    private function resolveTransactionId(mixed $transaction, ?object $order = null, mixed $subscription = null): ?int
    {
        $direct = $this->transactionId($transaction);
        if ($direct !== null) {
            return $direct;
        }

        if ($order !== null) {
            $latest = $this->property($order, 'latest_transaction');
            if ($latest === null && method_exists($order, 'getLatestTransaction')) {
                try {
                    $latest = $order->getLatestTransaction();
                } catch (\Throwable) {
                    $latest = null;
                }
            }

            $fromLatest = $this->transactionId($latest);
            if ($fromLatest !== null) {
                return $fromLatest;
            }

            $fromTransactions = $this->latestChargeTransactionId($this->property($order, 'transactions'));
            if ($fromTransactions !== null) {
                return $fromTransactions;
            }
        }

        if (is_object($subscription)) {
            return $this->latestChargeTransactionId($this->property($subscription, 'transactions'));
        }

        return null;
    }

    private function latestChargeTransactionId(mixed $transactions): ?int
    {
        if (! is_iterable($transactions)) {
            return null;
        }

        $bestId = 0;
        foreach ($transactions as $tx) {
            if (! is_object($tx) && ! is_array($tx)) {
                continue;
            }

            $type = is_object($tx) ? ($this->property($tx, 'transaction_type') ?? '') : ($tx['transaction_type'] ?? '');
            $status = is_object($tx) ? ($this->property($tx, 'status') ?? '') : ($tx['status'] ?? '');
            if ((string) $type === 'refund' || (string) $status === 'refunded') {
                continue;
            }

            $id = is_object($tx) ? $this->intProperty($tx, 'id') : (is_numeric($tx['id'] ?? null) ? (int) $tx['id'] : 0);
            if ($id > $bestId) {
                $bestId = $id;
            }
        }

        return $bestId > 0 ? $bestId : null;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function isRenewalOrderForSchedule(object $order, array $schedule): bool
    {
        $orderId = $this->intProperty($order, 'id');
        $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
        if ($orderId > 0 && $depositOrderId > 0 && $orderId === $depositOrderId) {
            return false;
        }

        $type = strtolower(trim((string) ($this->property($order, 'type') ?? '')));
        $parentId = $this->intProperty($order, 'parent_id');

        return $type === 'renewal' || ($depositOrderId > 0 && $parentId === $depositOrderId);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function findPaidRenewalOrder(array $schedule): ?object
    {
        $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
        if ($depositOrderId <= 0 || ! class_exists(\FluentCart\App\Models\Order::class)) {
            return null;
        }

        try {
            $query = \FluentCart\App\Models\Order::query();
            if (! method_exists($query, 'where') || ! method_exists($query, 'get')) {
                return null;
            }

            $query = $query->where('parent_id', $depositOrderId);
            if (! is_object($query)) {
                return null;
            }
            if (method_exists($query, 'orderBy')) {
                $query = $query->orderBy('id', 'DESC');
            }
            if (! is_object($query) || ! method_exists($query, 'get')) {
                return null;
            }

            $orders = $query->get();
            if (! is_iterable($orders)) {
                return null;
            }

            foreach ($orders as $candidate) {
                if (
                    is_object($candidate)
                    && $this->isRenewalOrderForSchedule($candidate, $schedule)
                    && $this->paidEnough($candidate, $schedule)
                ) {
                    return $candidate;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function subscriptionCompletedByPayment(mixed $subscription): bool
    {
        if (! is_object($subscription)) {
            return false;
        }

        $status = strtolower(trim((string) ($this->property($subscription, 'status') ?? '')));
        if ($status === 'completed') {
            return true;
        }

        $billTimes = $this->intProperty($subscription, 'bill_times');
        $billCount = $this->intProperty($subscription, 'bill_count');

        return $billTimes > 0 && $billCount >= $billTimes;
    }

    private function isDuplicateStopEvent(int $scheduleId, string $eventType, \DateTimeImmutable $now): bool
    {
        $recent = $this->events->listForSchedule($scheduleId, 5);
        $nowTs = $now->getTimestamp();

        foreach ($recent as $event) {
            if ((string) ($event['event_type'] ?? '') !== $eventType) {
                continue;
            }

            $context = is_array($event['context'] ?? null) ? $event['context'] : [];
            $stoppedAt = is_scalar($context['stopped_at_gmt'] ?? null) ? trim((string) $context['stopped_at_gmt']) : '';
            if ($stoppedAt === '') {
                continue;
            }

            $recorded = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $stoppedAt, new \DateTimeZone('UTC'));
            if ($recorded instanceof \DateTimeImmutable && abs($nowTs - $recorded->getTimestamp()) < 60) {
                return true;
            }
        }

        return false;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private function safeReason(mixed $reason): string
    {
        if (! is_scalar($reason)) {
            return '';
        }

        $clean = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', (string) $reason) ?? '';

        return trim(strip_tags($clean));
    }

    private function format(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function notifyBalancePaid(array $schedule): void
    {
        try {
            ($this->emails ?? new ScheduleEmailService())->sendBalancePaid($schedule);
        } catch (\Throwable) {
            // Never allow email delivery errors to fail automatic renewal completion.
        }
    }
}
