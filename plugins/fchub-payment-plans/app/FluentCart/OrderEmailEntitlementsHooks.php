<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\Payments\PaymentHelper;

/**
 * Renders a payment plan schedule summary box inside FluentCart's native
 * order confirmation and payment receipt emails.
 */
final readonly class OrderEmailEntitlementsHooks
{
    public function __construct(
        private ScheduleRepository $schedules,
        private PaymentPlanSnapshotExtractor $snapshotExtractor = new PaymentPlanSnapshotExtractor(),
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
        private BalanceOrderSchedulePolicy $balancePolicy = new BalanceOrderSchedulePolicy(),
        private ?BalanceOrderLinkService $links = null,
        private Clock $clock = new Clock(),
    ) {
    }

    public function register(): void
    {
        add_action('fluent_cart/email/order_entitlements', [$this, 'render'], 20, 1);
    }

    public function render(mixed $data): void
    {
        $order = is_array($data) ? ($data['order'] ?? null) : null;
        $html = $this->renderHtml($order);

        if ($html !== '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped internally.
            echo $html;
        }
    }

    public function renderHtml(mixed $order): string
    {
        if (! is_object($order)) {
            return '';
        }

        $role = $this->orderMeta->role($order);
        if (in_array($role, [PaymentPlanOrderRole::Balance, PaymentPlanOrderRole::RenewalBalance], true)) {
            return '';
        }

        $details = $this->resolveDetails($order);
        if ($details === null) {
            return '';
        }

        $currency = $this->display->currency($details['currency']);
        $depositFormatted = $this->display->formatAmount($details['deposit_amount'], $currency);
        $balanceFormatted = $this->display->formatAmount($details['balance_amount'], $currency);
        $dueText = $this->display->formatDueDate($details['due_at_local'], $details['due_timezone']);
        if ($dueText === '') {
            $dueText = __('Not scheduled', Constants::TEXT_DOMAIN);
        }
        $collectionText = $this->display->collectionLabel(
            $details['collection_mode'],
            $details['collection_engine'],
        );

        $cta = $this->resolveCta($order, $details['schedule']);

        $rows = '';
        if ($details['deposit_amount'] > 0) {
            $rows .= $this->rowHtml(__('Deposit paid', Constants::TEXT_DOMAIN), $depositFormatted, false);
        }
        $rows .= $this->rowHtml(__('Remaining balance', Constants::TEXT_DOMAIN), $balanceFormatted, true);
        $rows .= $this->rowHtml(__('Due date', Constants::TEXT_DOMAIN), $dueText, false);
        $rows .= $this->rowHtml(__('Collection method', Constants::TEXT_DOMAIN), $collectionText, false);

        $ctaHtml = '';
        if ($cta['url'] !== '') {
            $ctaHtml = '<tr><td colspan="2" style="padding:16px 0 4px 0;">'
                . '<a href="' . esc_url($cta['url']) . '" style="display:inline-block;padding:10px 20px;'
                . 'background-color:#253241;color:#ffffff;font-size:14px;font-weight:600;line-height:20px;'
                . 'text-decoration:none;border-radius:6px;">'
                . esc_html($cta['label'])
                . '</a>'
                . '</td></tr>';
        }

        return '<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"'
            . ' style="margin:20px 0;background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;border-collapse:separate;">'
            . '<tbody><tr><td style="padding:20px 22px;">'
            . '<h3 style="margin:0 0 12px 0;font-size:16px;font-weight:600;line-height:22px;color:#111827;">'
            . esc_html__('Payment Plan Schedule', Constants::TEXT_DOMAIN)
            . '</h3>'
            . '<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"'
            . ' style="border-collapse:collapse;">'
            . '<tbody>'
            . $rows
            . $ctaHtml
            . '</tbody></table>'
            . '</td></tr></tbody></table>';
    }

    /**
     * @return array{
     *     schedule: array<string, mixed>|null,
     *     deposit_amount: int,
     *     balance_amount: int,
     *     currency: string,
     *     due_at_local: string,
     *     due_timezone: string,
     *     collection_mode: string,
     *     collection_engine: string
     * }|null
     */
    private function resolveDetails(object $order): ?array
    {
        $orderId = $this->intProperty($order, 'id');
        $schedule = $orderId > 0 ? $this->schedules->findByDepositOrderId($orderId) : null;

        if (is_array($schedule)) {
            $balanceAmount = $this->display->amountMinor($schedule['balance_amount'] ?? 0);
            if ($balanceAmount <= 0) {
                return null;
            }

            return [
                'schedule' => $schedule,
                'deposit_amount' => $this->display->amountMinor($schedule['deposit_amount'] ?? 0),
                'balance_amount' => $balanceAmount,
                'currency' => $this->display->stringValue($schedule['currency'] ?? $this->property($order, 'currency')),
                'due_at_local' => $this->display->stringValue($schedule['due_at_local'] ?? ''),
                'due_timezone' => $this->display->stringValue($schedule['due_timezone'] ?? ''),
                'collection_mode' => $this->display->stringValue($schedule['collection_mode'] ?? ''),
                'collection_engine' => $this->display->stringValue($schedule['collection_engine'] ?? ''),
            ];
        }

        $snapshot = $this->snapshotExtractor->fromOrder($order);
        if (! $this->display->isPaymentPlanSnapshot($snapshot)) {
            return null;
        }

        $projectionMode = $this->display->stringValue($snapshot['projection_mode'] ?? '');
        $balanceAmount = $this->display->amountMinor($snapshot['balance_amount'] ?? 0);
        if ($projectionMode === 'full_payment' || $balanceAmount <= 0) {
            return null;
        }

        return [
            'schedule' => null,
            'deposit_amount' => $this->display->amountMinor($snapshot['deposit_amount'] ?? $this->property($order, 'total_amount')),
            'balance_amount' => $balanceAmount,
            'currency' => $this->display->stringValue($snapshot['currency'] ?? $this->property($order, 'currency')),
            'due_at_local' => $this->display->stringValue($snapshot['due_at_local'] ?? ''),
            'due_timezone' => $this->display->stringValue($snapshot['due_timezone'] ?? ''),
            'collection_mode' => $this->display->stringValue($snapshot['collection_mode'] ?? ''),
            'collection_engine' => $projectionMode,
        ];
    }

    /**
     * @param array<string, mixed>|null $schedule
     * @return array{label: string, url: string}
     */
    private function resolveCta(object $order, ?array $schedule): array
    {
        if (is_array($schedule)) {
            $status = $this->display->stringValue($schedule['status'] ?? '');
            $isOpen = ! in_array($status, ['paid', 'canceled', 'expired'], true);
            $nowGmt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

            if ($isOpen && $this->balancePolicy->isPayable($schedule, $nowGmt)) {
                $payLink = $this->payableLink($schedule);
                if ($payLink !== '') {
                    return [
                        'label' => $this->display->payRemainingBalanceLabel(),
                        'url' => $payLink,
                    ];
                }
            }
        }

        return [
            'label' => __('View payment plan', Constants::TEXT_DOMAIN),
            'url' => $this->customerPortalUrl($order),
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function payableLink(array $schedule): string
    {
        $balanceOrderId = (int) ($schedule['balance_order_id'] ?? 0);
        if ($balanceOrderId <= 0 || ! class_exists(Order::class)) {
            return '';
        }

        $balanceOrder = Order::find($balanceOrderId);
        if (! $balanceOrder instanceof Order || (string) $balanceOrder->payment_status === 'paid') {
            return '';
        }

        $url = PaymentHelper::getCustomPaymentLink((string) $balanceOrder->uuid);

        return $this->links instanceof BalanceOrderLinkService ? $this->links->withGuestToken($url, $schedule) : $url;
    }

    private function customerPortalUrl(object $order): string
    {
        $urlClass = '\\FluentCart\\App\\Services\\URL';
        if (class_exists($urlClass) && is_callable([$urlClass, 'getCustomerDashboardUrl'])) {
            try {
                $portalUrl = $urlClass::getCustomerDashboardUrl('payment-plans');
                if (is_string($portalUrl) && trim($portalUrl) !== '') {
                    return trim($portalUrl);
                }
            } catch (\Throwable) {
                // Fall back to order view URL below.
            }
        }

        if (method_exists($order, 'getViewUrl')) {
            try {
                $viewUrl = $order->getViewUrl('customer');
                if (is_string($viewUrl) && trim($viewUrl) !== '') {
                    return trim($viewUrl);
                }
            } catch (\Throwable) {
                return '';
            }
        }

        return '';
    }

    private function rowHtml(string $label, string $value, bool $emphasize): string
    {
        $valueWeight = $emphasize ? '700' : '500';

        return '<tr>'
            . '<td style="padding:6px 0;font-size:14px;line-height:20px;color:#4b5563;border-bottom:1px solid #e5e7eb;">'
            . esc_html($label)
            . '</td>'
            . '<td align="right" style="padding:6px 0;font-size:14px;line-height:20px;font-weight:' . $valueWeight
            . ';color:#111827;border-bottom:1px solid #e5e7eb;">'
            . esc_html($value)
            . '</td>'
            . '</tr>';
    }

    private function property(mixed $object, string $property): mixed
    {
        return is_object($object) && isset($object->{$property}) ? $object->{$property} : null;
    }

    private function intProperty(mixed $object, string $property): int
    {
        $value = $this->property($object, $property);

        return is_numeric($value) ? (int) $value : 0;
    }
}
