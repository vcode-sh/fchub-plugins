<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\LinkedSubscriptionCanceler;
use FChubPaymentPlans\Domain\Schedule\ScheduleLockManager;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\OrderActivityLogger;
use FChubPaymentPlans\FluentCart\PaymentPlanOrderMeta;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\Hooks;
use FluentCart\App\Models\Order;

final readonly class BalanceCompletionService
{
    public function __construct(
        private ScheduleRepository $schedules,
        private ?EventRepository $events = null,
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private OrderActivityLogger $activityLogger = new OrderActivityLogger(),
        private ?ScheduleEmailService $emails = null,
        private ?ScheduleLockManager $locks = null,
        private LinkedSubscriptionCanceler $subscriptionCanceler = new LinkedSubscriptionCanceler(),
    ) {
    }

    public function recordPaidBalanceOrder(Order $order, mixed $transaction = null, ?string $paidAtGmt = null): bool
    {
        if ($this->orderMeta->role($order) !== PaymentPlanOrderRole::Balance) {
            return false;
        }

        $scheduleId = $this->orderMeta->scheduleId($order);
        if ($scheduleId <= 0) {
            return false;
        }

        return $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $order, $transaction, $paidAtGmt): bool {
                $schedule = $this->schedules->find($scheduleId);
                if (! is_array($schedule) || (int) ($schedule['balance_order_id'] ?? 0) !== (int) $order->id) {
                    return false;
                }

                if (ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''))?->isFinal()) {
                    return false;
                }

                if ((string) $order->payment_status !== 'paid' || (int) $order->total_paid < (int) $schedule['balance_amount']) {
                    return false;
                }

                $transactionId = $this->transactionId($transaction);
                $paidAt = $paidAtGmt ?? gmdate('Y-m-d H:i:s');
                $update = [
                    'status' => ScheduleStatus::Paid->value,
                    'balance_order_id' => (int) $order->id,
                    'balance_transaction_id' => $transactionId,
                    'paid_at_gmt' => $paidAt,
                ];
                if ($this->stopLinkedSubscription($schedule)) {
                    $update['native_subscription_status'] = 'canceled';
                }
                $this->schedules->update($scheduleId, $update);

                $this->events?->record($scheduleId, 'balance_paid', 'Remaining-balance payment confirmed.', [
                    'balance_order_id' => (int) $order->id,
                    'transaction_id' => $transactionId,
                ]);
                $this->activityLogger->logOrder(
                    $order,
                    __('Payment plan balance paid', Constants::TEXT_DOMAIN),
                    sprintf(
                        /* translators: %d: payment plan schedule ID. */
                        __('Remaining balance settled and schedule #%d completed.', Constants::TEXT_DOMAIN),
                        $scheduleId,
                    ),
                    'info',
                );
                $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
                if ($depositOrderId > 0 && $depositOrderId !== (int) $order->id) {
                    $this->activityLogger->logOrder(
                        $depositOrderId,
                        __('Payment plan completed', Constants::TEXT_DOMAIN),
                        sprintf(
                            /* translators: 1: balance order ID, 2: schedule ID. */
                            __('Remaining balance paid via order #%1$d; schedule #%2$d completed.', Constants::TEXT_DOMAIN),
                            (int) $order->id,
                            $scheduleId,
                        ),
                        'info',
                    );
                }

                $updatedSchedule = $this->schedules->find($scheduleId) ?? array_replace($schedule, [
                    'status' => ScheduleStatus::Paid->value,
                    'balance_order_id' => (int) $order->id,
                    'balance_transaction_id' => $transactionId,
                    'paid_at_gmt' => $paidAt,
                ]);
                do_action(Hooks::BALANCE_PAID, $updatedSchedule);
                $this->notifyBalancePaid($updatedSchedule);

                return true;
            },
            static fn (): bool => false,
        );
    }

    /**
     * The balance is paid, so a subscription still linked to the schedule must not collect it again. The money has
     * arrived either way: a failed cancellation is reported to staff and never blocks the settlement.
     *
     * @param array<string, mixed> $schedule
     */
    private function stopLinkedSubscription(array $schedule): bool
    {
        $outcome = $this->subscriptionCanceler->cancel($schedule, 'balance_paid');
        if ($outcome === LinkedSubscriptionCanceler::FAILED) {
            $subscriptionId = (int) ($schedule['fluentcart_subscription_id'] ?? 0);
            $this->events?->record(
                (int) $schedule['id'],
                'subscription_cancel_failed',
                'The balance is paid, but the linked subscription could not be canceled. Cancel it at the payment gateway to avoid a second charge.',
                ['reason' => 'balance_paid', 'fluentcart_subscription_id' => $subscriptionId],
                'error',
            );
            $this->activityLogger->logSubscription(
                $subscriptionId,
                __('Payment plan subscription cancel failed', Constants::TEXT_DOMAIN),
                __('The balance is already paid. Cancel this subscription at the payment gateway to avoid a second charge.', Constants::TEXT_DOMAIN),
                'warning',
            );
        }

        return $outcome === LinkedSubscriptionCanceler::CANCELED;
    }

    public function recordRefundedBalanceOrder(Order $order, ?string $refundedAtGmt = null): bool
    {
        $role = $this->orderMeta->role($order);
        if (! in_array($role, [PaymentPlanOrderRole::Balance, PaymentPlanOrderRole::RenewalBalance], true)) {
            return false;
        }

        $scheduleId = $this->orderMeta->scheduleId($order);
        $initial = $scheduleId > 0
            ? $this->schedules->find($scheduleId)
            : ($this->schedules->findByBalanceOrderId((int) $order->id) ?? $this->schedules->findByRenewalOrderId((int) $order->id));

        if (! is_array($initial)) {
            return false;
        }

        $scheduleId = (int) $initial['id'];

        return $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $order, $role, $refundedAtGmt): bool {
                $schedule = $this->schedules->find($scheduleId);
                if (! is_array($schedule)) {
                    return false;
                }

                $matchesBalanceOrder = (int) ($schedule['balance_order_id'] ?? 0) === (int) $order->id;
                $matchesRenewalOrder = (int) ($schedule['native_renewal_order_id'] ?? 0) === (int) $order->id;
                if (! $matchesBalanceOrder && ! $matchesRenewalOrder) {
                    return false;
                }

                if ($this->alreadyRecordedBalanceRefund($scheduleId, (int) $order->id)) {
                    return false;
                }

                $previousStatusSlug = (string) ($schedule['status'] ?? '');
                $previousStatus = ScheduleStatus::fromSlug($previousStatusSlug);
                $resolvedPreviousStatus = $previousStatus instanceof ScheduleStatus ? $previousStatus->value : $previousStatusSlug;
                $nextStatusSlug = $resolvedPreviousStatus;

                if ($previousStatus === ScheduleStatus::Paid) {
                    $nextStatusSlug = ScheduleStatus::ManualRequired->value;
                    $this->schedules->update($scheduleId, [
                        'status' => $nextStatusSlug,
                        'paid_at_gmt' => null,
                        'balance_transaction_id' => null,
                    ]);
                }

                $this->events?->record(
                    $scheduleId,
                    'balance_order_refunded',
                    'Remaining-balance order was fully refunded.',
                    [
                        'order_id' => (int) $order->id,
                        'order_role' => $role->value,
                        'previous_status' => $resolvedPreviousStatus,
                        'next_status' => $nextStatusSlug,
                        'refunded_at_gmt' => $refundedAtGmt ?? gmdate('Y-m-d H:i:s'),
                    ],
                    'warning',
                );
                $this->activityLogger->logOrder(
                    $order,
                    __('Payment plan balance refunded', Constants::TEXT_DOMAIN),
                    sprintf(
                        /* translators: 1: schedule ID, 2: next schedule status. */
                        __('Remaining-balance order refunded; schedule #%1$d status is now %2$s.', Constants::TEXT_DOMAIN),
                        $scheduleId,
                        $nextStatusSlug,
                    ),
                    'warning',
                );
                $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
                if ($depositOrderId > 0 && $depositOrderId !== (int) $order->id) {
                    $this->activityLogger->logOrder(
                        $depositOrderId,
                        __('Payment plan balance refunded', Constants::TEXT_DOMAIN),
                        sprintf(
                            /* translators: 1: refunded balance order ID, 2: schedule ID. */
                            __('Remaining-balance order #%1$d was refunded for schedule #%2$d.', Constants::TEXT_DOMAIN),
                            (int) $order->id,
                            $scheduleId,
                        ),
                        'warning',
                    );
                }

                return true;
            },
            static fn (): bool => false,
        );
    }

    private function locks(): ScheduleLockManager
    {
        return $this->locks ?? new ScheduleLockManager($this->schedules);
    }

    private function alreadyRecordedBalanceRefund(int $scheduleId, int $orderId): bool
    {
        if (! $this->events instanceof EventRepository) {
            return false;
        }

        foreach ($this->events->listForSchedule($scheduleId, 20) as $event) {
            if ((string) ($event['event_type'] ?? '') !== 'balance_order_refunded') {
                continue;
            }

            $context = is_array($event['context'] ?? null) ? $event['context'] : [];
            if ((int) ($context['order_id'] ?? 0) === $orderId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function cancelUnpaidBalanceOrder(array $schedule, string $reason = ''): string
    {
        $orderId = (int) ($schedule['balance_order_id'] ?? 0);
        if ($orderId <= 0 || ! class_exists(Order::class)) {
            return 'missing';
        }

        $order = Order::find($orderId);
        if (! $order instanceof Order || $this->orderMeta->role($order) !== PaymentPlanOrderRole::Balance) {
            return 'missing';
        }

        if ($this->orderMeta->scheduleId($order) !== (int) ($schedule['id'] ?? 0)) {
            return 'missing';
        }

        if ((string) $order->payment_status === 'paid' || (int) $order->total_paid >= (int) ($schedule['balance_amount'] ?? 0)) {
            return 'paid';
        }

        if ((int) $order->total_paid > 0) {
            return 'partial_paid';
        }

        $query = Order::query();
        if (method_exists($query, 'where') && method_exists($query, 'update')) {
            $query->where('id', $orderId)->update([
                'status' => 'canceled',
                'payment_status' => 'failed',
            ]);
        } else {
            $order->status = 'canceled';
            $order->payment_status = 'failed';
        }

        return 'canceled';
    }

    private function transactionId(mixed $transaction): ?int
    {
        if (! is_object($transaction) || ! isset($transaction->id) || ! is_numeric($transaction->id)) {
            return null;
        }

        return (int) $transaction->id;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function notifyBalancePaid(array $schedule): void
    {
        try {
            ($this->emails ?? new ScheduleEmailService())->sendBalancePaid($schedule);
        } catch (\Throwable) {
            // Never allow email delivery errors to fail balance completion.
        }
    }
}
