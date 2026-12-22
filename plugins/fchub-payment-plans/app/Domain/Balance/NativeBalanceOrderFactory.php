<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

use FChubPaymentPlans\Domain\Attempt\AttemptStatus;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\ScheduleLockManager;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\PaymentPlanOrderMeta;
use FChubPaymentPlans\Storage\AttemptRepository;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\Json;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Services\Payments\PaymentHelper;

final readonly class NativeBalanceOrderFactory
{
    public function __construct(
        private ScheduleRepository $schedules,
        private ?AttemptRepository $attempts = null,
        ?EventRepository $events = null,
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private NativeBalanceOrderItemFactory $items = new NativeBalanceOrderItemFactory(),
        private BalanceOrderSchedulePolicy $policy = new BalanceOrderSchedulePolicy(),
        private ?BalanceOrderLinkService $links = null,
        private BalanceOrderIdentity $identity = new BalanceOrderIdentity(),
        private ?ScheduleLockManager $locks = null,
    ) {
        unset($events);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function createOrReuseForSchedule(array $schedule, bool $recordAttempt = true): NativeBalanceOrderResult
    {
        $this->assertPayableSchedule($schedule);
        $scheduleId = (int) $schedule['id'];

        return $this->locks()->withLock(
            $scheduleId,
            function () use ($scheduleId, $schedule, $recordAttempt): NativeBalanceOrderResult {
                $fresh = $this->schedules->find($scheduleId) ?? $schedule;
                $this->assertPayableSchedule($fresh);

                $order = $this->findReusableOrder((int) ($fresh['balance_order_id'] ?? 0), $fresh);
                $checkout = $this->checkoutMeta($fresh);
                $snapshot = $this->snapshot($fresh);
                $created = false;

                if (! $order instanceof Order) {
                    $order = $this->createBalanceOrder($fresh);
                    $this->items->create($order, $fresh, $snapshot, $checkout);
                    $created = true;
                }

                $this->ensureCustomerFacingContext($order, $fresh, $created);

                if ($this->links instanceof BalanceOrderLinkService) {
                    $fresh = $this->links->seedGuestTokenHash($fresh);
                }

                $this->orderMeta->writeBalance($order, $fresh, $snapshot, $checkout);
                $resolved = $this->policy->resolveForSchedule($fresh);
                $config = $this->policy->withPersistedBalanceOrderConfig(
                    $resolved['config'],
                    $resolved,
                    $this->stringValue($resolved['balance_order']['precreated_at_gmt'] ?? '') ?: gmdate('Y-m-d H:i:s'),
                    $this->links instanceof BalanceOrderLinkService ? $this->links->guestTokenHash($fresh) : '',
                );

                $this->schedules->update($scheduleId, [
                    'balance_order_id' => (int) $order->id,
                    'expires_at_gmt' => $resolved['expires_at_gmt'],
                    'config' => $config,
                ]);

                $url = $this->paymentLink((string) $order->uuid);
                if ($recordAttempt) {
                    $this->recordAttempt($fresh, $order, $url);
                }

                return new NativeBalanceOrderResult($scheduleId, $order, $url, $created);
            },
            static function (): never {
                throw new \DomainException('This payment plan schedule is currently locked by another process.');
            },
        );
    }

    private function locks(): ScheduleLockManager
    {
        return $this->locks ?? new ScheduleLockManager($this->schedules);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function assertPayableSchedule(array $schedule): void
    {
        if ((int) ($schedule['id'] ?? 0) <= 0) {
            throw new \InvalidArgumentException('A persisted schedule is required.');
        }

        if ((int) ($schedule['balance_amount'] ?? 0) <= 0) {
            throw new \InvalidArgumentException('A positive balance amount is required.');
        }

        $status = ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''));
        if (in_array($status, [ScheduleStatus::Paid, ScheduleStatus::Canceled, ScheduleStatus::Expired], true)) {
            throw new \DomainException('This schedule is already paid, canceled, or expired.');
        }

        if ((string) ($schedule['collection_engine'] ?? 'native_payment_link') === 'fluentcart_subscription') {
            throw new \DomainException('Automatic subscription schedules do not create manual balance links.');
        }
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function findReusableOrder(int $orderId, array $schedule): ?Order
    {
        if ($orderId <= 0 || ! class_exists(Order::class)) {
            return null;
        }

        $order = Order::find($orderId);
        if (! $order instanceof Order) {
            $query = Order::query();
            $finder = [$query, 'find'];
            $order = is_callable($finder) ? $finder($orderId) : null;
        }

        if (! $order instanceof Order) {
            return null;
        }

        if ($this->orderMeta->role($order) !== PaymentPlanOrderRole::Balance) {
            return null;
        }

        if ($this->orderMeta->scheduleId($order) !== (int) $schedule['id']) {
            return null;
        }

        $orderStatus = strtolower(trim((string) ($order->status ?? '')));
        $paymentStatus = strtolower(trim((string) ($order->payment_status ?? '')));

        if (
            (string) $order->type !== 'payment'
            || in_array($orderStatus, ['canceled', 'cancelled', 'failed', 'refunded'], true)
            || in_array($paymentStatus, ['paid', 'failed', 'refunded', 'partially_refunded'], true)
        ) {
            return null;
        }

        return $this->matchesExpectedBalanceAmount($order, (int) $schedule['balance_amount']) ? $order : null;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function createBalanceOrder(array $schedule): Order
    {
        $query = Order::query();
        $amount = (int) $schedule['balance_amount'];
        $creator = [$query, 'create'];
        if (! is_callable($creator)) {
            throw new \RuntimeException('FluentCart order creation is not available.');
        }

        $source = $this->identity->contextFromSchedule($schedule);
        $order = $creator([
            'status' => 'pending',
            'type' => 'payment',
            'mode' => $this->resolveOrderMode($schedule),
            'fulfillment_type' => 'digital',
            'customer_id' => (int) $schedule['customer_id'],
            'user_id' => (int) ($schedule['user_id'] ?? 0),
            'payment_method' => '',
            'payment_method_title' => '',
            'payment_status' => 'pending',
            'currency' => (string) $schedule['currency'],
            'subtotal' => $amount,
            'discount_tax' => 0,
            'manual_discount_total' => 0,
            'coupon_discount_total' => 0,
            'shipping_tax' => 0,
            'shipping_total' => 0,
            'fee_total' => 0,
            'tax_total' => 0,
            'tax_behavior' => $this->resolveTaxBehavior($schedule),
            'total_amount' => $amount,
            'total_paid' => 0,
            'total_refund' => 0,
            'rate' => 1,
            'note' => $this->identity->settlementOrderNote($source),
            'config' => [
                'fchub_payment_plan_balance' => $this->checkoutMeta($schedule),
                Constants::BALANCE_ORDER_SETTLEMENT_KEY => [
                    'schedule_id' => (int) $schedule['id'],
                    'source_product_id' => (int) ($schedule['product_id'] ?? 0),
                    'source_variation_id' => (int) ($schedule['variation_id'] ?? 0),
                    'role' => PaymentPlanOrderRole::Balance->value,
                ],
            ],
        ]);

        if (! $order instanceof Order) {
            throw new \RuntimeException('FluentCart did not return a balance order.');
        }

        return $order;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function resolveOrderMode(array $schedule): string
    {
        $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
        if ($depositOrderId > 0 && class_exists(Order::class)) {
            $depositOrder = Order::find($depositOrderId);
            if ($depositOrder instanceof Order && isset($depositOrder->mode) && is_scalar($depositOrder->mode)) {
                $mode = strtolower(trim((string) $depositOrder->mode));
                if (in_array($mode, ['live', 'test'], true)) {
                    return $mode;
                }
            }
        }

        if (class_exists('\\FluentCart\\Api\\StoreSettings')) {
            $settings = new \FluentCart\Api\StoreSettings();
            $getter = [$settings, 'get'];
            if (is_callable($getter)) {
                $mode = $getter('order_mode');
                if (is_scalar($mode)) {
                    $normalized = strtolower(trim((string) $mode));
                    if (in_array($normalized, ['live', 'test'], true)) {
                        return $normalized;
                    }
                }
            }
        }

        return 'live';
    }

    /**
     * Inherit tax_behavior from the deposit order so FluentCart's locked custom-checkout
     * flow (which updates tax_total/total_amount without rewriting tax_behavior) keeps
     * exclusive/inclusive reporting and receipts consistent.
     *
     * @param array<string, mixed> $schedule
     */
    private function resolveTaxBehavior(array $schedule): int
    {
        $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
        if ($depositOrderId > 0 && class_exists(Order::class)) {
            $depositOrder = Order::find($depositOrderId);
            if ($depositOrder instanceof Order) {
                $behavior = (int) $depositOrder->tax_behavior;

                return in_array($behavior, [1, 2, 3], true) ? $behavior : 0;
            }
        }

        if (function_exists('get_option')) {
            $taxSettings = get_option('fluent_cart_tax_configuration_settings', []);
            if (is_array($taxSettings) && ($taxSettings['enable_tax'] ?? 'no') === 'yes') {
                return ($taxSettings['tax_inclusion'] ?? 'included') === 'included' ? 2 : 1;
            }
        }

        return 0;
    }

    /**
     * Match either the raw net balance amount or an exclusive-tax total computed by
     * FluentCart during a prior unpaid custom-checkout attempt on the same balance order.
     */
    private function matchesExpectedBalanceAmount(Order $order, int $expectedBalanceAmount): bool
    {
        if ((int) $order->total_amount === $expectedBalanceAmount) {
            return true;
        }

        $subtotal = $this->intProperty($order, 'subtotal');
        $taxTotal = $this->intProperty($order, 'tax_total');

        return $subtotal === $expectedBalanceAmount
            && $taxTotal > 0
            && (int) $order->total_amount === $expectedBalanceAmount + $taxTotal;
    }

    private function intProperty(object $object, string $property): int
    {
        $value = $object->{$property} ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private function snapshot(array $schedule): array
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $snapshot = is_array($config['checkout_snapshot'] ?? null) ? $config['checkout_snapshot'] : [];

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array{schedule_id:int,amount:int,currency:string,due_at_gmt:string}
     */
    private function checkoutMeta(array $schedule): array
    {
        return [
            'schedule_id' => (int) $schedule['id'],
            'amount' => (int) $schedule['balance_amount'],
            'currency' => (string) $schedule['currency'],
            'due_at_gmt' => (string) $schedule['due_at_gmt'],
        ];
    }

    private function paymentLink(string $orderUuid): string
    {
        if (class_exists(PaymentHelper::class)) {
            return PaymentHelper::getCustomPaymentLink($orderUuid);
        }

        return add_query_arg(
            ['order_hash' => $orderUuid],
            home_url('/?fluent-cart=custom_checkout'),
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function recordAttempt(array $schedule, Order $order, string $url): void
    {
        if (! $this->attempts instanceof AttemptRepository) {
            return;
        }

        $attemptNo = max(1, (int) ($schedule['attempt_count'] ?? 0) + 1);
        $this->attempts->insert([
            'schedule_id' => (int) $schedule['id'],
            'attempt_no' => $attemptNo,
            'mode' => 'manual',
            'status' => AttemptStatus::Pending->value,
            'order_id' => (int) $order->id,
            'amount' => (int) $schedule['balance_amount'],
            'currency' => (string) $schedule['currency'],
            'raw_ref' => ['payment_link' => $url],
        ]);
        $this->schedules->update((int) $schedule['id'], ['attempt_count' => $attemptNo]);
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function ensureCustomerFacingContext(Order $order, array $schedule, bool $created = false): void
    {
        $source = $this->identity->contextFromSchedule($schedule);
        $this->ensureDisplayInvoiceReference($order, $source);

        if ($created) {
            return;
        }

        if (! class_exists(OrderItem::class)) {
            return;
        }

        $otherInfo = [
            'fchub_payment_plan_balance' => $this->checkoutMeta($schedule) + [
                'source_product_id' => (int) ($schedule['product_id'] ?? 0),
                'source_variation_id' => (int) ($schedule['variation_id'] ?? 0),
                'source_product_title' => $source['product_title'],
                'source_item_title' => $source['item_title'],
                'source_order_invoice_no' => $source['invoice_no'],
                'source_order_uuid' => $source['order_uuid'],
                Constants::BALANCE_ORDER_SETTLEMENT_KEY => 'yes',
            ],
            'is_custom' => true,
        ];

        $updates = [
            'post_id' => (int) ($schedule['product_id'] ?? 0),
            'object_id' => (int) ($schedule['variation_id'] ?? 0),
            'post_title' => $this->identity->settlementPostTitle($source),
            'title' => $this->identity->settlementLineTitle($source),
            // Query-builder update bypasses Eloquent mutators; encode JSON explicitly.
            'other_info' => Json::encodeArray($otherInfo),
        ];

        $orderNote = $this->identity->settlementOrderNote($source);

        $query = OrderItem::query();
        if (method_exists($query, 'where') && method_exists($query, 'update')) {
            $query->where('order_id', (int) $order->id)->update($updates);
        }

        $orderQuery = Order::query();
        if (method_exists($orderQuery, 'where') && method_exists($orderQuery, 'update')) {
            $orderQuery->where('id', (int) $order->id)->update([
                'note' => $orderNote,
            ]);
        }
    }

    /**
     * @param array{product_title: string, item_title: string, invoice_no: string, order_uuid: string} $source
     */
    private function ensureDisplayInvoiceReference(Order $order, array $source): void
    {
        $invoiceNo = $this->identity->settlementInvoiceNo($source);
        if ($invoiceNo === '') {
            return;
        }

        if ($this->stringValue($order->invoice_no ?? '') === $invoiceNo) {
            return;
        }

        $query = Order::query();
        if (method_exists($query, 'where') && method_exists($query, 'update')) {
            $query->where('id', (int) $order->id)->update([
                'invoice_no' => $invoiceNo,
            ]);
        }

        $order->invoice_no = $invoiceNo;
    }
}
