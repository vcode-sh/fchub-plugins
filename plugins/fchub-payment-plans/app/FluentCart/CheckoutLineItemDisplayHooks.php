<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;

final readonly class CheckoutLineItemDisplayHooks
{
    public function __construct(
        private MoneyFormatter $money,
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
    ) {
    }

    public function register(): void
    {
        add_filter('fluent_cart/trial_info', [$this, 'filterTrialInfo'], 20, 2);
        add_action('fluent_cart/cart/line_item/after_main_title', [$this, 'renderPaymentPlanMeta'], 20, 1);
        add_action('fluent_cart/cart/line_item/after_total', [$this, 'renderDueTodayTotal'], 20, 1);
    }

    public function filterTrialInfo(string $trialInfo, mixed $otherInfo): string
    {
        $otherInfo = is_array($otherInfo) ? $otherInfo : [];

        return $this->isProjectedPaymentPlan($otherInfo) ? '' : $trialInfo;
    }

    /**
     * @param array<string, mixed> $event
     */
    public function renderPaymentPlanMeta(array $event): void
    {
        $item = is_array($event['item'] ?? null) ? $event['item'] : [];
        $snapshot = $this->snapshot($item);

        if ($snapshot === null || ! $this->hasUpcomingBalance($snapshot)) {
            return;
        }

        if (function_exists('wp_enqueue_style')) {
            wp_enqueue_style('fchub-payment-plans-checkout-display');
        }

        $balanceAmount = $this->minorAmount($snapshot['balance_amount'] ?? 0);
        $currency = $this->currency($snapshot);
        $balanceLabel = $this->money->formatMinor($balanceAmount, $currency);
        $customPlanLabel = $this->display->customPlanLabel($snapshot);
        $dueLabel = $this->display->formatDueDate(
            $this->stringValue($snapshot['due_at_local'] ?? ''),
            $this->stringValue($snapshot['due_timezone'] ?? ''),
        );

        echo '<div class="fchub-payment-plan-cart-line-meta" data-fchub-payment-plan-cart-line-meta>';
        if ($customPlanLabel !== '') {
            echo '<span class="fchub-payment-plan-cart-line-meta__plan">' . esc_html($customPlanLabel) . '</span>';
        }
        echo '<span class="fchub-payment-plan-cart-line-meta__label">' . esc_html($this->display->remainingBalanceLabel()) . '</span>';
        echo '<span class="fchub-payment-plan-cart-line-meta__value">' . esc_html($balanceLabel) . '</span>';

        if ($dueLabel !== '') {
            echo '<span class="fchub-payment-plan-cart-line-meta__due">' . esc_html(sprintf(
                /* translators: %s: payment plan balance due date. */
                __('Due %s', Constants::TEXT_DOMAIN),
                $dueLabel,
            )) . '</span>';
        }

        echo '</div>';
    }

    /**
     * @param array<string, mixed> $event
     */
    public function renderDueTodayTotal(array $event): void
    {
        $item = is_array($event['item'] ?? null) ? $event['item'] : [];
        $snapshot = $this->snapshot($item);

        if ($snapshot === null || ! $this->hasUpcomingBalance($snapshot)) {
            return;
        }

        if (function_exists('wp_enqueue_style')) {
            wp_enqueue_style('fchub-payment-plans-checkout-display');
        }

        $depositAmount = $this->minorAmount($snapshot['deposit_amount'] ?? 0);
        $currency = $this->currency($snapshot);

        echo '<span class="fct_line_item_total fchub-payment-plan-line-total" data-fchub-payment-plan-line-total>'
            . esc_html($this->money->formatMinor($depositAmount, $currency))
            . '</span>';
        echo '<span class="fchub-payment-plan-line-total-note">' . esc_html__(
            'Due today',
            Constants::TEXT_DOMAIN,
        ) . '</span>';
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function hasUpcomingBalance(array $snapshot): bool
    {
        return $this->stringValue($snapshot['projection_mode'] ?? '') !== 'full_payment'
            && $this->minorAmount($snapshot['balance_amount'] ?? 0) > 0;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null
     */
    private function snapshot(array $item): ?array
    {
        $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];

        if (! $this->isProjectedPaymentPlan($otherInfo)) {
            return null;
        }

        $snapshot = $otherInfo['fchub_payment_plan'] ?? null;

        return is_array($snapshot) ? $snapshot : null;
    }

    /**
     * @param array<string, mixed> $otherInfo
     */
    private function isProjectedPaymentPlan(array $otherInfo): bool
    {
        return $this->stringValue($otherInfo['fchub_payment_plan_projected'] ?? '') === 'yes'
            && is_array($otherInfo['fchub_payment_plan'] ?? null);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function currency(array $snapshot): string
    {
        return $this->stringValue($snapshot['currency'] ?? '') !== ''
            ? $this->stringValue($snapshot['currency'] ?? '')
            : 'EUR';
    }

    private function minorAmount(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
