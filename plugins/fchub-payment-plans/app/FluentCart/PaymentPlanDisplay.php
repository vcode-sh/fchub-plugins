<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;

final class PaymentPlanDisplay
{
    public function __construct(
        private readonly MoneyFormatter $money = new MoneyFormatter(),
    ) {
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function checkoutSummaryHtml(array $snapshot): string
    {
        if (! $this->isPaymentPlanSnapshot($snapshot)) {
            return '';
        }

        $balanceAmount = $this->amountMinor($snapshot['balance_amount'] ?? 0);
        $currency = $this->currency($snapshot['currency'] ?? '');
        $projectionMode = $this->stringValue($snapshot['projection_mode'] ?? '');
        $planLabel = $this->planLabel($snapshot);

        if ($balanceAmount <= 0 || $projectionMode === 'full_payment') {
            return '<li class="fchub-payment-plan-summary fchub-payment-plan-summary--paid">'
                . '<span class="fct_summary_label">' . esc_html($planLabel) . '</span>'
                . '<span class="fct_summary_value">' . esc_html__('No upcoming payment', Constants::TEXT_DOMAIN) . '</span>'
                . '</li>';
        }

        $due = $this->formatDueDate(
            $this->stringValue($snapshot['due_at_local'] ?? ''),
            $this->stringValue($snapshot['due_timezone'] ?? ''),
        );

        $customPlanLabel = $this->customPlanLabel($snapshot);
        $label = '';
        if ($customPlanLabel !== '') {
            $label .= '<small class="fchub-payment-plan-summary__plan">'
                . esc_html($customPlanLabel)
                . '</small>';
        }
        $label .= '<span class="fchub-payment-plan-summary__label">'
            . esc_html($this->remainingBalanceLabel())
            . '</span>';
        if ($due !== '') {
            $label .= '<small class="fchub-payment-plan-summary__due">'
                . esc_html(sprintf(
                    /* translators: %s: scheduled payment due date. */
                    __('Due %s', Constants::TEXT_DOMAIN),
                    $due,
                ))
                . '</small>';
        }

        return '<li class="fchub-payment-plan-summary" data-fchub-payment-plan-checkout-summary>'
            . '<span class="fct_summary_label">'
            . $label
            . '</span>'
            . '<span class="fct_summary_value">'
            . esc_html($this->formatAmount($balanceAmount, $currency))
            . '</span>'
            . '</li>';
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function isPaymentPlanSnapshot(array $snapshot): bool
    {
        return $snapshot !== []
            && (
                array_key_exists('balance_amount', $snapshot)
                || array_key_exists('deposit_amount', $snapshot)
                || array_key_exists('projection_mode', $snapshot)
            );
    }

    public function formatAmount(int $minorAmount, string $currency): string
    {
        return $this->money->formatMinor($minorAmount, $this->currency($currency));
    }

    public function formatDueDate(string $dueAtLocal, string $timezone): string
    {
        $dueAtLocal = trim($dueAtLocal);
        $timezone = trim($timezone);

        if ($dueAtLocal === '') {
            return '';
        }

        try {
            $tz = new \DateTimeZone($timezone !== '' ? $timezone : 'UTC');
            $date = new \DateTimeImmutable($dueAtLocal, $tz);

            $formatted = $this->formatDateTime($date, $tz);
        } catch (\Throwable) {
            $formatted = $dueAtLocal;
        }

        return trim($formatted);
    }

    public function formatUtcDate(string $gmtDate, string $timezone): string
    {
        $gmtDate = trim($gmtDate);
        $timezone = trim($timezone);

        if ($gmtDate === '') {
            return '';
        }

        try {
            $tz = new \DateTimeZone($timezone !== '' ? $timezone : 'UTC');
            $date = (new \DateTimeImmutable($gmtDate, new \DateTimeZone('UTC')))->setTimezone($tz);

            $formatted = $this->formatDateTime($date, $tz);
        } catch (\Throwable) {
            $formatted = $gmtDate;
        }

        return trim($formatted);
    }

    private function formatDateTime(\DateTimeImmutable $date, \DateTimeZone $tz): string
    {
        if (function_exists('wp_date')) {
            $rawFormat = function_exists('get_option') ? get_option('date_format') : '';
            $format = is_string($rawFormat) && trim($rawFormat) !== '' ? trim($rawFormat) : 'M j, Y';
            $localized = (new \ReflectionFunction('wp_date'))->invoke($format, $date->getTimestamp(), $tz);
            if (is_string($localized) && trim($localized) !== '') {
                return $localized;
            }
        }

        return $date->format('M j, Y');
    }

    public function statusLabel(string $status): string
    {
        return match ($status) {
            'paid' => $this->balancePaidLabel(),
            'manual_required' => $this->balanceReadyLabel(),
            'auto_scheduled' => __('Automatic payment scheduled', Constants::TEXT_DOMAIN),
            'due' => __('Due now', Constants::TEXT_DOMAIN),
            'overdue' => __('Overdue', Constants::TEXT_DOMAIN),
            'retry_scheduled' => __('Retry scheduled', Constants::TEXT_DOMAIN),
            'failed' => __('Failed', Constants::TEXT_DOMAIN),
            'canceled' => __('Canceled', Constants::TEXT_DOMAIN),
            'expired' => __('Expired', Constants::TEXT_DOMAIN),
            'processing' => __('Processing', Constants::TEXT_DOMAIN),
            default => __('Scheduled', Constants::TEXT_DOMAIN),
        };
    }

    public function roleLabel(string $role): string
    {
        return match ($role) {
            'deposit' => __('Deposit order', Constants::TEXT_DOMAIN),
            'balance' => $this->remainingBalanceLabel(),
            'renewal_balance' => __('Automatic balance payment', Constants::TEXT_DOMAIN),
            default => __('Payment plan', Constants::TEXT_DOMAIN),
        };
    }

    public function remainingBalanceLabel(): string
    {
        return __('Remaining balance', Constants::TEXT_DOMAIN);
    }

    public function balanceScheduledLabel(): string
    {
        return __('Remaining balance scheduled', Constants::TEXT_DOMAIN);
    }

    public function balanceReadyLabel(): string
    {
        return __('Ready to pay', Constants::TEXT_DOMAIN);
    }

    public function balancePaidLabel(): string
    {
        return __('Balance paid', Constants::TEXT_DOMAIN);
    }

    public function payRemainingBalanceLabel(): string
    {
        return __('Pay remaining balance', Constants::TEXT_DOMAIN);
    }

    public function availableOnLabel(string $availableOn): string
    {
        return $availableOn !== ''
            ? sprintf(
                /* translators: %s: balance payment availability date. */
                __('Available on %s', Constants::TEXT_DOMAIN),
                $availableOn,
            )
            : __('Available later', Constants::TEXT_DOMAIN);
    }

    public function fromOrderLabel(string $reference): string
    {
        $reference = trim($reference);
        if ($reference === '') {
            return '';
        }

        if (str_starts_with($reference, 'Order #')) {
            return sprintf(
                /* translators: %s: source order fallback reference. */
                __('From %s', Constants::TEXT_DOMAIN),
                $reference,
            );
        }

        return sprintf(
            /* translators: %s: source order reference. */
            __('From order %s', Constants::TEXT_DOMAIN),
            $reference,
        );
    }

    public function collectionLabel(string $mode, string $engine): string
    {
        if ($mode === '' && $engine === '') {
            return __('Not scheduled', Constants::TEXT_DOMAIN);
        }

        if ($mode === 'manual_only' || $engine === 'native_payment_link') {
            return __('Manual payment link', Constants::TEXT_DOMAIN);
        }

        if (
            $mode === 'prefer_auto'
            || $mode === 'require_auto'
            || in_array($engine, ['fluentcart_subscription', 'native_subscription'], true)
        ) {
            return __('Automatic collection', Constants::TEXT_DOMAIN);
        }

        return __('Scheduled collection', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function planLabel(array $snapshot): string
    {
        $custom = $this->customPlanLabel($snapshot);

        return $custom !== '' ? $custom : __('Payment plan', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function customPlanLabel(array $snapshot): string
    {
        $topLevel = $this->stringValue($snapshot['plan_label'] ?? '');
        if ($topLevel !== '') {
            return $topLevel;
        }

        $profile = is_array($snapshot['product_profile'] ?? null) ? $snapshot['product_profile'] : [];

        return $this->stringValue($profile['plan_label'] ?? '');
    }

    public function amountMinor(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    public function currency(mixed $currency): string
    {
        $currency = strtoupper($this->stringValue($currency));

        return $currency !== '' ? $currency : 'EUR';
    }

    public function stringValue(mixed $value): string
    {
        return $value === null || is_scalar($value) ? trim((string) $value) : '';
    }
}
