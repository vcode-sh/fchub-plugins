<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceCompletionService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\DepositScheduleCreator;
use FChubPaymentPlans\Domain\Schedule\LinkedSubscriptionCanceler;
use FChubPaymentPlans\Domain\Schedule\PaidDepositOrder;
use FChubPaymentPlans\Domain\Schedule\ScheduleJobScheduler;
use FChubPaymentPlans\Domain\Schedule\ScheduleLockManager;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatePolicy;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;

final readonly class DepositScheduleHooks
{
    public function __construct(
        private ScheduleRepository $schedules,
        private Clock $clock = new Clock(),
        private ?EventRepository $events = null,
        private DepositScheduleCreator $creator = new DepositScheduleCreator(),
        private ScheduleStatePolicy $statePolicy = new ScheduleStatePolicy(),
        private ScheduleJobScheduler $jobScheduler = new ScheduleJobScheduler(),
        private PaymentPlanSnapshotExtractor $snapshotExtractor = new PaymentPlanSnapshotExtractor(),
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private ?NativeBalanceOrderFactory $balanceOrders = null,
        private ?BalanceCompletionService $balanceCompletion = null,
        private BalanceOrderSchedulePolicy $balancePolicy = new BalanceOrderSchedulePolicy(),
        private ?ScheduleEmailService $emails = null,
        private OrderActivityLogger $activityLogger = new OrderActivityLogger(),
        private ?ScheduleLockManager $locks = null,
        private LinkedSubscriptionCanceler $subscriptionCanceler = new LinkedSubscriptionCanceler(),
    ) {
    }

    public function register(): void
    {
        add_action('fluent_cart/order/after_items_calculated', [$this, 'captureDraftOrder'], 20, 1);
        add_action('fluent_cart/order_paid_done', [$this, 'handlePaidDeposit'], 20, 1);
        add_action('fluent_cart/subscription_activated', [$this, 'handleSubscriptionActivated'], 20, 1);
        add_action('fluent_cart/order_canceled', [$this, 'handleDepositCanceled'], 20, 1);
        add_action('fluent_cart/order_status_changed_to_canceled', [$this, 'handleDepositCanceled'], 20, 1);
        add_action('fluent_cart/order_fully_refunded', [$this, 'handleDepositRefunded'], 20, 1);
        add_action('fluent_cart/order_partially_refunded', [$this, 'handleDepositPartiallyRefunded'], 20, 1);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function captureDraftOrder(array $data): void
    {
        $order = $data['order'] ?? null;
        $snapshot = $this->snapshotExtractor->fromDraftData($data);

        if (! is_object($order) || ! $this->hasPaymentPlanSnapshot($snapshot)) {
            return;
        }

        $this->orderMeta->writeDeposit($order, $snapshot, 0);
        $this->preventPhysicalSubscriptionShippingDoubleCharge($order, $snapshot);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handlePaidDeposit(array $data): void
    {
        $order = $data['order'] ?? null;
        if (! is_object($order)) {
            return;
        }

        $role = $this->orderMeta->role($order);
        if (in_array($role, [PaymentPlanOrderRole::Balance, PaymentPlanOrderRole::RenewalBalance], true)) {
            return;
        }

        $snapshot = $this->snapshotExtractor->fromOrder($order);
        if (! $this->hasPaymentPlanSnapshot($snapshot)) {
            return;
        }

        $this->orderMeta->writeDeposit($order, $snapshot, 0);

        if (! $this->canCreateSchedule($snapshot)) {
            return;
        }

        $subscription = $data['subscription'] ?? null;
        $transaction = $data['transaction'] ?? null;
        $orderId = $this->intProperty($order, 'id');
        $existing = $orderId > 0 ? $this->schedules->findByDepositOrderId($orderId) : null;

        if (is_array($existing)) {
            $existingId = (int) $existing['id'];
            $backfill = [];

            $subId = $this->nullableIntProperty($subscription, 'id');
            if (empty($existing['fluentcart_subscription_id']) && $subId !== null) {
                $backfill['fluentcart_subscription_id'] = $subId;
            }

            $subUuid = $this->nullableString($this->property($subscription, 'uuid'));
            if (empty($existing['native_subscription_uuid']) && $subUuid !== null) {
                $backfill['native_subscription_uuid'] = $subUuid;
            }

            $subStatus = $this->nullableString($this->property($subscription, 'status'));
            if (empty($existing['native_subscription_status']) && $subStatus !== null) {
                $backfill['native_subscription_status'] = $subStatus;
            }

            $txId = $this->nullableIntProperty($transaction, 'id');
            if (empty($existing['deposit_transaction_id']) && $txId !== null) {
                $backfill['deposit_transaction_id'] = $txId;
            }

            if ($backfill !== []) {
                $this->schedules->update($existingId, $backfill);
            }

            $this->orderMeta->writeDeposit($order, $snapshot, $existingId);
            $this->orderMeta->writeSubscription($subscription, $existingId);

            return;
        }

        $payload = $this->creator->create($this->paidDepositOrder($order, $transaction, $subscription), $snapshot)->toArray();
        $scheduleId = $this->schedules->insert($payload);

        $this->schedules->update($scheduleId, [
            'status' => (string) $payload['status'],
            'fluentcart_subscription_id' => $payload['fluentcart_subscription_id'] ?? null,
            'native_subscription_uuid' => $payload['native_subscription_uuid'] ?? null,
            'native_subscription_status' => $payload['native_subscription_status'] ?? null,
            'deposit_transaction_id' => $payload['deposit_transaction_id'] ?? null,
        ]);

        $schedule = $this->schedules->find($scheduleId) ?? $payload + ['id' => $scheduleId];
        $this->orderMeta->writeDeposit($order, $snapshot, $scheduleId);
        $this->orderMeta->writeSubscription($subscription, $scheduleId);
        $schedule = $this->precreateBalanceOrderIfNeeded($schedule);
        $this->jobScheduler->scheduleFor($schedule);
        $this->eventRepository()->record($scheduleId, 'deposit_paid', 'Deposit payment confirmed and schedule activated.', [
            'order_id' => $orderId,
            'status' => (string) ($schedule['status'] ?? $payload['status']),
        ]);
        $this->activityLogger->logOrder(
            $order,
            __('Payment plan schedule created', Constants::TEXT_DOMAIN),
            sprintf(
                /* translators: %d: payment plan schedule ID. */
                __('Deposit paid and payment plan schedule #%d created.', Constants::TEXT_DOMAIN),
                $scheduleId,
            ),
            'info',
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleSubscriptionActivated(array $data): void
    {
        $order = $data['order'] ?? null;
        $subscription = $data['subscription'] ?? null;

        if (! is_object($order) || ! is_object($subscription)) {
            return;
        }

        $initial = $this->schedules->findByDepositOrderId($this->intProperty($order, 'id'));
        if (! is_array($initial)) {
            return;
        }

        $scheduleId = (int) $initial['id'];

        $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $order, $subscription): void {
                $schedule = $this->schedules->find($scheduleId);
                if (! is_array($schedule)) {
                    return;
                }

                $currentStatus = ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''));
                if (in_array($currentStatus, [ScheduleStatus::Paid, ScheduleStatus::Canceled, ScheduleStatus::Expired], true)) {
                    return;
                }

                $collectionMethod = strtolower(trim((string) ($this->property($subscription, 'collection_method') ?? '')));
                if ($collectionMethod === 'manual' && (string) ($schedule['collection_mode'] ?? '') !== 'require_auto') {
                    $this->schedules->update($scheduleId, [
                        'collection_engine' => 'native_payment_link',
                        'status' => ScheduleStatus::ManualRequired->value,
                        'fluentcart_subscription_id' => $this->nullableIntProperty($subscription, 'id'),
                        'native_subscription_uuid' => $this->nullableString($this->property($subscription, 'uuid')),
                        'native_subscription_status' => $this->nullableString($this->property($subscription, 'status')),
                    ]);
                    $this->orderMeta->writeSubscription($subscription, $scheduleId);
                    $updatedSchedule = $this->schedules->find($scheduleId) ?? array_replace($schedule, [
                        'collection_engine' => 'native_payment_link',
                        'status' => ScheduleStatus::ManualRequired->value,
                    ]);
                    $this->precreateBalanceOrderIfNeeded($updatedSchedule);
                    $this->eventRepository()->record(
                        $scheduleId,
                        'native_subscription_manual_fallback',
                        'Gateway activated the subscription without automatic renewal credentials; switched schedule to manual balance payment link.',
                        [],
                        'warning',
                    );
                    $this->activityLogger->logOrder(
                        $order,
                        __('Payment plan switched to manual balance link', Constants::TEXT_DOMAIN),
                        __('Gateway activated the subscription without automatic renewal credentials.', Constants::TEXT_DOMAIN),
                        'warning',
                    );
                    $this->activityLogger->logSubscription(
                        $subscription,
                        __('Payment plan switched to manual balance link', Constants::TEXT_DOMAIN),
                        __('Automatic renewal credentials unavailable; manual balance link enabled.', Constants::TEXT_DOMAIN),
                        'warning',
                    );

                    return;
                }

                $this->schedules->update($scheduleId, [
                    'status' => ScheduleStatus::AutoScheduled->value,
                    'fluentcart_subscription_id' => $this->nullableIntProperty($subscription, 'id'),
                    'native_subscription_uuid' => $this->nullableString($this->property($subscription, 'uuid')),
                    'native_subscription_status' => $this->nullableString($this->property($subscription, 'status')),
                ]);
                $this->orderMeta->writeSubscription($subscription, $scheduleId);
                $this->eventRepository()->record($scheduleId, 'native_subscription_linked', 'Native FluentCart subscription linked to schedule.');
                $this->activityLogger->logSubscription(
                    $subscription,
                    __('Linked to payment plan schedule', Constants::TEXT_DOMAIN),
                    sprintf(
                        /* translators: %d: payment plan schedule ID. */
                        __('Subscription linked to payment plan schedule #%d for automatic balance collection.', Constants::TEXT_DOMAIN),
                        $scheduleId,
                    ),
                    'info',
                );
            },
            static function (): void {
            },
            $this->clock->now(),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleDepositCanceled(array $data): void
    {
        $this->cancelSchedule($data['order'] ?? null, 'deposit_order_canceled', 'Deposit order canceled before balance completion.');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleDepositRefunded(array $data): void
    {
        $this->cancelSchedule($data['order'] ?? null, 'deposit_order_refunded', 'Deposit order fully refunded before balance completion.');
    }

    /**
     * Cancel an unpaid schedule when a partial refund on the deposit order refunds
     * at least the deposit amount (for example, refunding the full deposit while
     * retaining a non-refundable upfront fee).
     *
     * @param array<string, mixed> $data
     */
    public function handleDepositPartiallyRefunded(array $data): void
    {
        $order = $data['order'] ?? null;
        if (! is_object($order) || $this->orderMeta->role($order) !== PaymentPlanOrderRole::Deposit) {
            return;
        }

        $scheduleId = $this->orderMeta->scheduleId($order);
        $schedule = $scheduleId > 0 ? $this->schedules->find($scheduleId) : null;
        if (! is_array($schedule)) {
            return;
        }

        $depositAmount = (int) ($schedule['deposit_amount'] ?? 0);
        if ($depositAmount <= 0) {
            return;
        }

        $refundedAmount = max(
            $this->intProperty($order, 'total_refund'),
            is_numeric($data['refunded_amount'] ?? null) ? (int) $data['refunded_amount'] : 0,
        );

        if ($refundedAmount < $depositAmount) {
            return;
        }

        $this->cancelSchedule(
            $order,
            'deposit_order_partially_refunded',
            'Deposit order partially refunded at or above the deposit amount before balance completion.',
        );
    }

    private function cancelSchedule(mixed $order, string $eventType, string $message): void
    {
        if (! is_object($order) || $this->orderMeta->role($order) !== PaymentPlanOrderRole::Deposit) {
            return;
        }

        $scheduleId = $this->orderMeta->scheduleId($order);
        if ($scheduleId <= 0) {
            return;
        }

        $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $order, $eventType, $message): void {
                $schedule = $this->schedules->find($scheduleId);
                if (! is_array($schedule)) {
                    return;
                }

                $current = ScheduleStatus::fromSlug((string) $schedule['status']) ?? ScheduleStatus::Pending;
                $next = $this->statePolicy->statusAfterPreBalanceCancel($current);
                if ($next === $current) {
                    return;
                }

                $cancelOutcome = $this->cancelLinkedSubscription($schedule, $eventType);
                if ($cancelOutcome === LinkedSubscriptionCanceler::FAILED) {
                    $this->schedules->update($scheduleId, [
                        'status' => ScheduleStatus::Failed->value,
                        'next_retry_at_gmt' => null,
                    ]);
                    $this->jobScheduler->unscheduleFor($schedule);
                    $this->eventRepository()->record(
                        $scheduleId,
                        'subscription_cancel_failed',
                        'Deposit order was canceled/refunded, but canceling the linked gateway subscription failed. Manual operator intervention is required.',
                        [
                            'trigger' => $eventType,
                            'previous_status' => $current->value,
                            'fluentcart_subscription_id' => (int) ($schedule['fluentcart_subscription_id'] ?? 0),
                        ],
                        'error',
                    );
                    $this->activityLogger->logOrder(
                        $order,
                        __('Payment plan subscription cancel failed', Constants::TEXT_DOMAIN),
                        __(
                            'Deposit was canceled/refunded, but the linked gateway subscription could not be canceled automatically. Cancel it at the gateway.',
                            Constants::TEXT_DOMAIN,
                        ),
                        'warning',
                    );
                    $this->activityLogger->logSubscription(
                        (int) ($schedule['fluentcart_subscription_id'] ?? 0),
                        __('Payment plan subscription cancel failed', Constants::TEXT_DOMAIN),
                        __('Remote cancellation failed after deposit cancellation/refund. Manual intervention required.', Constants::TEXT_DOMAIN),
                        'warning',
                    );

                    return;
                }

                $subscriptionCanceled = $cancelOutcome === LinkedSubscriptionCanceler::CANCELED;
                $update = [
                    'status' => $next->value,
                    'canceled_at_gmt' => $this->nowGmt(),
                    'next_retry_at_gmt' => null,
                ];
                if ($subscriptionCanceled) {
                    $update['native_subscription_status'] = 'canceled';
                }

                $this->schedules->update($scheduleId, $update);
                $this->jobScheduler->unscheduleFor($schedule);

                $balanceCleanup = $this->balanceCompletion()->cancelUnpaidBalanceOrder($schedule, $eventType);
                $this->eventRepository()->record($scheduleId, $eventType, $message, [
                    'previous_status' => $current->value,
                    'subscription_canceled' => $subscriptionCanceled,
                    'subscription_cancel_outcome' => $cancelOutcome,
                ]);
                $this->activityLogger->logOrder(
                    $order,
                    __('Payment plan schedule canceled', Constants::TEXT_DOMAIN),
                    $message,
                    'warning',
                );
                if ($subscriptionCanceled) {
                    $this->activityLogger->logSubscription(
                        (int) ($schedule['fluentcart_subscription_id'] ?? 0),
                        __('Payment plan schedule canceled', Constants::TEXT_DOMAIN),
                        $message,
                        'warning',
                    );
                }

                if ($balanceCleanup === 'canceled') {
                    $this->eventRepository()->record(
                        $scheduleId,
                        'balance_order_canceled_after_deposit_cancel',
                        'Remaining-balance order canceled together with the deposit schedule.',
                        ['balance_order_id' => (int) ($schedule['balance_order_id'] ?? 0)],
                    );
                } elseif ($balanceCleanup === 'partial_paid') {
                    $this->eventRepository()->record(
                        $scheduleId,
                        'balance_order_cleanup_blocked_partial_payment',
                        'Remaining-balance cleanup stopped because that order already has a partial payment.',
                        ['balance_order_id' => (int) ($schedule['balance_order_id'] ?? 0)],
                        'warning',
                    );
                }

                if ($next === ScheduleStatus::Canceled) {
                    $updatedSchedule = $this->schedules->find($scheduleId) ?? array_replace($schedule, [
                        'status' => $next->value,
                    ]);
                    try {
                        $this->emails()->sendScheduleCanceled($updatedSchedule, $message);
                    } catch (\Throwable) {
                        // Never allow email delivery errors to fail schedule cancellation hooks.
                    }
                }
            },
            static function (): void {
            },
            $this->clock->now(),
        );
    }

    private function locks(): ScheduleLockManager
    {
        return $this->locks ?? new ScheduleLockManager($this->schedules);
    }

    private function paidDepositOrder(mixed $order, mixed $transaction, mixed $subscription): PaidDepositOrder
    {
        return PaidDepositOrder::fromArray([
            'order_id' => $this->intProperty($order, 'id'),
            'customer_id' => $this->intProperty($order, 'customer_id'),
            'user_id' => $this->customerUserId($order),
            'transaction_id' => $this->nullableIntProperty($transaction, 'id'),
            'fluentcart_subscription_id' => $this->nullableIntProperty($subscription, 'id'),
            'native_subscription_uuid' => $this->nullableString($this->property($subscription, 'uuid')),
            'native_subscription_status' => $this->nullableString($this->property($subscription, 'status')),
            'paid_at_gmt' => $this->nowGmt(),
        ]);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function canCreateSchedule(array $snapshot): bool
    {
        return $snapshot !== []
            && (int) ($snapshot['balance_amount'] ?? 0) > 0
            && ($snapshot['projection_mode'] ?? '') !== 'full_payment';
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private function precreateBalanceOrderIfNeeded(array $schedule): array
    {
        if (! $this->shouldPrecreateBalanceOrder($schedule)) {
            return $schedule;
        }

        $resolved = $this->balancePolicy->resolveForSchedule($schedule);
        $alreadyPrecreated = (int) ($schedule['balance_order_id'] ?? 0) > 0
            && $this->stringValue($resolved['balance_order']['precreated_at_gmt'] ?? '') !== '';

        if ($alreadyPrecreated) {
            return $schedule;
        }

        try {
            $result = $this->balanceOrders()->createOrReuseForSchedule($schedule, false);
        } catch (\Throwable $throwable) {
            $this->eventRepository()->record(
                (int) $schedule['id'],
                'balance_order_precreate_failed_after_deposit',
                'Deposit was paid, but the remaining-balance order could not be created yet.',
                ['error' => $throwable->getMessage()],
                'error',
            );

            return $schedule;
        }

        $updated = $this->schedules->find((int) $schedule['id']) ?? $schedule;
        $resolved = $this->balancePolicy->resolveForSchedule($updated);

        $this->eventRepository()->record(
            (int) $schedule['id'],
            'balance_order_precreated_after_deposit',
            'Remaining-balance order created right after the deposit was paid.',
            [
                'balance_order_id' => $result->orderId(),
                'payable_from_gmt' => $resolved['payable_from_gmt'],
                'expires_at_gmt' => $resolved['expires_at_gmt'],
            ],
        );

        if ($this->balancePolicy->isPayable($updated, $this->nowGmt())) {
            $this->eventRepository()->record(
                (int) $schedule['id'],
                'balance_payment_available',
                'Balance payment became actionable immediately after the deposit.',
                [
                    'balance_order_id' => $result->orderId(),
                    'payable_from_gmt' => $resolved['payable_from_gmt'],
                ],
            );
        }

        $dueAtGmt = $this->stringValue($updated['due_at_gmt'] ?? '');
        $isImmediateDue = $resolved['late_purchase_immediate']
            || ($dueAtGmt !== '' && $dueAtGmt <= $this->nowGmt());
        $sendLinkImmediately = $resolved['send_balance_link_immediately'];

        if ($isImmediateDue || $sendLinkImmediately) {
            $sent = $this->emails()->sendPaymentLink($updated, $result->url());
            $this->eventRepository()->record(
                (int) $schedule['id'],
                $sent ? 'balance_payment_link_sent' : 'balance_payment_link_delivery_skipped',
                $sent
                    ? 'Immediate remaining-balance payment link sent to the customer.'
                    : 'Immediate remaining-balance payment link is ready, but no customer email address was available.',
                [
                    'balance_order_id' => $result->orderId(),
                    'sent' => $sent,
                ],
                $sent ? 'info' : 'warning',
            );
        }

        return $updated;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function hasPaymentPlanSnapshot(array $snapshot): bool
    {
        return $snapshot !== []
            && (
                array_key_exists('balance_amount', $snapshot)
                || array_key_exists('deposit_amount', $snapshot)
                || array_key_exists('projection_mode', $snapshot)
            );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function shouldPrecreateBalanceOrder(array $schedule): bool
    {
        return (string) ($schedule['collection_engine'] ?? '') === 'native_payment_link'
            && ! in_array(
                ScheduleStatus::fromSlug((string) ($schedule['status'] ?? '')),
                [ScheduleStatus::Paid, ScheduleStatus::Canceled, ScheduleStatus::Expired],
                true,
            );
    }

    private function eventRepository(): EventRepository
    {
        if ($this->events instanceof EventRepository) {
            return $this->events;
        }

        global $wpdb;

        if (! $wpdb instanceof \wpdb) {
            throw new \RuntimeException('WordPress database connection is not available.');
        }

        return new EventRepository($wpdb);
    }

    private function property(mixed $object, string $property): mixed
    {
        if (is_object($object) && isset($object->{$property})) {
            return $object->{$property};
        }

        if (is_array($object) && array_key_exists($property, $object)) {
            return $object[$property];
        }

        return null;
    }

    private function intProperty(mixed $object, string $property): int
    {
        $value = $this->property($object, $property);

        return is_numeric($value) ? (int) $value : 0;
    }

    private function nullableIntProperty(mixed $object, string $property): ?int
    {
        $value = $this->property($object, $property);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private function customerUserId(mixed $order): ?int
    {
        $customer = $this->property($order, 'customer');
        $userId = $this->property($customer, 'user_id') ?? $this->property($order, 'user_id');

        return is_numeric($userId) && (int) $userId > 0 ? (int) $userId : null;
    }

    private function balanceOrders(): NativeBalanceOrderFactory
    {
        return $this->balanceOrders ?? new NativeBalanceOrderFactory($this->schedules);
    }

    private function balanceCompletion(): BalanceCompletionService
    {
        return $this->balanceCompletion ?? new BalanceCompletionService($this->schedules, $this->events);
    }

    private function emails(): ScheduleEmailService
    {
        return $this->emails ?? new ScheduleEmailService(
            new BalanceOrderLinkService($this->schedules, $this->balancePolicy),
            $this->balancePolicy,
            $this->clock,
        );
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * FluentCart's CheckoutProcessor adds shipping_charge (+ shipping_tax) to a physical
     * subscription's recurring_total assuming every renewal ships again. For payment plans
     * shipping is charged once with the deposit, so shift it off the balance renewal.
     *
     * @param array<string, mixed> $snapshot
     */
    private function preventPhysicalSubscriptionShippingDoubleCharge(object $order, array $snapshot): void
    {
        if (($snapshot['projection_mode'] ?? '') !== 'native_subscription') {
            return;
        }

        $shippingCharge = $this->intProperty($order, 'shipping_total');
        $orderId = $this->intProperty($order, 'id');
        if ($shippingCharge <= 0 || $orderId <= 0 || ! class_exists(\FluentCart\App\Models\Subscription::class)) {
            return;
        }

        try {
            $query = \FluentCart\App\Models\Subscription::query();
            if (! method_exists($query, 'where')) {
                return;
            }

            $filtered = $query->where('parent_order_id', $orderId);
            $subscription = is_object($filtered) && method_exists($filtered, 'first') ? $filtered->first() : null;
            if (! $subscription instanceof \FluentCart\App\Models\Subscription) {
                return;
            }

            if ($subscription->getMeta('fchub_payment_plan_shipping_adjusted', '') === 'yes') {
                return;
            }

            $balanceAmount = (int) ($snapshot['balance_amount'] ?? 0);
            $shippingTax = $this->intProperty($order, 'shipping_tax');
            $taxBehavior = $this->intProperty($order, 'tax_behavior');
            $storeTaxBehavior = method_exists($order, 'getMeta')
                ? (int) $order->getMeta('store_tax_behavior', $taxBehavior === 2 ? 2 : 1)
                : ($taxBehavior === 2 ? 2 : 1);
            $shippingTaxAdded = $shippingTax > 0 && $taxBehavior !== 0 && $storeTaxBehavior === 1;
            $shippingWithTax = $shippingCharge + ($shippingTaxAdded ? $shippingTax : 0);

            $recurringTotal = $this->intProperty($subscription, 'recurring_total');
            $recurringAmount = $this->intProperty($subscription, 'recurring_amount');
            $signupFee = $this->intProperty($subscription, 'signup_fee');

            if ($recurringTotal < $balanceAmount + $shippingWithTax) {
                return;
            }

            $newRecurringTotal = max($balanceAmount, $recurringTotal - $shippingWithTax);
            $newRecurringAmount = $recurringAmount > 0 ? max($balanceAmount, $recurringAmount - $shippingCharge) : $newRecurringTotal;
            $newSignupFee = $signupFee + $shippingWithTax;

            $subscription->fill([
                'recurring_total' => $newRecurringTotal,
                'recurring_amount' => $newRecurringAmount,
                'signup_fee' => $newSignupFee,
            ]);
            $subscription->save();
            $subscription->updateMeta('fchub_payment_plan_shipping_adjusted', 'yes');
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * @param array<string, mixed> $schedule
     * @return LinkedSubscriptionCanceler::ALREADY_INACTIVE|LinkedSubscriptionCanceler::CANCELED|LinkedSubscriptionCanceler::FAILED
     */
    private function cancelLinkedSubscription(array $schedule, string $reason): string
    {
        return $this->subscriptionCanceler->cancel($schedule, $reason);
    }

    private function nowGmt(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
