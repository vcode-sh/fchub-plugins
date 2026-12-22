<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Checkout\CartItemContext;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\Json;
use FluentCart\App\Models\Order;

/**
 * Extracts, batch-loads, and recovers payment-plan snapshots from FluentCart orders
 * and projected order line items when schedule rows are absent or incomplete.
 */
final readonly class OrderSnapshotRecovery
{
    public function __construct(
        private PaymentPlanSnapshotExtractor $snapshotExtractor = new PaymentPlanSnapshotExtractor(),
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
        private ProductPlanConfigRepository $productPlans = new ProductPlanConfigRepository(),
        private DueDateResolver $dueDateResolver = new DueDateResolver(),
        private Clock $clock = new Clock(),
    ) {
    }

    /**
     * Resolves an order's stored or recovered snapshot alongside any projected line item.
     *
     * @return array{snapshot: array<string, mixed>, projected_item: ?object}
     */
    public function resolveForOrder(mixed $order): array
    {
        if (! is_object($order)) {
            return ['snapshot' => [], 'projected_item' => null];
        }

        $snapshot = $this->snapshotExtractor->fromOrder($order);
        $projectedItem = $this->projectedPlanItem($order);
        $recovered = $projectedItem !== null ? $this->recoverSnapshot($order, $projectedItem, $snapshot) : null;

        return [
            'snapshot' => is_array($recovered) ? $recovered : $snapshot,
            'projected_item' => $projectedItem,
        ];
    }

    /**
     * Batch-loads FluentCart orders with their order_items relation.
     *
     * @param list<int> $orderIds
     * @return array<int, Order>
     */
    public function preloadOrders(array $orderIds): array
    {
        if ($orderIds === [] || ! class_exists(Order::class)) {
            return [];
        }

        $ordersById = [];
        $query = Order::query();

        if (method_exists($query, 'with') && method_exists($query, 'whereIn') && method_exists($query, 'get')) {
            $fetched = $query->with(['order_items'])->whereIn('id', $orderIds)->get();
            if (is_iterable($fetched)) {
                foreach ($fetched as $order) {
                    if ($order instanceof Order) {
                        $id = $this->intProperty($order, 'id');
                        if ($id > 0) {
                            $ordersById[$id] = $order;
                        }
                    }
                }
            }

            return $ordersById;
        }

        foreach ($orderIds as $orderId) {
            $order = Order::find($orderId);
            if ($order instanceof Order) {
                $ordersById[$orderId] = $order;
            }
        }

        return $ordersById;
    }

    /**
     * Finds recent customer orders with payment-plan snapshots or projected markers that
     * are not already represented by a schedule row.
     *
     * @param array<int, true> $excludedOrderIds
     * @return list<array{order: object, snapshot: array<string, mixed>, recovered: bool}>
     */
    public function orphanPlanOrdersForCustomer(int $customerId, array $excludedOrderIds): array
    {
        if ($customerId <= 0 || ! class_exists(Order::class)) {
            return [];
        }

        $query = Order::query();
        if (! method_exists($query, 'with') || ! method_exists($query, 'where') || ! method_exists($query, 'get')) {
            return [];
        }

        $query = $query->with(['order_items'])->where('customer_id', $customerId);
        if (is_object($query) && method_exists($query, 'orderBy')) {
            $query = $query->orderBy('created_at', 'DESC');
        }
        if (is_object($query) && method_exists($query, 'limit')) {
            $query = $query->limit(50);
        }
        if (! is_object($query) || ! method_exists($query, 'get')) {
            return [];
        }

        $candidates = [];
        foreach ($this->latestOrders($query->get(), 50) as $order) {
            $orderId = $this->intProperty($order, 'id');
            if ($orderId > 0 && ! isset($excludedOrderIds[$orderId])) {
                $candidates[$orderId] = $order;
            }
        }

        if ($candidates === []) {
            return [];
        }

        $batchedSnapshots = $this->batchLoadSnapshots(array_keys($candidates));
        $planOrders = [];
        foreach ($candidates as $orderId => $order) {
            $planOrder = $this->planOrderFromOrder($order, $batchedSnapshots[$orderId] ?? null);
            if ($planOrder !== null) {
                $planOrders[] = $planOrder;
            }
        }

        return $planOrders;
    }

    public function projectedPlanItem(mixed $order): ?object
    {
        $items = $this->property($order, 'order_items');
        if (! is_iterable($items)) {
            return null;
        }

        foreach ($items as $item) {
            $itemObject = is_object($item) ? $item : (object) $item;
            $otherInfo = $this->property($itemObject, 'other_info');
            if (is_array($otherInfo) && trim((string) ($otherInfo['fchub_payment_plan_projected'] ?? '')) === 'yes') {
                return $itemObject;
            }
        }

        return null;
    }

    /**
     * @param list<int> $orderIds
     * @return array<int, array<string, mixed>>
     */
    private function batchLoadSnapshots(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        global $wpdb;
        if (! $wpdb instanceof \wpdb) {
            return [];
        }

        $table = $wpdb->prefix . 'fct_order_meta';
        $placeholders = implode(', ', array_fill(0, count($orderIds), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT order_id, meta_value FROM {$table} WHERE order_id IN ({$placeholders}) AND meta_key = %s",
            ...array_merge($orderIds, [Constants::ORDER_META_SNAPSHOT]),
        ), ARRAY_A);

        $snapshots = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $orderId = isset($row['order_id']) && is_numeric($row['order_id']) ? (int) $row['order_id'] : 0;
            if ($orderId <= 0) {
                continue;
            }

            $decoded = Json::decodeArray($row['meta_value'] ?? '');
            if ($decoded !== []) {
                $snapshots[$orderId] = $decoded;
            }
        }

        return $snapshots;
    }

    /**
     * @return list<object>
     */
    private function latestOrders(mixed $orders, int $limit): array
    {
        if (! is_iterable($orders)) {
            return [];
        }

        $items = [];
        foreach ($orders as $order) {
            if (is_object($order)) {
                $items[] = $order;
            }
        }

        usort($items, fn (object $left, object $right): int => strcmp(
            $this->display->stringValue($this->property($right, 'created_at')),
            $this->display->stringValue($this->property($left, 'created_at')),
        ));

        return array_slice($items, 0, max(1, $limit));
    }

    /**
     * @param array<string, mixed>|null $preloadedSnapshot
     * @return array{order: object, snapshot: array<string, mixed>, recovered: bool}|null
     */
    private function planOrderFromOrder(object $order, ?array $preloadedSnapshot = null): ?array
    {
        $item = $this->projectedPlanItem($order);
        $snapshot = $preloadedSnapshot ?? [];

        if ($item === null && ! $this->display->isPaymentPlanSnapshot($snapshot)) {
            return null;
        }

        if ($snapshot === [] && $item !== null) {
            $snapshot = $this->snapshotExtractor->fromOrder($order);
        }

        $recovered = false;
        $recoveredSnapshot = $item !== null ? $this->recoverSnapshot($order, $item, $snapshot) : null;
        if ($recoveredSnapshot !== null) {
            $snapshot = $recoveredSnapshot;
            $recovered = true;
        }

        if (! $this->display->isPaymentPlanSnapshot($snapshot)) {
            $snapshot = [
                'version' => 1,
                'product_id' => is_object($item) ? $this->intProperty($item, 'post_id') : 0,
                'variation_id' => is_object($item) ? $this->intProperty($item, 'object_id') : 0,
                'currency' => $this->display->currency($this->property($order, 'currency')),
                'deposit_amount' => is_object($item) ? $this->depositAmountFromOrderItem($order, $item) : 0,
                'balance_amount' => 0,
                'projection_mode' => 'payment_plan_order',
            ];
        }

        return [
            'order' => $order,
            'snapshot' => $snapshot,
            'recovered' => $recovered,
        ];
    }

    /**
     * @param array<string, mixed> $storedSnapshot
     * @return array<string, mixed>|null
     */
    private function recoverSnapshot(object $order, object $item, array $storedSnapshot): ?array
    {
        $storedBalance = $this->display->amountMinor($storedSnapshot['balance_amount'] ?? 0);
        $storedProductTotal = $this->display->amountMinor($storedSnapshot['product_total'] ?? 0);
        $depositAmount = $this->depositAmountFromOrderItem($order, $item);

        if ($storedBalance > 0 && $storedProductTotal > $depositAmount) {
            return null;
        }

        $productId = $this->intProperty($item, 'post_id');
        $variationId = $this->intProperty($item, 'object_id');
        $unitPrice = $this->productPlans->variationPriceMinor($variationId)
            ?? $this->productPlans->productPriceMinor($productId)
            ?? 0;
        $quantity = max(1, $this->intProperty($item, 'quantity'));
        $productTotal = $unitPrice * $quantity;

        if ($productId <= 0 || $variationId <= 0 || $unitPrice <= 0 || $productTotal <= $depositAmount) {
            return null;
        }

        $cartItem = CartItemContext::fromArray([
            'post_id' => $productId,
            'object_id' => $variationId,
            'quantity' => $quantity,
            'payment_type' => 'onetime',
            'unit_price' => $unitPrice,
            'subtotal' => $productTotal,
            'line_total' => $productTotal,
        ]);
        $config = $cartItem instanceof CartItemContext
            ? (new ProductPlanResolver($this->productPlans))->resolve($cartItem)
            : null;

        if (! $config instanceof PlanConfig) {
            return null;
        }

        $siteTimezone = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
        $dueDate = $this->dueDateResolver->resolve($config, $this->clock->now(), $siteTimezone);
        $balanceAmount = $config->string('balance_type') === 'fixed'
            ? $config->int('balance_amount') * $quantity
            : $productTotal - $depositAmount;

        if ($balanceAmount <= 0) {
            return null;
        }

        return array_replace($storedSnapshot, [
            'version' => (int) ($storedSnapshot['version'] ?? 1),
            'product_id' => $productId,
            'variation_id' => $variationId,
            'original_quantity' => $quantity,
            'currency' => $this->display->currency($this->property($order, 'currency')),
            'product_total' => $productTotal,
            'deposit_amount' => $depositAmount,
            'balance_amount' => $balanceAmount,
            'collection_mode' => $config->collectionMode()->value,
            'projection_mode' => 'manual_payment_link',
            'payment_method' => $this->display->stringValue($this->property($order, 'payment_method')),
            'due_at_gmt' => $dueDate->dueAtGmt()->format('Y-m-d H:i:s'),
            'due_at_local' => $dueDate->dueAtLocal(),
            'due_timezone' => $dueDate->timezone(),
        ]);
    }

    private function depositAmountFromOrderItem(object $order, object $item): int
    {
        $lineTotal = $this->intProperty($item, 'line_total');

        return $lineTotal > 0 ? $lineTotal : $this->intProperty($order, 'total_amount');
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
}
