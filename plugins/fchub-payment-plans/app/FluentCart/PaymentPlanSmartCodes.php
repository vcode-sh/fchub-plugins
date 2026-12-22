<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;
use FluentCart\App\Services\Payments\PaymentHelper;

/**
 * Registers native FluentCart {{payment_plan.*}} SmartCodes across email editors,
 * confirmation pages, and PDF/template smartcode fallback resolution.
 */
final readonly class PaymentPlanSmartCodes
{
    /** @var list<string> */
    private const SUPPORTED_FIELDS = [
        'plan_label',
        'product_title',
        'order_ref',
        'deposit_amount',
        'balance_amount',
        'due_date',
        'status',
        'collection_method',
        'pay_url',
        'schedule_summary',
        'recipient_email',
    ];

    public function __construct(
        private ?ScheduleRepository $schedules = null,
        private ?BalanceOrderLinkService $links = null,
        private MoneyFormatter $money = new MoneyFormatter(),
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private PaymentPlanSnapshotExtractor $snapshots = new PaymentPlanSnapshotExtractor(),
    ) {
    }

    public function register(): void
    {
        add_filter('fluent_cart/editor_shortcodes', [$this, 'registerEditorShortcodes']);
        add_filter('fluent_cart/confirmation_shortcodes', [$this, 'registerConfirmationShortcodes'], 10, 2);
        add_filter('fluent_cart/smartcode_fallback', [$this, 'resolveFallback'], 10, 2);
    }

    /**
     * @param mixed $shortcodes
     * @return array<string, mixed>
     */
    public function registerEditorShortcodes(mixed $shortcodes): array
    {
        $groups = is_array($shortcodes) ? $shortcodes : [];
        $groups['payment_plan'] = $this->shortcodeGroup();

        return $groups;
    }

    /**
     * @param mixed $groups
     * @param mixed $context
     * @return array<int|string, mixed>
     */
    public function registerConfirmationShortcodes(mixed $groups, mixed $context = []): array
    {
        unset($context);

        $list = is_array($groups) ? $groups : [];
        foreach ($list as $group) {
            if (is_array($group) && ($group['key'] ?? null) === 'payment_plan') {
                return $list;
            }
        }

        $list[] = $this->shortcodeGroup();

        return $list;
    }

    /**
     * Resolves {{payment_plan.*}} SmartCodes via FluentCart's smartcode_fallback filter.
     *
     * @param mixed $code
     * @param mixed $data
     */
    public function resolveFallback(mixed $code, mixed $data = []): mixed
    {
        if (! is_string($code)) {
            return $code;
        }

        $trimmed = trim($code);
        $parts = explode('|', $trimmed, 2);
        $rawCode = trim($parts[0]);
        $defaultValue = isset($parts[1]) && ! str_starts_with($parts[1], '|')
            ? trim($parts[1])
            : '';

        if (! str_starts_with($rawCode, 'payment_plan.')) {
            return $code;
        }

        $field = substr($rawCode, strlen('payment_plan.'));
        if (! in_array($field, self::SUPPORTED_FIELDS, true)) {
            return $code;
        }

        $context = is_array($data) ? $data : [];
        $resolved = $this->resolveField($field, $context);

        if ($resolved === '' && $defaultValue !== '') {
            return $defaultValue;
        }

        return $resolved;
    }

    /**
     * @return array{title: string, key: string, shortcodes: array<string, string>}
     */
    public function shortcodeGroup(): array
    {
        return [
            'title' => __('Payment Plan', Constants::TEXT_DOMAIN),
            'key' => 'payment_plan',
            'shortcodes' => [
                '{{payment_plan.plan_label}}' => __('Plan label', Constants::TEXT_DOMAIN),
                '{{payment_plan.product_title}}' => __('Product name', Constants::TEXT_DOMAIN),
                '{{payment_plan.order_ref}}' => __('Original order reference', Constants::TEXT_DOMAIN),
                '{{payment_plan.deposit_amount}}' => __('Deposit paid', Constants::TEXT_DOMAIN),
                '{{payment_plan.balance_amount}}' => __('Remaining balance', Constants::TEXT_DOMAIN),
                '{{payment_plan.due_date}}' => __('Due date', Constants::TEXT_DOMAIN),
                '{{payment_plan.status}}' => __('Schedule status', Constants::TEXT_DOMAIN),
                '{{payment_plan.collection_method}}' => __('Collection method', Constants::TEXT_DOMAIN),
                '{{payment_plan.pay_url}}' => __('Balance payment URL', Constants::TEXT_DOMAIN),
                '{{payment_plan.schedule_summary}}' => __('Schedule summary', Constants::TEXT_DOMAIN),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function resolveField(string $field, array $context): string
    {
        $direct = is_array($context['payment_plan'] ?? null) ? $context['payment_plan'] : [];
        if (array_key_exists($field, $direct) && is_scalar($direct[$field])) {
            $value = trim((string) $direct[$field]);
            if ($value !== '') {
                return $value;
            }
        }

        if ($field === 'recipient_email') {
            return $this->resolveRecipientEmail($context);
        }

        $order = is_object($context['order'] ?? null) ? $context['order'] : null;
        $schedule = $this->resolveSchedule($context, $order);
        $snapshot = $order !== null ? $this->snapshots->fromOrder($order) : [];

        if ($schedule === [] && $snapshot === []) {
            return '';
        }

        return match ($field) {
            'plan_label' => $this->resolvePlanLabel($schedule, $snapshot),
            'product_title' => $this->resolveProductTitle($schedule, $snapshot, $order),
            'order_ref' => $this->resolveOrderRef($schedule, $snapshot, $order),
            'deposit_amount' => $this->resolveMinorMoney($schedule, $snapshot, 'deposit_amount', $order),
            'balance_amount' => $this->resolveMinorMoney($schedule, $snapshot, 'balance_amount', $order),
            'due_date' => $this->resolveDueDate($schedule, $snapshot),
            'status' => $this->resolveStatus($schedule, $snapshot),
            'collection_method' => $this->resolveCollectionMethod($schedule, $snapshot),
            'pay_url' => $this->resolvePayUrl($schedule),
            'schedule_summary' => $this->resolveScheduleSummary($schedule, $snapshot, $order),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function resolveSchedule(array $context, ?object $order): array
    {
        if (is_array($context['schedule'] ?? null) && $context['schedule'] !== []) {
            return $context['schedule'];
        }

        if ($order === null || ! $this->schedules instanceof ScheduleRepository) {
            return [];
        }

        $scheduleId = $this->orderMeta->scheduleId($order);
        if ($scheduleId > 0) {
            $found = $this->schedules->find($scheduleId);
            if ($found !== null) {
                return $found;
            }
        }

        $orderId = is_numeric($order->id ?? null) ? (int) $order->id : 0;
        if ($orderId > 0) {
            $found = $this->schedules->findByAnyOrderId($orderId);
            if ($found !== null) {
                return $found;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolvePlanLabel(array $schedule, array $snapshot): string
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        foreach (['plan_label', 'label'] as $key) {
            if (is_scalar($config[$key] ?? null) && trim((string) $config[$key]) !== '') {
                return trim((string) $config[$key]);
            }
        }

        if ($snapshot !== []) {
            return $this->display->planLabel($snapshot);
        }

        return __('Payment plan', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolveProductTitle(array $schedule, array $snapshot, ?object $order): string
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $balanceOrder = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];

        foreach (
            [
            $balanceOrder['source_product_title'] ?? null,
            $snapshot['source_product_title'] ?? null,
            $snapshot['product_title'] ?? null,
            ] as $candidate
        ) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        $items = $order !== null && isset($order->order_items) && is_iterable($order->order_items)
            ? $order->order_items
            : [];

        // An order may also hold fees and other products, in any order: the plan's own product goes first.
        $productId = is_numeric($schedule['product_id'] ?? null) ? (int) $schedule['product_id'] : 0;
        $fallback = '';
        foreach ($items as $item) {
            $title = $this->itemTitle($item);
            $itemProductId = is_object($item) ? ($item->post_id ?? 0) : (is_array($item) ? ($item['post_id'] ?? 0) : 0);
            if ($title !== '' && $productId > 0 && is_numeric($itemProductId) && (int) $itemProductId === $productId) {
                return $title;
            }
            $fallback = $fallback !== '' ? $fallback : $title;
        }

        return $fallback;
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolveOrderRef(array $schedule, array $snapshot, ?object $order): string
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $balanceOrder = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];

        $candidates = [
            $balanceOrder['source_order_invoice_no'] ?? null,
            $snapshot['source_order_invoice_no'] ?? null,
            $order !== null ? ($order->invoice_no ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                $ref = trim((string) $candidate);

                return str_starts_with($ref, '#') ? $ref : '#' . $ref;
            }
        }

        $depositOrderId = is_numeric($schedule['deposit_order_id'] ?? null)
            ? (int) $schedule['deposit_order_id']
            : ($order !== null && is_numeric($order->id ?? null) ? (int) $order->id : 0);

        return $depositOrderId > 0 ? '#' . $depositOrderId : '';
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolveMinorMoney(array $schedule, array $snapshot, string $key, ?object $order): string
    {
        $amount = null;
        if (array_key_exists($key, $schedule) && is_numeric($schedule[$key])) {
            $amount = (int) $schedule[$key];
        } elseif (array_key_exists($key, $snapshot) && is_numeric($snapshot[$key])) {
            $amount = (int) $snapshot[$key];
        }

        if ($amount === null) {
            return '';
        }

        return $this->money->formatMinor($amount, $this->resolveCurrency($schedule, $snapshot, $order));
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolveDueDate(array $schedule, array $snapshot): string
    {
        $local = $this->firstNonEmptyString([
            $schedule['due_at_local'] ?? null,
            $snapshot['due_at_local'] ?? null,
        ]);
        $timezone = $this->firstNonEmptyString([
            $schedule['due_timezone'] ?? null,
            $snapshot['due_timezone'] ?? null,
        ]);

        if ($local !== '') {
            return $this->display->formatDueDate($local, $timezone);
        }

        $gmt = $this->firstNonEmptyString([
            $schedule['due_at_gmt'] ?? null,
            $snapshot['due_at_gmt'] ?? null,
        ]);

        return $gmt !== ''
            ? $this->display->formatUtcDate($gmt, $timezone !== '' ? $timezone : 'UTC')
            : '';
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolveStatus(array $schedule, array $snapshot): string
    {
        $status = $this->firstNonEmptyString([
            $schedule['status'] ?? null,
            $snapshot['status'] ?? null,
        ]);

        return $this->display->statusLabel($status !== '' ? $status : 'pending');
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolveCollectionMethod(array $schedule, array $snapshot): string
    {
        $mode = $this->firstNonEmptyString([
            $schedule['collection_mode'] ?? null,
            $snapshot['collection_mode'] ?? null,
        ]);
        $engine = $this->firstNonEmptyString([
            $schedule['collection_engine'] ?? null,
            $snapshot['collection_engine'] ?? null,
        ]);

        return $this->display->collectionLabel($mode, $engine);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function resolvePayUrl(array $schedule): string
    {
        if ($schedule === []) {
            return '';
        }

        $status = is_scalar($schedule['status'] ?? null) ? strtolower(trim((string) $schedule['status'])) : '';
        if (in_array($status, ['paid', 'canceled', 'expired'], true)) {
            return '';
        }

        $engine = is_scalar($schedule['collection_engine'] ?? null) ? strtolower(trim((string) $schedule['collection_engine'])) : '';
        if ($engine === 'fluentcart_subscription') {
            return '';
        }

        $balanceOrderId = is_numeric($schedule['balance_order_id'] ?? null) ? (int) $schedule['balance_order_id'] : 0;
        if ($balanceOrderId > 0 && class_exists('\\FluentCart\\App\\Models\\Order')) {
            $balanceOrder = \FluentCart\App\Models\Order::find($balanceOrderId);
            if (is_object($balanceOrder) && strtolower(trim((string) ($balanceOrder->payment_status ?? ''))) === 'paid') {
                return '';
            }
        }

        if ($this->links instanceof BalanceOrderLinkService) {
            return $this->links->withGuestToken($this->links->paymentLink($schedule), $schedule);
        }

        if ($balanceOrderId <= 0 || ! class_exists('\\FluentCart\\App\\Models\\Order')) {
            return '';
        }

        $balanceOrder = \FluentCart\App\Models\Order::find($balanceOrderId);
        if (! is_object($balanceOrder) || ! is_scalar($balanceOrder->uuid ?? null)) {
            return '';
        }

        $uuid = trim((string) $balanceOrder->uuid);

        return $uuid !== '' ? PaymentHelper::getCustomPaymentLink($uuid) : '';
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolveScheduleSummary(array $schedule, array $snapshot, ?object $order): string
    {
        $balance = $this->resolveMinorMoney($schedule, $snapshot, 'balance_amount', $order);
        $dueDate = $this->resolveDueDate($schedule, $snapshot);

        if ($balance !== '' && $dueDate !== '') {
            return sprintf(
                /* translators: 1: formatted remaining balance, 2: localized due date. */
                __('%1$s due %2$s', Constants::TEXT_DOMAIN),
                $balance,
                $dueDate,
            );
        }

        return $balance !== '' ? $balance : $dueDate;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function resolveRecipientEmail(array $context): string
    {
        if (is_scalar($context['to'] ?? null)) {
            $to = trim((string) $context['to']);
            if ($to !== '' && is_email($to)) {
                return $to;
            }
        }

        $customer = $context['customer'] ?? null;
        if (is_object($customer) && is_scalar($customer->email ?? null)) {
            $email = trim((string) $customer->email);
            if ($email !== '' && is_email($email)) {
                return $email;
            }
        }

        $order = $context['order'] ?? null;
        if (is_object($order) && is_object($order->customer ?? null) && is_scalar($order->customer->email ?? null)) {
            $email = trim((string) $order->customer->email);
            if ($email !== '' && is_email($email)) {
                return $email;
            }
        }

        $schedule = is_array($context['schedule'] ?? null) ? $context['schedule'] : [];
        $userId = is_numeric($schedule['user_id'] ?? null) ? (int) $schedule['user_id'] : 0;
        if ($userId > 0 && function_exists('get_userdata')) {
            $user = get_userdata($userId);
            if (is_object($user) && is_scalar($user->user_email ?? null)) {
                $email = trim((string) $user->user_email);
                if ($email !== '' && is_email($email)) {
                    return $email;
                }
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     */
    private function resolveCurrency(array $schedule, array $snapshot, ?object $order): string
    {
        $currency = $this->firstNonEmptyString([
            $schedule['currency'] ?? null,
            $snapshot['currency'] ?? null,
            $order !== null ? ($order->currency ?? null) : null,
        ]);

        return $currency !== '' ? strtoupper($currency) : 'EUR';
    }

    private function itemTitle(mixed $item): string
    {
        if (is_object($item)) {
            foreach (['post_title', 'title'] as $prop) {
                if (isset($item->{$prop}) && is_scalar($item->{$prop}) && trim((string) $item->{$prop}) !== '') {
                    return trim((string) $item->{$prop});
                }
            }
        }

        if (is_array($item)) {
            foreach (['post_title', 'title'] as $key) {
                if (is_scalar($item[$key] ?? null) && trim((string) $item[$key]) !== '') {
                    return trim((string) $item[$key]);
                }
            }
        }

        return '';
    }

    /**
     * @param list<mixed> $candidates
     */
    private function firstNonEmptyString(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        return '';
    }
}
