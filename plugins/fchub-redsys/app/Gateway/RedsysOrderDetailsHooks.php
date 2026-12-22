<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;

final class RedsysOrderDetailsHooks
{
    private readonly RedsysGatewayInsightsBuilder $insightsBuilder;

    public function __construct(?RedsysGatewayInsightsBuilder $insightsBuilder = null)
    {
        $this->insightsBuilder = $insightsBuilder ?? new RedsysGatewayInsightsBuilder();
    }

    /**
     * @param array<string, mixed> $orderData
     * @return array<string, mixed>
     */
    public function extendAdminOrder(array $orderData): array
    {
        if (($orderData['payment_method'] ?? '') !== Constants::GATEWAY_SLUG) {
            return $orderData;
        }

        $order = $this->findOrder((int) ($orderData['id'] ?? 0));
        if (!$order) {
            return $orderData;
        }

        $insights = $this->insightsBuilder->buildForOrder($order, $this->resolvePrimaryTransaction($order));
        $orderData['redsys'] = $insights;

        return $orderData;
    }

    /**
     * @param array<int, array<string, string>> $widgets
     * @param object|array<string, mixed>|null $orderOrData
     * @return array<int, array<string, string>>
     */
    public function extendAdminWidgets(array $widgets, object|array|null $orderOrData = null): array
    {
        $order = $this->resolveWidgetOrder($orderOrData);
        if (!is_object($order) || ObjectAccess::getString($order, 'payment_method') !== Constants::GATEWAY_SLUG) {
            return $widgets;
        }

        $transaction = $this->resolvePrimaryTransaction($order);
        $insights = $this->insightsBuilder->buildForOrder($order, $transaction);

        $widgets[] = [
            'title' => 'Redsys',
            'subtitle' => 'Gateway context and readiness',
            'type' => 'html',
            'content' => $this->renderAdminWidget($insights),
        ];

        return $widgets;
    }

    /**
     * @param object|array<string, mixed>|null $orderOrData
     */
    private function resolveWidgetOrder(object|array|null $orderOrData): ?object
    {
        if (is_object($orderOrData)) {
            return $orderOrData;
        }

        if (!is_array($orderOrData)) {
            return null;
        }

        $order = $orderOrData['order'] ?? null;
        if (is_object($order)) {
            return $order;
        }

        $orderId = (int) ($orderOrData['order_id'] ?? 0);

        return $orderId > 0 ? $this->findOrder($orderId) : null;
    }

    /**
     * @param array<string, mixed> $orderData
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function extendCustomerOrder(array $orderData, array $args = []): array
    {
        $order = $args['order'] ?? null;

        if (!is_object($order) || (($order->payment_method ?? '') !== Constants::GATEWAY_SLUG)) {
            return $orderData;
        }

        $insights = $this->insightsBuilder->buildForOrder($order, $this->resolvePrimaryTransaction($order));
        $orderData['redsys'] = $this->buildCustomerSummary($insights);

        return $orderData;
    }

    /**
     * @param array<string, string> $sectionParts
     * @param array<string, mixed> $args
     * @return array<string, string>
     */
    public function extendCustomerSections(array $sectionParts, array $args = []): array
    {
        $order = $args['order'] ?? null;

        if (!is_object($order) || (($order->payment_method ?? '') !== Constants::GATEWAY_SLUG)) {
            return $sectionParts;
        }

        $insights = $this->insightsBuilder->buildForOrder($order, $this->resolvePrimaryTransaction($order));
        $customerSummary = $this->buildCustomerSummary($insights);
        $section = $this->renderCustomerSection($customerSummary);

        if ($section === '') {
            return $sectionParts;
        }

        $sectionParts['after_transactions'] = ($sectionParts['after_transactions'] ?? '') . $section;

        return $sectionParts;
    }

    private function findOrder(int $orderId): ?Order
    {
        if ($orderId <= 0) {
            return null;
        }

        $order = Order::query()->where('id', $orderId)->first();

        return $order instanceof Order ? $order : null;
    }

    private function resolvePrimaryTransaction(object $order): ?OrderTransaction
    {
        $orderId = ObjectAccess::getInt($order, 'id');
        if ($orderId <= 0) {
            return null;
        }

        $transactions = OrderTransaction::query()
            ->where('order_id', $orderId)
            ->where('payment_method', Constants::GATEWAY_SLUG)
            ->orderBy('id', 'DESC')
            ->get();

        $fallback = null;
        $latestCharge = null;
        foreach ($transactions as $transaction) {
            if (!$transaction instanceof OrderTransaction) {
                continue;
            }

            if ($fallback === null) {
                $fallback = $transaction;
            }

            if (ObjectAccess::getString($transaction, 'transaction_type', 'charge') === 'charge') {
                if ($latestCharge === null) {
                    $latestCharge = $transaction;
                }

                if (ObjectAccess::getString($transaction, 'status') === Status::TRANSACTION_SUCCEEDED) {
                    return $transaction;
                }
            }
        }

        return $latestCharge ?? $fallback;
    }

    /**
     * @param array<string, mixed> $insights
     * @return array<string, mixed>
     */
    private function buildCustomerSummary(array $insights): array
    {
        $operation = is_array($insights['operation'] ?? null) ? $insights['operation'] : [];
        $subscription = is_array($insights['subscription'] ?? null) ? $insights['subscription'] : [];

        return [
            'payment_label' => 'Redsys',
            'card_display' => $operation['card_display'] ?? '',
            'processed_pay_method' => $operation['processed_pay_method'] ?? '',
            'response_code' => $operation['response_code'] ?? '',
            'response_explanation' => $operation['response_explanation'] ?? '',
            'secure_payment_label' => $operation['secure_payment_label'] ?? '',
            'notification_received_at' => $operation['notification_received_at'] ?? '',
            'stored_credential_available' => (bool) ($subscription['stored_credential_available'] ?? false),
            'mit_reference_ready' => (bool) ($subscription['mit_reference_ready'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $insights
     */
    private function renderAdminWidget(array $insights): string
    {
        $operation = is_array($insights['operation'] ?? null) ? $insights['operation'] : [];
        $refund = is_array($insights['refund'] ?? null) ? $insights['refund'] : [];
        $subscription = is_array($insights['subscription'] ?? null) ? $insights['subscription'] : [];

        $paymentMode = trim((string) ($operation['payment_mode'] ?? ''));
        $formattedMode = $paymentMode !== '' ? ucfirst(strtolower($paymentMode)) : 'Not recorded yet.';

        $rows = [
            ['Order reference', $operation['order_reference'] ?? 'Not recorded yet.'],
            ['Store mode', $formattedMode],
            ['Merchant / terminal', $this->joinParts([
                $operation['merchant_code'] ?? '',
                $operation['terminal'] ?? '',
            ], ' / ') ?: 'Not recorded yet.'],
            ['Authorisation captured', ($operation['authorisation_code_available'] ?? false) ? 'Yes' : 'No'],
            ['Response code', $operation['response_code'] ?? 'Not recorded yet.'],
            ['Response meaning', $operation['response_explanation'] ?? 'Not recorded yet.'],
            ['Processed payment method', $operation['processed_pay_method'] ?? 'Not recorded yet.'],
            ['Gateway time', $this->joinParts([
                $operation['gateway_date'] ?? '',
                $operation['gateway_time'] ?? '',
            ], ' ') ?: 'Not recorded yet.'],
            ['Card summary', $operation['card_display'] ?? 'Not recorded yet.'],
            ['Secure payment', $operation['secure_payment_label'] ?? 'Not recorded yet.'],
            ['Refund readiness', ($refund['ready'] ?? false) ? 'Ready' : 'Blocked'],
            ['Refund match strategy', $this->formatRefundMatchStrategy((string) ($refund['match_strategy'] ?? ''))],
            ['Refund block reason', $refund['block_reason'] ?? ''],
        ];

        $hasSubscriptionContext = ($subscription['intent_present'] ?? false)
            || ($subscription['stored_credential_available'] ?? false);

        if ($hasSubscriptionContext) {
            $rows[] = ['Subscription intent', ($subscription['intent_present'] ?? false) ? 'Present' : 'Not present'];
            $rows[] = ['Stored credential', ($subscription['stored_credential_available'] ?? false) ? 'Stored' : 'Not stored'];
            $rows[] = ['MIT readiness', ($subscription['mit_reference_ready'] ?? false) ? 'Reference ready' : 'Reference missing'];
        }

        $content = '<div class="fchub-redsys-order-widget">';
        foreach ($rows as [$label, $value]) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }

            $content .= '<p style="margin:0 0 8px 0;"><strong>' . esc_html($label) . ':</strong> ' . esc_html($value) . '</p>';
        }
        $content .= '</div>';

        return $content;
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function renderCustomerSection(array $summary): string
    {
        $rows = [
            ['Payment gateway', $summary['payment_label'] ?? ''],
            ['Card', $summary['card_display'] ?? ''],
        ];

        if (trim((string) ($summary['response_code'] ?? '')) !== '') {
            $rows[] = ['Payment status from Redsys', $summary['response_explanation'] ?? ''];
        }

        if (trim((string) ($summary['secure_payment_label'] ?? '')) !== 'No secure-payment flag recorded yet.') {
            $rows[] = ['Secure payment', $summary['secure_payment_label'] ?? ''];
        }

        if ($summary['stored_credential_available'] ?? false) {
            $rows[] = ['Stored payment reference', 'Available for future renewals'];
        }

        $content = '<section class="fchub-redsys-order-summary" style="margin-top:24px;">';
        $content .= '<h4 style="margin:0 0 12px 0;">'
            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
            . esc_html__('Redsys details', Constants::TEXT_DOMAIN)
            . '</h4>';

        $hasRows = false;
        foreach ($rows as [$label, $value]) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }

            $hasRows = true;
            $content .= '<p style="margin:0 0 8px 0;"><strong>' . esc_html($label) . ':</strong> ' . esc_html($value) . '</p>';
        }

        $content .= '</section>';

        return $hasRows ? $content : '';
    }

    private function formatRefundMatchStrategy(string $strategy): string
    {
        return match (trim($strategy)) {
            'order+authorisation+transaction_date' => 'Order reference, authorisation code, and date',
            'order+authorisation' => 'Order reference and authorisation code',
            'order+transaction_date' => 'Order reference and date',
            'order_only' => 'Order reference',
            default => 'Not recorded yet.',
        };
    }

    /**
     * @param array<int, string> $parts
     */
    private function joinParts(array $parts, string $glue): string
    {
        $parts = array_values(array_filter(
            array_map(static fn (string $part): string => trim($part), $parts),
            static fn (string $part): bool => $part !== ''
        ));

        return implode($glue, $parts);
    }
}
