<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\Payments\PaymentHelper;

/**
 * Surfaces upcoming payment plan balances on the FluentCart customer portal home
 * and explains payment-plan-backed subscriptions on the subscription detail screen.
 */
final readonly class CustomerDashboardHooks
{
    public function __construct(
        private ScheduleRepository $schedules,
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
        private BalanceOrderSchedulePolicy $balancePolicy = new BalanceOrderSchedulePolicy(),
        private Clock $clock = new Clock(),
    ) {
    }

    public function register(): void
    {
        add_filter('fluent_cart/customer_dashboard_data', [$this, 'appendDashboardCallout'], 20, 2);
        add_filter('fluent_cart/customer/subscription_details_section_parts', [$this, 'appendSubscriptionNote'], 20, 2);
    }

    /**
     * Appends an upcoming/overdue balances callout strictly to `after_orders_table`
     * (never `before_orders_table`, which hides Recent Purchases in FluentCart 2.3.5).
     */
    public function appendDashboardCallout(mixed $data, mixed $context = []): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        $customerId = $this->resolveCustomerId($context);
        $userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        if ($customerId <= 0 && $userId <= 0) {
            return $data;
        }

        $openSchedules = $this->openSchedules($customerId, $userId);
        if ($openSchedules === []) {
            return $data;
        }

        if (function_exists('wp_enqueue_style')) {
            wp_enqueue_style('fchub-payment-plans-frontend');
        }

        $calloutHtml = $this->renderDashboardCallout($openSchedules);
        if ($calloutHtml === '') {
            return $data;
        }

        $sectionsParts = is_array($data['sections_parts'] ?? null) ? $data['sections_parts'] : [];
        $existingAfter = is_scalar($sectionsParts['after_orders_table'] ?? null)
            ? (string) $sectionsParts['after_orders_table']
            : '';

        $sectionsParts['after_orders_table'] = $existingAfter . $calloutHtml;
        $data['sections_parts'] = $sectionsParts;

        return $data;
    }

    /**
     * @param array<string, mixed> $parts
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function appendSubscriptionNote(array $parts, array $context = []): array
    {
        $subscriptionId = $this->extractId($context['subscription'] ?? null);
        if ($subscriptionId <= 0) {
            return $parts;
        }

        $schedule = $this->schedules->findBySubscriptionId($subscriptionId);
        if (! is_array($schedule)) {
            return $parts;
        }

        $noteHtml = $this->renderSubscriptionNote($schedule);
        if ($noteHtml === '') {
            return $parts;
        }

        $existing = is_scalar($parts['end_of_subscription'] ?? null) ? (string) $parts['end_of_subscription'] : '';
        $parts['end_of_subscription'] = $existing . $noteHtml;

        return $parts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openSchedules(int $customerId, int $userId): array
    {
        $all = $this->schedules->findForCustomerOrUser($customerId, $userId, 20);
        $open = [];
        $seenIds = [];

        foreach ($all as $schedule) {
            $id = (int) ($schedule['id'] ?? 0);
            if ($id > 0) {
                if (isset($seenIds[$id])) {
                    continue;
                }
                $seenIds[$id] = true;
            }

            $status = $this->display->stringValue($schedule['status'] ?? '');
            $balanceAmount = $this->display->amountMinor($schedule['balance_amount'] ?? 0);
            if (in_array($status, ['paid', 'canceled', 'expired'], true) || $balanceAmount <= 0) {
                continue;
            }

            $open[] = $schedule;
        }

        return $open;
    }

    /**
     * @param list<array<string, mixed>> $schedules
     */
    private function renderDashboardCallout(array $schedules): string
    {
        $portalUrl = $this->portalTabUrl();
        $nowGmt = $this->nowGmt();
        $itemsHtml = '';

        foreach ($schedules as $schedule) {
            $title = $this->productTitle($schedule);
            $amount = $this->display->formatAmount(
                $this->display->amountMinor($schedule['balance_amount'] ?? 0),
                $this->display->stringValue($schedule['currency'] ?? ''),
            );
            $dueDate = $this->display->formatDueDate(
                $this->display->stringValue($schedule['due_at_local'] ?? ''),
                $this->display->stringValue($schedule['due_timezone'] ?? ''),
            );
            $status = $this->display->stringValue($schedule['status'] ?? '');
            $tone = $this->statusTone($status);
            $statusLabel = $this->statusLabel($schedule, $nowGmt);
            $payUrl = $this->payableLink($schedule, $nowGmt);

            $metaParts = [];
            if ($dueDate !== '') {
                $metaParts[] = sprintf(
                    /* translators: %s: scheduled due date. */
                    __('Due %s', Constants::TEXT_DOMAIN),
                    $dueDate,
                );
            }

            $itemsHtml .= '<li class="fchub-pp-dashboard-callout__item">'
                . '<div class="fchub-pp-dashboard-callout__info">'
                . '<strong class="fchub-pp-dashboard-callout__title">' . esc_html($title) . '</strong>'
                . '<div class="fchub-pp-dashboard-callout__meta">'
                . '<span class="fchub-pp-badge fchub-pp-badge--' . esc_attr($tone) . '">' . esc_html($statusLabel) . '</span>'
                . ($metaParts !== [] ? '<span class="fchub-pp-dashboard-callout__due">' . esc_html(implode(' · ', $metaParts)) . '</span>' : '')
                . '</div>'
                . '</div>'
                . '<div class="fchub-pp-dashboard-callout__right">'
                . '<span class="fchub-pp-dashboard-callout__amount">' . esc_html($amount) . '</span>'
                . ($payUrl !== ''
                    ? '<a class="fchub-pp-pay-btn" href="' . esc_url($payUrl) . '">' . esc_html__('Pay now', Constants::TEXT_DOMAIN) . '</a>'
                    : '')
                . '</div>'
                . '</li>';
        }

        $headerLink = $portalUrl !== ''
            ? '<a class="fchub-pp-link fchub-pp-dashboard-callout__all" href="' . esc_url($portalUrl) . '">'
                . esc_html__('View all payment plans', Constants::TEXT_DOMAIN)
                . '</a>'
            : '';

        return '<section class="fchub-pp-dashboard-callout" aria-label="' . esc_attr(__('Payment plans', Constants::TEXT_DOMAIN)) . '">'
            . '<header class="fchub-pp-dashboard-callout__header">'
            . '<h4 class="fchub-pp-dashboard-callout__heading">' . esc_html__('Upcoming payment plan balances', Constants::TEXT_DOMAIN) . '</h4>'
            . $headerLink
            . '</header>'
            . '<ul class="fchub-pp-dashboard-callout__list">'
            . $itemsHtml
            . '</ul>'
            . '</section>';
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function renderSubscriptionNote(array $schedule): string
    {
        $amount = $this->display->formatAmount(
            $this->display->amountMinor($schedule['balance_amount'] ?? 0),
            $this->display->stringValue($schedule['currency'] ?? ''),
        );
        $dueDate = $this->display->formatDueDate(
            $this->display->stringValue($schedule['due_at_local'] ?? ''),
            $this->display->stringValue($schedule['due_timezone'] ?? ''),
        );
        $status = $this->display->stringValue($schedule['status'] ?? '');
        $portalUrl = $this->portalTabUrl();

        if ($status === 'paid') {
            $body = sprintf(
                /* translators: %s: formatted remaining balance amount. */
                __('This subscription collected the scheduled remaining balance of %s for your payment plan.', Constants::TEXT_DOMAIN),
                '<strong>' . esc_html($amount) . '</strong>',
            );
        } elseif ($dueDate !== '') {
            $body = sprintf(
                /* translators: 1: formatted remaining balance amount, 2: localized due date. */
                __('This subscription collects the scheduled remaining balance of %1$s due on %2$s.', Constants::TEXT_DOMAIN),
                '<strong>' . esc_html($amount) . '</strong>',
                '<strong>' . esc_html($dueDate) . '</strong>',
            );
        } else {
            $body = sprintf(
                /* translators: %s: formatted remaining balance amount. */
                __('This subscription collects the scheduled remaining balance of %s for your payment plan.', Constants::TEXT_DOMAIN),
                '<strong>' . esc_html($amount) . '</strong>',
            );
        }

        $linkHtml = $portalUrl !== ''
            ? ' <a class="fchub-pp-link" href="' . esc_url($portalUrl) . '">' . esc_html__('View payment plans', Constants::TEXT_DOMAIN) . '</a>'
            : '';

        return '<div class="fchub-pp-subscription-note">'
            . '<p class="fchub-pp-subscription-note__title"><strong>' . esc_html__('Payment plan schedule', Constants::TEXT_DOMAIN) . '</strong></p>'
            . '<p class="fchub-pp-subscription-note__body">' . $body . $linkHtml . '</p>'
            . '</div>';
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function statusLabel(array $schedule, string $nowGmt): string
    {
        $status = $this->display->stringValue($schedule['status'] ?? '');
        $engine = $this->display->stringValue($schedule['collection_engine'] ?? '');

        if ($engine === 'native_payment_link' && (int) ($schedule['balance_order_id'] ?? 0) > 0) {
            if ($this->balancePolicy->isPayable($schedule, $nowGmt)) {
                return $status === 'overdue'
                    ? $this->display->statusLabel('overdue')
                    : $this->display->balanceReadyLabel();
            }

            return $this->display->balanceScheduledLabel();
        }

        return $this->display->statusLabel($status);
    }

    private function statusTone(string $status): string
    {
        return match ($status) {
            'paid' => 'success',
            'overdue', 'failed', 'canceled', 'expired' => 'danger',
            'manual_required', 'due', 'retry_scheduled' => 'warning',
            default => 'info',
        };
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function payableLink(array $schedule, string $nowGmt): string
    {
        if (! $this->balancePolicy->isPayable($schedule, $nowGmt)) {
            return '';
        }

        $balanceOrderId = (int) ($schedule['balance_order_id'] ?? 0);
        if ($balanceOrderId <= 0 || ! class_exists(Order::class)) {
            return '';
        }

        $order = Order::find($balanceOrderId);
        if (! $order instanceof Order || (string) $order->payment_status === 'paid') {
            return '';
        }

        return PaymentHelper::getCustomPaymentLink((string) $order->uuid);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function productTitle(array $schedule): string
    {
        $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
        if ($depositOrderId > 0 && class_exists(Order::class)) {
            $order = Order::find($depositOrderId);
            if ($order instanceof Order && is_iterable($order->order_items ?? null)) {
                foreach ($order->order_items as $item) {
                    $title = is_object($item) && is_scalar($item->post_title ?? null)
                        ? trim((string) $item->post_title)
                        : (is_array($item) && is_scalar($item['post_title'] ?? null) ? trim((string) $item['post_title']) : '');
                    if ($title !== '') {
                        return $title;
                    }
                }
            }
        }

        $productId = (int) ($schedule['product_id'] ?? 0);
        if ($productId > 0 && function_exists('get_the_title')) {
            $postTitle = (new \ReflectionFunction('get_the_title'))->invoke($productId);
            if (is_string($postTitle) && trim($postTitle) !== '') {
                return trim($postTitle);
            }
        }

        return __('Payment plan', Constants::TEXT_DOMAIN);
    }

    private function portalTabUrl(): string
    {
        $urlClass = '\\FluentCart\\App\\Services\\URL';
        if (class_exists($urlClass) && is_callable([$urlClass, 'getCustomerDashboardUrl'])) {
            try {
                $url = $urlClass::getCustomerDashboardUrl('payment-plans');
                if (is_string($url) && trim($url) !== '') {
                    return trim($url);
                }
            } catch (\Throwable) {
                return '';
            }
        }

        return '';
    }

    private function resolveCustomerId(mixed $context): int
    {
        if (is_array($context)) {
            $fromContext = $this->extractId($context['customer'] ?? null);
            if ($fromContext > 0) {
                return $fromContext;
            }
        }

        if (class_exists(CustomerResource::class)) {
            try {
                $current = CustomerResource::getCurrentCustomer();

                return $this->extractId($current);
            } catch (\Throwable) {
                return 0;
            }
        }

        return 0;
    }

    private function extractId(mixed $entity): int
    {
        if (is_object($entity) && isset($entity->id) && is_numeric($entity->id)) {
            return (int) $entity->id;
        }

        if (is_array($entity) && isset($entity['id']) && is_numeric($entity['id'])) {
            return (int) $entity['id'];
        }

        return 0;
    }

    private function nowGmt(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
