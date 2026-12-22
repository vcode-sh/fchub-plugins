<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\Payments\PaymentHelper;

/**
 * Resolves schedule-backed order details, view states, source product titles,
 * and balance payment links shared by admin widgets and the customer portal.
 */
final class SchedulePresentationResolver
{
    /** @var array<int, Order|null> */
    private array $orderCache = [];

    private readonly OrderSnapshotRecovery $snapshotRecovery;

    public function __construct(
        private readonly ?ScheduleRepository $scheduleRepository = null,
        PaymentPlanSnapshotExtractor $snapshotExtractor = new PaymentPlanSnapshotExtractor(),
        private readonly PaymentPlanDisplay $display = new PaymentPlanDisplay(),
        ProductPlanConfigRepository $productPlans = new ProductPlanConfigRepository(),
        DueDateResolver $dueDateResolver = new DueDateResolver(),
        private readonly Clock $clock = new Clock(),
        private readonly BalanceOrderSchedulePolicy $balancePolicy = new BalanceOrderSchedulePolicy(),
        ?OrderSnapshotRecovery $snapshotRecovery = null,
    ) {
        $this->snapshotRecovery = $snapshotRecovery ?? new OrderSnapshotRecovery(
            $snapshotExtractor,
            $display,
            $productPlans,
            $dueDateResolver,
            $clock,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveOrderDetails(mixed $order): array
    {
        $schedule = $this->scheduleForOrder($order);
        $role = $this->roleForOrder($order, $schedule);
        $base = [
            'is_payment_plan' => true,
            'current_order_id' => $this->intProperty($order, 'id'),
            'schedule_id' => $this->orderMeta($order, Constants::ORDER_META_SCHEDULE_ID),
            'schedule_uuid' => '',
            'deposit_order_id' => 0,
            'balance_order_id' => 0,
            'native_renewal_order_id' => 0,
            'source_product_title' => '',
            'source_order_reference' => '',
            'role' => $role,
            'status' => 'paid',
            'balance_amount' => 0,
            'currency' => $this->property($order, 'currency'),
            'due_at_local' => '',
            'due_timezone' => '',
            'collection_mode' => '',
            'collection_engine' => '',
        ];

        if (is_array($schedule)) {
            $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
            $depositOrder = $depositOrderId > 0 ? $this->findOrder($depositOrderId) : null;

            return $this->enrichOrderDetails(array_replace($base, [
                'source' => 'schedule',
                'schedule' => $schedule,
                'schedule_id' => $schedule['id'] ?? null,
                'schedule_uuid' => $schedule['uuid'] ?? '',
                'deposit_order_id' => $depositOrderId,
                'balance_order_id' => (int) ($schedule['balance_order_id'] ?? 0),
                'native_renewal_order_id' => (int) ($schedule['native_renewal_order_id'] ?? 0),
                'source_product_title' => $this->sourceProductTitle($depositOrder),
                'source_order_reference' => $depositOrderId > 0 ? $this->orderReference($depositOrder, $depositOrderId, false) : '',
                'status' => $schedule['status'] ?? 'pending',
                'balance_amount' => $schedule['balance_amount'] ?? 0,
                'currency' => $schedule['currency'] ?? $base['currency'],
                'due_at_local' => $schedule['due_at_local'] ?? '',
                'due_timezone' => $schedule['due_timezone'] ?? '',
                'collection_mode' => $schedule['collection_mode'] ?? '',
                'collection_engine' => $schedule['collection_engine'] ?? '',
            ]));
        }

        $resolved = $this->snapshotRecovery->resolveForOrder($order);
        $snapshot = $resolved['snapshot'];
        if ($this->display->isPaymentPlanSnapshot($snapshot)) {
            $balanceAmount = $this->display->amountMinor($snapshot['balance_amount'] ?? 0);
            $projectionMode = $this->stringValue($snapshot['projection_mode'] ?? '');

            return $this->enrichOrderDetails(array_replace($base, [
                'source' => 'snapshot',
                'status' => $balanceAmount > 0 && $projectionMode !== 'full_payment' ? 'pending' : 'paid',
                'balance_amount' => $balanceAmount,
                'currency' => $snapshot['currency'] ?? $base['currency'],
                'due_at_local' => $snapshot['due_at_local'] ?? '',
                'due_timezone' => $snapshot['due_timezone'] ?? '',
                'collection_mode' => $snapshot['collection_mode'] ?? '',
                'collection_engine' => $snapshot['projection_mode'] ?? '',
            ]));
        }

        return $resolved['projected_item'] !== null
            ? $this->enrichOrderDetails($base + ['source' => 'projected_marker'])
            : ['is_payment_plan' => false];
    }

    /**
     * @return array{
     *     schedules: list<array<string, mixed>>,
     *     orders_by_id: array<int, Order>,
     *     plan_orders: list<array{order: object, snapshot: array<string, mixed>, recovered: bool}>
     * }
     */
    public function resolvePortalSources(int $customerId, int $userId): array
    {
        $raw = $this->scheduleRepository !== null
            ? $this->scheduleRepository->findForCustomerOrUser($customerId, $userId)
            : [];

        $schedules = [];
        $scheduledOrderIds = [];
        foreach ($raw as $schedule) {
            $id = (int) ($schedule['id'] ?? 0);
            if ($id <= 0 || isset($schedules[$id])) {
                continue;
            }

            $schedules[$id] = $schedule;
            foreach (['deposit_order_id', 'balance_order_id', 'native_renewal_order_id'] as $key) {
                $orderId = (int) ($schedule[$key] ?? 0);
                if ($orderId > 0) {
                    $scheduledOrderIds[$orderId] = true;
                }
            }
        }

        $ordersById = $this->snapshotRecovery->preloadOrders(array_keys($scheduledOrderIds));
        foreach ($ordersById as $orderId => $order) {
            $this->orderCache[$orderId] = $order;
        }

        return [
            'schedules' => array_values($schedules),
            'orders_by_id' => $ordersById,
            'plan_orders' => $this->snapshotRecovery->orphanPlanOrdersForCustomer($customerId, $scheduledOrderIds),
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array{status: string, tone: string, due_text: string, actionable: bool}
     */
    public function resolveScheduleViewState(
        array $schedule,
        ?string $fallbackDueText = null,
        bool $requireBalanceOrder = false,
    ): array {
        $status = $this->stringValue($schedule['status'] ?? '');
        $dueText = $fallbackDueText ?? $this->dueDateText(
            $this->display->amountMinor($schedule['balance_amount'] ?? 0),
            $this->stringValue($schedule['due_at_local'] ?? ''),
            $this->stringValue($schedule['due_timezone'] ?? ''),
        );
        $balanceOrderId = (int) ($schedule['balance_order_id'] ?? 0);
        $isManual = $this->stringValue($schedule['collection_engine'] ?? '') === 'native_payment_link';
        $default = ['status' => $this->display->statusLabel($status), 'tone' => $this->statusTone($status), 'due_text' => $dueText, 'actionable' => false];

        if (! $isManual || ($requireBalanceOrder && $balanceOrderId <= 0)) {
            return $default;
        }

        if ($status === 'paid') {
            return ['status' => $this->display->balancePaidLabel(), 'tone' => 'success', 'due_text' => $dueText, 'actionable' => false];
        }

        if (in_array($status, ['canceled', 'expired', 'failed'], true)) {
            return ['status' => $this->display->statusLabel($status), 'tone' => 'danger', 'due_text' => $dueText, 'actionable' => false];
        }

        if ($balanceOrderId <= 0) {
            return $default;
        }

        return $this->balancePolicy->isPayable($schedule, $this->nowGmt())
            ? ['status' => $this->display->balanceReadyLabel(), 'tone' => $status === 'overdue' ? 'danger' : 'warning', 'due_text' => $dueText, 'actionable' => true]
            : ['status' => $this->display->balanceScheduledLabel(), 'tone' => 'info', 'due_text' => $this->availableOnLabel($schedule), 'actionable' => false];
    }

    /**
     * Batch-loads FluentCart orders into the per-request cache so list widgets avoid N+1 queries.
     *
     * @param list<int> $orderIds
     */
    public function preloadOrders(array $orderIds): void
    {
        $missing = array_values(array_unique(array_filter(
            $orderIds,
            fn (int $id): bool => $id > 0 && ! array_key_exists($id, $this->orderCache),
        )));

        if ($missing === []) {
            return;
        }

        $loaded = $this->snapshotRecovery->preloadOrders($missing);
        foreach ($missing as $orderId) {
            $this->orderCache[$orderId] = $loaded[$orderId] ?? null;
        }
    }

    public function findOrder(int $orderId): ?Order
    {
        if ($orderId <= 0 || ! class_exists(Order::class)) {
            return null;
        }

        if (array_key_exists($orderId, $this->orderCache)) {
            return $this->orderCache[$orderId];
        }

        $order = Order::find($orderId);

        return $this->orderCache[$orderId] = $order instanceof Order ? $order : null;
    }

    /**
     * Resolves a human-facing source product title from an order's line items
     * or falls back to a WordPress product post title.
     */
    public function sourceProductTitle(?object $order, int $fallbackProductId = 0): string
    {
        $items = $order instanceof Order ? $this->property($order, 'order_items') : null;
        if (is_iterable($items)) {
            foreach ($items as $item) {
                $itemObject = is_object($item) ? $item : (object) $item;
                if (in_array($this->stringValue($this->property($itemObject, 'payment_type')), ['fee', 'signup_fee'], true)) {
                    continue;
                }

                $otherInfo = $this->property($itemObject, 'other_info');
                $fromBalance = is_array($otherInfo) && is_array($otherInfo['fchub_payment_plan_balance'] ?? null)
                    ? $this->stringValue($otherInfo['fchub_payment_plan_balance']['source_product_title'] ?? '')
                    : '';
                if ($fromBalance !== '') {
                    return $fromBalance;
                }

                $postTitle = $this->stringValue($this->property($itemObject, 'post_title'));
                if ($postTitle !== '' && ! in_array($postTitle, ['Payment plan balance', 'Remaining balance payment'], true)) {
                    return $postTitle;
                }
            }
        }

        if ($fallbackProductId > 0 && function_exists('get_the_title')) {
            $postTitle = get_the_title($fallbackProductId);
            if (is_string($postTitle) && trim($postTitle) !== '') {
                return trim($postTitle);
            }
        }

        return '';
    }

    public function orderReference(?object $order, int $fallbackOrderId = 0, bool $fallbackToId = true): string
    {
        if ($order instanceof Order) {
            $invoice = $this->stringValue($this->property($order, 'invoice_no'));
            if ($invoice !== '') {
                return '#' . $invoice;
            }

            $resolvedId = $this->intProperty($order, 'id') ?: $fallbackOrderId;
        } else {
            $resolvedId = $fallbackToId ? $fallbackOrderId : 0;
        }

        if ($resolvedId <= 0) {
            return '';
        }

        return sprintf(
            /* translators: %d: order ID. */
            __('Order #%d', Constants::TEXT_DOMAIN),
            $resolvedId,
        );
    }

    /**
     * Resolves a custom balance payment link when the schedule is within its payable
     * window and the balance order has not yet been paid.
     *
     * @param array<string, mixed> $schedule
     */
    public function paymentLink(array $schedule, ?Order $balanceOrder = null): string
    {
        if (! $this->balancePolicy->isPayable($schedule, $this->nowGmt())) {
            return '';
        }

        $order = $balanceOrder ?? $this->findOrder((int) ($schedule['balance_order_id'] ?? 0));
        if (! $order instanceof Order || (string) $order->payment_status === 'paid') {
            return '';
        }

        return PaymentHelper::getCustomPaymentLink((string) $order->uuid);
    }

    public function statusTone(string $status): string
    {
        return match ($status) {
            'paid' => 'success',
            'overdue', 'failed', 'canceled', 'expired' => 'danger',
            'manual_required', 'due', 'retry_scheduled' => 'warning',
            default => 'info',
        };
    }

    public function projectedPlanItem(mixed $order): ?object
    {
        return $this->snapshotRecovery->projectedPlanItem($order);
    }

    /**
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function enrichOrderDetails(array $details): array
    {
        $schedule = is_array($details['schedule'] ?? null) ? $details['schedule'] : null;
        $status = $this->stringValue($details['status'] ?? '');
        $balanceAmount = $this->display->amountMinor($details['balance_amount'] ?? 0);
        $dueText = $this->dueDateText(
            $balanceAmount,
            $this->stringValue($details['due_at_local'] ?? ''),
            $this->stringValue($details['due_timezone'] ?? ''),
        );

        $viewState = is_array($schedule)
            ? $this->resolveScheduleViewState($schedule, $dueText)
            : [
                'status' => $this->display->statusLabel($status),
                'tone' => $this->statusTone($status),
                'due_text' => $dueText,
                'actionable' => false,
            ];

        $currentOrderId = (int) ($details['current_order_id'] ?? 0);
        $depositOrderId = (int) ($details['deposit_order_id'] ?? 0);
        $isDepositOrder = ($currentOrderId > 0 && $depositOrderId > 0)
            ? $currentOrderId === $depositOrderId
            : $this->stringValue($details['role'] ?? '') === PaymentPlanOrderRole::Deposit->value;

        $relatedBalanceOrderId = (int) ($details['balance_order_id'] ?? 0) ?: (int) ($details['native_renewal_order_id'] ?? 0);
        $sourceReference = $this->stringValue($details['source_order_reference'] ?? '');
        $roleLabel = $this->display->roleLabel($this->stringValue($details['role'] ?? ''));

        $details['is_deposit_order'] = $isDepositOrder;
        $details['view_state'] = $viewState;
        $details['payment_link'] = $viewState['actionable'] && is_array($schedule) ? $this->paymentLink($schedule) : '';
        $details['upcoming_payment_text'] = $balanceAmount > 0 && ! in_array($status, ['paid', 'canceled', 'expired'], true)
            ? $this->display->formatAmount($balanceAmount, $this->stringValue($details['currency'] ?? ''))
            : __('No upcoming payment', Constants::TEXT_DOMAIN);
        $details['collection_label'] = $this->display->collectionLabel(
            $this->stringValue($details['collection_mode'] ?? ''),
            $this->stringValue($details['collection_engine'] ?? ''),
        );
        $details['role_label'] = $roleLabel;
        $details['header_note'] = (! $isDepositOrder && $sourceReference !== '')
            ? $this->display->fromOrderLabel($sourceReference)
            : $roleLabel;
        $details['related_balance_order_id'] = $relatedBalanceOrderId;
        $details['related_balance_order_reference'] = $relatedBalanceOrderId > 0
            ? $this->orderReference($this->findOrder($relatedBalanceOrderId), $relatedBalanceOrderId, true)
            : '';
        $details['deposit_order_reference'] = $depositOrderId > 0
            ? ($sourceReference !== '' ? $sourceReference : $this->orderReference($this->findOrder($depositOrderId), $depositOrderId, true))
            : $sourceReference;

        return $details;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scheduleForOrder(mixed $order): ?array
    {
        if ($this->scheduleRepository === null) {
            return null;
        }

        $scheduleId = $this->orderMeta($order, Constants::ORDER_META_SCHEDULE_ID);
        $orderId = $this->intProperty($order, 'id');

        try {
            if (is_numeric($scheduleId) && (int) $scheduleId > 0) {
                $schedule = $this->scheduleRepository->find((int) $scheduleId);
                if (is_array($schedule)) {
                    return $schedule;
                }
            }

            return $orderId > 0 ? $this->scheduleRepository->findByAnyOrderId($orderId) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $schedule
     */
    private function roleForOrder(mixed $order, ?array $schedule): string
    {
        $role = $this->stringValue($this->orderMeta($order, Constants::ORDER_META_ROLE));
        if ($role !== '') {
            return $role;
        }

        $orderId = $this->intProperty($order, 'id');
        if ($orderId <= 0 || ! is_array($schedule)) {
            return PaymentPlanOrderRole::Deposit->value;
        }

        return match ($orderId) {
            (int) ($schedule['balance_order_id'] ?? 0) => PaymentPlanOrderRole::Balance->value,
            (int) ($schedule['native_renewal_order_id'] ?? 0) => PaymentPlanOrderRole::RenewalBalance->value,
            default => PaymentPlanOrderRole::Deposit->value,
        };
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function availableOnLabel(array $schedule): string
    {
        $resolved = $this->balancePolicy->resolveForSchedule($schedule);
        $availableOn = $this->display->formatUtcDate(
            $this->stringValue($resolved['payable_from_gmt'] ?? ''),
            $this->stringValue($schedule['due_timezone'] ?? 'UTC'),
        );

        return $this->display->availableOnLabel($availableOn);
    }

    private function dueDateText(int $balanceAmount, string $dueAtLocal, string $dueTimezone): string
    {
        $due = $balanceAmount > 0 ? $this->display->formatDueDate($dueAtLocal, $dueTimezone) : '';

        return $due !== '' ? $due : __('Not scheduled', Constants::TEXT_DOMAIN);
    }

    private function orderMeta(mixed $order, string $key): mixed
    {
        if (is_object($order) && method_exists($order, 'getMeta')) {
            return $order->getMeta($key, '');
        }

        $source = is_array($order) ? $order : (is_object($order) ? get_object_vars($order) : []);
        if (array_key_exists($key, $source)) {
            return $source[$key];
        }

        foreach (['meta', 'order_meta', 'orderMeta'] as $nestedKey) {
            if (isset($source[$nestedKey]) && is_array($source[$nestedKey]) && array_key_exists($key, $source[$nestedKey])) {
                return $source[$nestedKey][$key];
            }
        }

        return '';
    }

    private function nowGmt(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function property(mixed $object, string $property): mixed
    {
        return is_object($object) && isset($object->{$property})
            ? $object->{$property}
            : (is_array($object) && array_key_exists($property, $object) ? $object[$property] : null);
    }

    private function intProperty(mixed $object, string $property): int
    {
        $value = $this->property($object, $property);

        return is_numeric($value) ? (int) $value : 0;
    }

    private function stringValue(mixed $value): string
    {
        if ($value === null || is_scalar($value)) {
            return trim((string) $value);
        }

        $encoded = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? trim($encoded) : '';
    }
}
