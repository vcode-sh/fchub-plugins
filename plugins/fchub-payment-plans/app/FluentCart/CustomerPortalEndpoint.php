<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FluentCart\Api\FluentCartGeneralApi;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\URL;

/**
 * Registers and renders the FluentCart customer dashboard payment-plans tab,
 * delegating data resolution and HTML rendering to dedicated collaborators.
 */
final readonly class CustomerPortalEndpoint
{
    private SchedulePresentationResolver $resolver;
    private CustomerPortalRenderer $renderer;

    public function __construct(
        ScheduleRepository $schedules,
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
        PaymentPlanSnapshotExtractor $snapshotExtractor = new PaymentPlanSnapshotExtractor(),
        ProductPlanConfigRepository $productPlans = new ProductPlanConfigRepository(),
        DueDateResolver $dueDateResolver = new DueDateResolver(),
        Clock $clock = new Clock(),
        BalanceOrderSchedulePolicy $balancePolicy = new BalanceOrderSchedulePolicy(),
        ?SchedulePresentationResolver $resolver = null,
        ?CustomerPortalRenderer $renderer = null,
    ) {
        $this->resolver = $resolver ?? new SchedulePresentationResolver(
            $schedules,
            $snapshotExtractor,
            $display,
            $productPlans,
            $dueDateResolver,
            $clock,
            $balancePolicy,
        );
        $this->renderer = $renderer ?? new CustomerPortalRenderer();
    }

    public function register(): void
    {
        if (! class_exists(FluentCartGeneralApi::class)) {
            return;
        }

        try {
            FluentCartGeneralApi::getInstance()->addCustomerDashboardEndpoint('payment-plans', [
                'title' => __('Payment Plans', Constants::TEXT_DOMAIN),
                'render_callback' => [$this, 'render'],
                'icon_svg' => $this->renderer->menuIconSvg(),
            ]);
        } catch (\Throwable) {
            return;
        }
    }

    public function render(): void
    {
        if (function_exists('wp_enqueue_style')) {
            wp_enqueue_style('fchub-payment-plans-frontend');
        }

        $userId = get_current_user_id();
        $customerId = $this->currentCustomerId();

        if ($userId <= 0 && $customerId <= 0) {
            $this->renderer->renderEmpty(
                __('Sign in to view payment plans', Constants::TEXT_DOMAIN),
                __('Your payment plan purchases will appear here after you sign in.', Constants::TEXT_DOMAIN),
            );

            return;
        }

        $sources = $this->resolver->resolvePortalSources($customerId, $userId);
        if ($sources['schedules'] === [] && $sources['plan_orders'] === []) {
            $this->renderer->renderEmpty(
                __('No payment plans yet', Constants::TEXT_DOMAIN),
                __('Your payment plan purchases will appear here after checkout.', Constants::TEXT_DOMAIN),
            );

            return;
        }

        $this->renderer->renderRows(
            $this->buildRows($sources['schedules'], $sources['orders_by_id'], $sources['plan_orders']),
        );
    }

    /**
     * @param list<array<string, mixed>> $schedules
     * @param array<int, Order> $ordersById
     * @param list<array{order: object, snapshot: array<string, mixed>, recovered: bool}> $orders
     * @return list<array{
     *     sort_key: string,
     *     invoice_label: string,
     *     date_label: string,
     *     title: string,
     *     meta_lines: list<string>,
     *     status_label: string,
     *     status_tone: string,
     *     amount_label: string,
     *     due_label: string,
     *     link_url: string,
     *     pay_url: string
     * }>
     */
    private function buildRows(array $schedules, array $ordersById, array $orders): array
    {
        $rows = [];

        foreach ($schedules as $schedule) {
            $rows[] = $this->rowFromSchedule($schedule, $ordersById);
        }

        foreach ($orders as $order) {
            $rows[] = $this->rowFromOrder($order);
        }

        usort($rows, static fn (array $left, array $right): int => strcmp($right['sort_key'], $left['sort_key']));

        return $rows;
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<int, Order> $ordersById
     * @return array{
     *     sort_key: string,
     *     invoice_label: string,
     *     date_label: string,
     *     title: string,
     *     meta_lines: list<string>,
     *     status_label: string,
     *     status_tone: string,
     *     amount_label: string,
     *     due_label: string,
     *     link_url: string,
     *     pay_url: string
     * }
     */
    private function rowFromSchedule(array $schedule, array $ordersById): array
    {
        $order = $this->scheduleDisplayOrder($schedule, $ordersById);
        $sourceOrder = $this->sourceOrder($schedule, $ordersById);
        $balanceAmount = $this->display->amountMinor($schedule['balance_amount'] ?? 0);
        $dueLabel = $this->dueDateLabel(
            (string) ($schedule['due_at_local'] ?? ''),
            (string) ($schedule['due_timezone'] ?? ''),
        );
        $viewState = $this->resolver->resolveScheduleViewState($schedule, $dueLabel, true);
        $balanceOrderId = (int) ($schedule['balance_order_id'] ?? 0);
        $balanceOrder = $balanceOrderId > 0 ? ($ordersById[$balanceOrderId] ?? null) : null;

        return [
            'sort_key' => $this->sortKey(
                $order instanceof Order ? $this->display->stringValue($this->property($order, 'created_at')) : '',
                $this->display->stringValue($schedule['due_at_local'] ?? ''),
            ),
            'invoice_label' => $this->scheduleInvoiceLabel($schedule, $order, $sourceOrder),
            'date_label' => $order instanceof Order ? $this->orderDateLabel($order) : '',
            'title' => $this->scheduleTitle($schedule, $order, $sourceOrder),
            'meta_lines' => $this->scheduleMetaLines($order, $schedule, $sourceOrder),
            'status_label' => $viewState['status'],
            'status_tone' => $viewState['tone'],
            'amount_label' => $balanceAmount > 0
                ? $this->display->formatAmount($balanceAmount, $this->display->stringValue($schedule['currency'] ?? ''))
                : __('No upcoming payment', Constants::TEXT_DOMAIN),
            'due_label' => $viewState['due_text'],
            'link_url' => $order instanceof Order ? $this->orderUrl($order) : '',
            'pay_url' => $viewState['actionable'] ? $this->resolver->paymentLink($schedule, $balanceOrder) : '',
        ];
    }

    /**
     * @param array{order: object, snapshot: array<string, mixed>, recovered: bool} $planOrder
     * @return array{
     *     sort_key: string,
     *     invoice_label: string,
     *     date_label: string,
     *     title: string,
     *     meta_lines: list<string>,
     *     status_label: string,
     *     status_tone: string,
     *     amount_label: string,
     *     due_label: string,
     *     link_url: string,
     *     pay_url: string
     * }
     */
    private function rowFromOrder(array $planOrder): array
    {
        $order = $planOrder['order'];
        $snapshot = $planOrder['snapshot'];
        $balanceAmount = $this->display->amountMinor($snapshot['balance_amount'] ?? 0);
        $statusCode = $balanceAmount > 0 ? 'scheduled' : 'paid';

        return [
            'sort_key' => $this->sortKey($this->display->stringValue($this->property($order, 'created_at'))),
            'invoice_label' => $this->invoiceLabel($order),
            'date_label' => $this->orderDateLabel($order),
            'title' => $this->orderTitle($order),
            'meta_lines' => array_values(array_filter([
                $balanceAmount > 0
                    ? __('Deposit paid', Constants::TEXT_DOMAIN)
                    : __('Paid in full', Constants::TEXT_DOMAIN),
                $this->paymentMethodLabel($order),
            ])),
            'status_label' => $this->display->statusLabel($statusCode),
            'status_tone' => $this->resolver->statusTone($statusCode),
            'amount_label' => $balanceAmount > 0
                ? $this->display->formatAmount($balanceAmount, $this->display->currency(
                    $snapshot['currency'] ?? $this->property($order, 'currency'),
                ))
                : __('No upcoming payment', Constants::TEXT_DOMAIN),
            'due_label' => $this->dueDateLabel(
                $this->display->stringValue($snapshot['due_at_local'] ?? ''),
                $this->display->stringValue($snapshot['due_timezone'] ?? ''),
            ),
            'link_url' => $this->orderUrl($order),
            'pay_url' => '',
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     * @return list<string>
     */
    private function scheduleMetaLines(?object $order, array $schedule, ?object $sourceOrder = null): array
    {
        $lines = [];

        if ($order instanceof Order) {
            $orderId = $this->intProperty($order, 'id');
            $isDepositOrder = $orderId > 0 && $orderId === (int) ($schedule['deposit_order_id'] ?? 0);
            $role = $this->orderMetaValue($order, Constants::ORDER_META_ROLE);

            $lines[] = $isDepositOrder
                ? __('Deposit paid', Constants::TEXT_DOMAIN)
                : ($role === 'balance'
                    ? $this->display->remainingBalanceLabel()
                    : ($role !== ''
                        ? $this->display->roleLabel($role)
                        : $this->display->collectionLabel(
                            (string) ($schedule['collection_mode'] ?? ''),
                            (string) ($schedule['collection_engine'] ?? ''),
                        )));

            $lines[] = $this->paymentMethodLabel($order);
            if ($role === 'balance') {
                $reference = $this->resolver->orderReference($sourceOrder, 0, false);
                if ($reference !== '') {
                    $lines[] = $this->display->fromOrderLabel($reference);
                }
            }
        } else {
            $lines[] = $this->display->collectionLabel(
                (string) ($schedule['collection_mode'] ?? ''),
                (string) ($schedule['collection_engine'] ?? ''),
            );
        }

        return array_values(array_filter($lines));
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function scheduleTitle(array $schedule, ?object $order = null, ?object $sourceOrder = null): string
    {
        $balanceOrderId = (int) ($schedule['balance_order_id'] ?? 0);
        $displayOrderId = $order instanceof Order ? $this->intProperty($order, 'id') : 0;

        if ($balanceOrderId > 0 && $displayOrderId === $balanceOrderId) {
            $title = $this->resolver->sourceProductTitle($sourceOrder);
            if ($title !== '') {
                return $title;
            }
        }

        return $order instanceof Order ? $this->orderTitle($order) : __('Payment plan', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function scheduleInvoiceLabel(array $schedule, ?object $order = null, ?object $sourceOrder = null): string
    {
        $balanceOrderId = (int) ($schedule['balance_order_id'] ?? 0);
        $displayOrderId = $order instanceof Order ? $this->intProperty($order, 'id') : 0;
        $invoice = $order instanceof Order ? $this->display->stringValue($this->property($order, 'invoice_no')) : '';

        if ($balanceOrderId > 0 && $displayOrderId === $balanceOrderId && $invoice === '') {
            $reference = $this->resolver->orderReference($sourceOrder, 0, false);
            if ($reference !== '') {
                return sprintf(
                    /* translators: %s: original order invoice reference. */
                    __('Balance for %s', Constants::TEXT_DOMAIN),
                    $reference,
                );
            }
        }

        return $this->invoiceLabel($order);
    }

    private function invoiceLabel(?object $order): string
    {
        $reference = $this->resolver->orderReference($order, 0, false);

        return $reference !== '' ? $reference : __('Payment plan', Constants::TEXT_DOMAIN);
    }

    private function orderTitle(object $order): string
    {
        if ($this->orderMetaValue($order, Constants::ORDER_META_ROLE) === 'balance') {
            $title = $this->resolver->sourceProductTitle($order);
            if ($title !== '') {
                return $title;
            }
        }

        $item = $this->resolver->projectedPlanItem($order);
        $title = is_object($item)
            ? $this->display->stringValue($this->property($item, 'post_title') ?: $this->property($item, 'title'))
            : '';

        return $title !== '' ? $title : $this->display->remainingBalanceLabel();
    }

    private function orderDateLabel(object $order): string
    {
        $createdAt = $this->display->stringValue($this->property($order, 'created_at'));
        if ($createdAt === '') {
            return '';
        }

        $siteTimezone = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';

        return $this->display->formatDueDate($createdAt, $siteTimezone);
    }

    private function dueDateLabel(string $dueAtLocal, string $timezone): string
    {
        $due = $this->display->formatDueDate($dueAtLocal, $timezone);

        return $due !== '' ? $due : __('Not scheduled', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<int, Order> $ordersById
     */
    private function scheduleDisplayOrder(array $schedule, array $ordersById): ?Order
    {
        foreach (['balance_order_id', 'deposit_order_id', 'native_renewal_order_id'] as $key) {
            $orderId = (int) ($schedule[$key] ?? 0);
            if ($orderId > 0 && isset($ordersById[$orderId])) {
                return $ordersById[$orderId];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<int, Order> $ordersById
     */
    private function sourceOrder(array $schedule, array $ordersById): ?Order
    {
        $orderId = (int) ($schedule['deposit_order_id'] ?? 0);

        return $orderId > 0 ? ($ordersById[$orderId] ?? null) : null;
    }

    private function currentCustomerId(): int
    {
        if (! class_exists(CustomerResource::class)) {
            return 0;
        }

        try {
            $customer = CustomerResource::getCurrentCustomer();
        } catch (\Throwable) {
            return 0;
        }

        return is_object($customer) && isset($customer->id) && is_numeric($customer->id) ? (int) $customer->id : 0;
    }

    private function paymentMethodLabel(object $order): string
    {
        $method = $this->display->stringValue(
            $this->property($order, 'payment_method_title') ?: $this->property($order, 'payment_method'),
        );

        return $method !== ''
            ? sprintf(
                /* translators: %s: payment method title. */
                __('Paid via %s', Constants::TEXT_DOMAIN),
                $method,
            )
            : '';
    }

    private function orderUrl(object $order): string
    {
        $uuid = $this->display->stringValue($this->property($order, 'uuid'));

        return $uuid !== '' && class_exists(URL::class) ? URL::getCustomerDashboardUrl('order/' . $uuid) : '';
    }

    private function orderMetaValue(object $order, string $metaKey): string
    {
        if (! method_exists($order, 'getMeta')) {
            return '';
        }

        try {
            return $this->display->stringValue($order->getMeta($metaKey, ''));
        } catch (\Throwable) {
            return '';
        }
    }

    private function sortKey(string $primary, string $fallback = ''): string
    {
        $primary = trim($primary);

        return $primary !== '' ? $primary : trim($fallback);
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
