<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;

/**
 * Coordinates FluentCart admin widget slots and customer order detail panels,
 * delegating schedule/order resolution and HTML markup to dedicated collaborators.
 */
final class OrderWidgets
{
    private readonly SchedulePresentationResolver $resolver;
    private readonly OrderWidgetRenderer $renderer;

    public function __construct(
        private readonly ?ScheduleRepository $scheduleRepository = null,
        PaymentPlanSnapshotExtractor $snapshotExtractor = new PaymentPlanSnapshotExtractor(),
        private readonly PaymentPlanDisplay $display = new PaymentPlanDisplay(),
        private readonly ProductPlanConfigRepository $productPlans = new ProductPlanConfigRepository(),
        DueDateResolver $dueDateResolver = new DueDateResolver(),
        Clock $clock = new Clock(),
        BalanceOrderSchedulePolicy $balancePolicy = new BalanceOrderSchedulePolicy(),
        ?SchedulePresentationResolver $resolver = null,
        ?OrderWidgetRenderer $renderer = null,
    ) {
        $this->resolver = $resolver ?? new SchedulePresentationResolver(
            $scheduleRepository,
            $snapshotExtractor,
            $display,
            $productPlans,
            $dueDateResolver,
            $clock,
            $balancePolicy,
        );
        $this->renderer = $renderer ?? new OrderWidgetRenderer($display);
    }

    public function render(mixed $order): string
    {
        return $this->renderStatus($order);
    }

    /**
     * Native FluentCart 2.3.5 single order main-column widget slot.
     *
     * @param list<array<string, mixed>> $widgets
     * @return list<array<string, mixed>>
     */
    public function singleOrderPageMain(array $widgets, mixed $data): array
    {
        $content = $this->renderStatus($this->resolveOrderFromData($data));
        if ($content === '') {
            return $widgets;
        }

        $widgets[] = $this->renderer->wrapWidget(
            __('Payment plan', Constants::TEXT_DOMAIN),
            __('Deposit and scheduled balance', Constants::TEXT_DOMAIN),
            $content,
        );

        return $widgets;
    }

    /**
     * Native FluentCart 2.3.5 customer profile main-column widget slot.
     *
     * @param list<array<string, mixed>> $widgets
     * @return list<array<string, mixed>>
     */
    public function customerPageMain(array $widgets, mixed $data): array
    {
        if ($this->scheduleRepository === null) {
            return $widgets;
        }

        $customerId = $this->extractEntityId($data, 'customer', 'customer_id');
        if ($customerId <= 0) {
            return $widgets;
        }

        $schedules = $this->scheduleRepository->findForCustomer($customerId);
        if ($schedules === []) {
            return $widgets;
        }

        $depositOrderIds = array_values(array_unique(array_filter(
            array_map(static fn (array $schedule): int => (int) ($schedule['deposit_order_id'] ?? 0), $schedules),
            static fn (int $orderId): bool => $orderId > 0,
        )));
        $this->resolver->preloadOrders($depositOrderIds);

        $rows = array_map(fn (array $schedule): array => $this->customerScheduleRow($schedule), $schedules);
        $count = count($schedules);
        $subtitle = $count === 1
            ? __('1 payment plan schedule', Constants::TEXT_DOMAIN)
            : sprintf(
                /* translators: %d: number of payment plan schedules. */
                __('%d payment plan schedules', Constants::TEXT_DOMAIN),
                $count,
            );

        $widgets[] = $this->renderer->wrapWidget(
            __('Payment plans', Constants::TEXT_DOMAIN),
            $subtitle,
            $this->renderer->renderCustomerSchedulesTable($rows),
        );

        return $widgets;
    }

    /**
     * Native FluentCart 2.3.5 single subscription sidebar widget slot.
     *
     * @param list<array<string, mixed>> $widgets
     * @return list<array<string, mixed>>
     */
    public function singleSubscriptionPage(array $widgets, mixed $data): array
    {
        if ($this->scheduleRepository === null) {
            return $widgets;
        }

        $subscriptionId = $this->extractEntityId($data, 'subscription', 'subscription_id');
        if ($subscriptionId <= 0) {
            return $widgets;
        }

        $schedule = $this->scheduleRepository->findBySubscriptionId($subscriptionId);
        if (! is_array($schedule)) {
            return $widgets;
        }

        $status = $this->stringValue($schedule['status'] ?? 'pending');
        $currency = $this->display->currency($schedule['currency'] ?? '');
        $balanceAmount = $this->display->amountMinor($schedule['balance_amount'] ?? 0);
        $dueText = $this->display->formatDueDate(
            $this->stringValue($schedule['due_at_local'] ?? ''),
            $this->stringValue($schedule['due_timezone'] ?? ''),
        );
        $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
        $depositOrder = $depositOrderId > 0 ? $this->resolver->findOrder($depositOrderId) : null;

        $content = $this->renderer->renderSubscriptionSummary([
            'status_label' => $this->display->statusLabel($status),
            'status_tone' => $this->resolver->statusTone($status),
            'balance_text' => $balanceAmount > 0 && ! in_array($status, ['paid', 'canceled', 'expired'], true)
                ? $this->display->formatAmount($balanceAmount, $currency)
                : __('No upcoming payment', Constants::TEXT_DOMAIN),
            'due_text' => $dueText !== '' ? $dueText : __('Not scheduled', Constants::TEXT_DOMAIN),
            'deposit_order_id' => $depositOrderId,
            'deposit_order_reference' => $this->resolver->orderReference($depositOrder, $depositOrderId, true),
            'schedule_uuid' => $this->stringValue($schedule['uuid'] ?? ''),
            'schedule_id' => (int) ($schedule['id'] ?? 0),
        ]);

        $widgets[] = $this->renderer->wrapWidget(
            __('Payment plan', Constants::TEXT_DOMAIN),
            __('Collects scheduled payment plan balance', Constants::TEXT_DOMAIN),
            $content,
        );

        return $widgets;
    }

    /**
     * Native FluentCart 2.3.5 single product sidebar widget slot.
     *
     * @param list<array<string, mixed>> $widgets
     * @return list<array<string, mixed>>
     */
    public function singleProductPage(array $widgets, mixed $data): array
    {
        $productId = $this->extractProductId($data);
        if ($productId <= 0) {
            return $widgets;
        }

        $configUrl = admin_url('admin.php?page=fluent-cart#/products/' . $productId . '/payment-plan');
        $rawConfig = $this->productPlans->load($productId);

        if (empty($rawConfig['enabled'])) {
            $widgets[] = $this->renderer->wrapWidget(
                __('Payment plan', Constants::TEXT_DOMAIN),
                __('Not enabled', Constants::TEXT_DOMAIN),
                $this->renderer->renderProductSummary($configUrl, null),
            );

            return $widgets;
        }

        $config = PlanConfig::fromArray($rawConfig);
        $summary = $this->productPlans->productSummary($productId);
        $currency = $this->display->currency($summary['currency'] ?? 'EUR');
        $depositText = $config->string('deposit_type') === 'percent'
            ? sprintf('%d%%', $config->int('deposit_percent'))
            : $this->display->formatAmount($config->int('deposit_amount'), $currency);

        $widgets[] = $this->renderer->wrapWidget(
            __('Payment plan', Constants::TEXT_DOMAIN),
            __('Enabled for this product', Constants::TEXT_DOMAIN),
            $this->renderer->renderProductSummary($configUrl, [
                'deposit' => $depositText,
                'due' => $this->productDueRuleLabel($config),
                'collection' => $this->display->collectionLabel($config->collectionMode()->value, ''),
            ]),
        );

        return $widgets;
    }

    public function renderStatus(mixed $order): string
    {
        $details = $this->resolver->resolveOrderDetails($order);
        if (! ($details['is_payment_plan'] ?? false)) {
            return '';
        }

        return $this->renderer->renderAdminOrderStatus($details);
    }

    /**
     * @param array<string, mixed> $parts
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function customerOrderDetailsSectionParts(array $parts, array $context): array
    {
        $content = $this->renderCustomerOrderPanel($context['order'] ?? null);
        if ($content === '') {
            return $parts;
        }

        if (function_exists('wp_enqueue_style')) {
            wp_enqueue_style('fchub-payment-plans-frontend');
        }

        $parts['after_summary'] = $this->stringValue($parts['after_summary'] ?? '') . $content;

        return $parts;
    }

    public function renderCustomerOrderPanel(mixed $order): string
    {
        $details = $this->resolver->resolveOrderDetails($order);
        if (! ($details['is_payment_plan'] ?? false)) {
            return '';
        }

        return $this->renderer->renderCustomerOrderPanel($details);
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array{
     *     title: string,
     *     status_label: string,
     *     status_tone: string,
     *     deposit: string,
     *     balance: string,
     *     due: string,
     *     schedule_uuid: string,
     *     deposit_order_id: int,
     *     balance_order_id: int
     * }
     */
    private function customerScheduleRow(array $schedule): array
    {
        $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
        $depositOrder = $depositOrderId > 0 ? $this->resolver->findOrder($depositOrderId) : null;
        $title = $this->resolver->sourceProductTitle($depositOrder, (int) ($schedule['product_id'] ?? 0));
        if ($title === '') {
            $title = __('Payment plan', Constants::TEXT_DOMAIN);
        }

        $status = $this->stringValue($schedule['status'] ?? 'pending');
        $currency = $this->display->currency($schedule['currency'] ?? '');
        $due = $this->display->formatDueDate(
            $this->stringValue($schedule['due_at_local'] ?? ''),
            $this->stringValue($schedule['due_timezone'] ?? ''),
        );

        return [
            'title' => $title,
            'status_label' => $this->display->statusLabel($status),
            'status_tone' => $this->resolver->statusTone($status),
            'deposit' => $this->display->formatAmount($this->display->amountMinor($schedule['deposit_amount'] ?? 0), $currency),
            'balance' => $this->display->formatAmount($this->display->amountMinor($schedule['balance_amount'] ?? 0), $currency),
            'due' => $due !== '' ? $due : __('Not scheduled', Constants::TEXT_DOMAIN),
            'schedule_uuid' => $this->stringValue($schedule['uuid'] ?? ''),
            'deposit_order_id' => $depositOrderId,
            'balance_order_id' => (int) ($schedule['balance_order_id'] ?? 0) ?: (int) ($schedule['native_renewal_order_id'] ?? 0),
        ];
    }

    private function productDueRuleLabel(PlanConfig $config): string
    {
        $ruleType = $config->string('due_rule_type');
        if ($ruleType === 'days_before_event') {
            return sprintf(
                /* translators: %d: number of days before event. */
                __('%d days before event', Constants::TEXT_DOMAIN),
                $config->int('days_before_event'),
            );
        }

        if ($ruleType === 'relative_days') {
            return sprintf(
                /* translators: %d: number of days after purchase. */
                __('%d days after purchase', Constants::TEXT_DOMAIN),
                $config->int('relative_days'),
            );
        }

        $dueDate = $config->string('due_date');
        $siteTimezone = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
        $formatted = $dueDate !== '' ? $this->display->formatDueDate($dueDate, $siteTimezone) : '';

        return $formatted !== '' ? $formatted : __('Fixed date', Constants::TEXT_DOMAIN);
    }

    private function resolveOrderFromData(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        if (isset($data['order']) && (is_object($data['order']) || is_array($data['order']))) {
            return $data['order'];
        }

        $orderId = is_numeric($data['order_id'] ?? null) ? (int) $data['order_id'] : 0;

        return $orderId > 0 ? $this->resolver->findOrder($orderId) : $data;
    }

    private function extractEntityId(mixed $data, string $entityKey, string $idKey): int
    {
        if (is_array($data)) {
            $fromEntity = $this->intProperty($data[$entityKey] ?? null, 'id');
            if ($fromEntity > 0) {
                return $fromEntity;
            }

            return is_numeric($data[$idKey] ?? null) ? (int) $data[$idKey] : 0;
        }

        return $this->intProperty($data, 'id');
    }

    private function extractProductId(mixed $data): int
    {
        if (is_numeric($data)) {
            return (int) $data;
        }

        if (is_array($data)) {
            if (is_numeric($data['product_id'] ?? null) && (int) $data['product_id'] > 0) {
                return (int) $data['product_id'];
            }

            foreach (['editableProduct', 'product'] as $key) {
                $entity = $data[$key] ?? null;
                $id = $this->intProperty($entity, 'ID') ?: $this->intProperty($entity, 'id');
                if ($id > 0) {
                    return $id;
                }
            }

            return 0;
        }

        return $this->intProperty($data, 'ID') ?: $this->intProperty($data, 'id');
    }

    private function intProperty(mixed $object, string $property): int
    {
        $value = is_object($object) && isset($object->{$property})
            ? $object->{$property}
            : (is_array($object) && array_key_exists($property, $object) ? $object[$property] : null);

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
