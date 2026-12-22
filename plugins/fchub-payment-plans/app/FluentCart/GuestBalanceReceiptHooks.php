<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceOrderIdentity;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;

final readonly class GuestBalanceReceiptHooks
{
    public function __construct(
        private ScheduleRepository $schedules,
        private BalanceOrderLinkService $links,
        private Clock $clock = new Clock(),
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private BalanceOrderSchedulePolicy $policy = new BalanceOrderSchedulePolicy(),
        private BalanceOrderIdentity $identity = new BalanceOrderIdentity(),
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
    ) {
    }

    public function register(): void
    {
        add_action('fluent_cart/receipt/thank_you/after_order_items', [$this, 'render'], 20, 1);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function render(array $config): void
    {
        $order = $config['order'] ?? null;
        if (! is_object($order) || $this->orderMeta->role($order) !== PaymentPlanOrderRole::Deposit) {
            return;
        }

        $schedule = $this->scheduleForOrder($order);
        if (! is_array($schedule)) {
            return;
        }

        $balanceAmount = $this->display->amountMinor($schedule['balance_amount'] ?? 0);
        $status = $this->display->stringValue($schedule['status'] ?? '');
        if ($balanceAmount <= 0 || in_array($status, ['paid', 'canceled', 'expired'], true)) {
            return;
        }

        $currency = $this->display->currency($schedule['currency'] ?? '');
        $amountLabel = $this->display->formatAmount($balanceAmount, $currency);
        $dueDate = $this->dueDateText($schedule);
        $engine = $this->display->stringValue($schedule['collection_engine'] ?? '');
        $isAuto = in_array($engine, ['fluentcart_subscription', 'native_subscription'], true);
        $hasAccount = (int) ($schedule['user_id'] ?? 0) > 0;
        $portalUrl = $hasAccount ? $this->customerPortalUrl() : '';

        if ($isAuto) {
            $this->renderAutoCard($amountLabel, $dueDate, $portalUrl);

            return;
        }

        $hasBalanceOrder = (int) ($schedule['balance_order_id'] ?? 0) > 0;
        $payableNow = $hasBalanceOrder && $this->policy->isPayable($schedule, $this->nowGmt());
        $paymentUrl = $payableNow ? $this->links->withGuestToken($this->links->paymentLink($schedule), $schedule) : '';
        $availableOn = $this->availableOnText($schedule);
        $source = $this->identity->contextFromSchedule($schedule);
        $sourceReference = $this->identity->sourceOrderReference($source);

        $copy = $paymentUrl !== ''
            ? $this->payableNowCopy($amountLabel, $dueDate, $source['product_title'], $sourceReference)
            : $this->scheduledCopy($amountLabel, $availableOn !== '' ? $availableOn : $dueDate, $source['product_title'], $sourceReference);

        echo '<section class="fchub-payment-plan-receipt-card" aria-label="' . esc_attr(
            $this->display->remainingBalanceLabel(),
        ) . '">';
        echo '<div class="fchub-payment-plan-receipt-card__header">';
        echo '<div class="fchub-payment-plan-receipt-card__title-group">';
        echo '<p class="fchub-payment-plan-receipt-card__eyebrow">' . esc_html__('Payment plan', Constants::TEXT_DOMAIN) . '</p>';
        echo '<h3>' . esc_html($this->display->balanceScheduledLabel()) . '</h3>';
        echo '</div>';
        echo '<strong class="fchub-payment-plan-receipt-card__amount">' . esc_html($amountLabel) . '</strong>';
        echo '</div>';
        echo '<p class="fchub-payment-plan-receipt-card__copy">' . esc_html($copy) . '</p>';

        if ($paymentUrl !== '' || $portalUrl !== '') {
            echo '<p class="fchub-payment-plan-receipt-card__actions">';
            if ($paymentUrl !== '') {
                echo '<a class="fchub-payment-plan-account-panel__pay" href="' . esc_url($paymentUrl) . '">'
                    . esc_html($this->display->payRemainingBalanceLabel())
                    . '</a>';
            }
            if ($portalUrl !== '') {
                echo '<a class="fchub-payment-plan-receipt-card__portal-link" href="' . esc_url($portalUrl) . '">'
                    . esc_html__('View payment plans', Constants::TEXT_DOMAIN)
                    . '</a>';
            }
            echo '</p>';
        }

        echo '</section>';
    }

    private function renderAutoCard(string $amountLabel, string $dueDate, string $portalUrl): void
    {
        $copy = $dueDate !== ''
            ? sprintf(
                /* translators: 1: remaining balance amount, 2: scheduled collection date. */
                __('Balance of %1$s will be collected automatically on %2$s.', Constants::TEXT_DOMAIN),
                $amountLabel,
                $dueDate,
            )
            : sprintf(
                /* translators: %s: remaining balance amount. */
                __('Balance of %s will be collected automatically on the scheduled date.', Constants::TEXT_DOMAIN),
                $amountLabel,
            );

        echo '<section class="fchub-payment-plan-receipt-card fchub-payment-plan-receipt-card--auto" aria-label="' . esc_attr(
            $this->display->remainingBalanceLabel(),
        ) . '">';
        echo '<div class="fchub-payment-plan-receipt-card__header">';
        echo '<div class="fchub-payment-plan-receipt-card__title-group">';
        echo '<p class="fchub-payment-plan-receipt-card__eyebrow">' . esc_html__('Payment plan', Constants::TEXT_DOMAIN) . '</p>';
        echo '<h3>' . esc_html($this->display->statusLabel('auto_scheduled')) . '</h3>';
        echo '</div>';
        echo '<strong class="fchub-payment-plan-receipt-card__amount">' . esc_html($amountLabel) . '</strong>';
        echo '</div>';
        echo '<p class="fchub-payment-plan-receipt-card__copy">' . esc_html($copy) . '</p>';

        if ($portalUrl !== '') {
            echo '<p class="fchub-payment-plan-receipt-card__actions">';
            echo '<a class="fchub-payment-plan-receipt-card__portal-link" href="' . esc_url($portalUrl) . '">'
                . esc_html__('View payment plans', Constants::TEXT_DOMAIN)
                . '</a>';
            echo '</p>';
        }

        echo '</section>';
    }

    private function payableNowCopy(
        string $amountLabel,
        string $dueDate,
        string $productTitle,
        string $sourceReference,
    ): string {
        $subject = $this->subjectText($productTitle, $sourceReference);

        if ($subject !== '' && $dueDate !== '') {
            return sprintf(
                /* translators: 1: remaining balance amount, 2: product or order reference, 3: due date. */
                __('The remaining balance of %1$s for %2$s is ready to pay now (due %3$s).', Constants::TEXT_DOMAIN),
                $amountLabel,
                $subject,
                $dueDate,
            );
        }

        if ($subject !== '') {
            return sprintf(
                /* translators: 1: remaining balance amount, 2: product or order reference. */
                __('The remaining balance of %1$s for %2$s is ready to pay now.', Constants::TEXT_DOMAIN),
                $amountLabel,
                $subject,
            );
        }

        if ($dueDate !== '') {
            return sprintf(
                /* translators: 1: remaining balance amount, 2: due date. */
                __('Your remaining balance of %1$s is ready to pay now (due %2$s).', Constants::TEXT_DOMAIN),
                $amountLabel,
                $dueDate,
            );
        }

        return sprintf(
            /* translators: %s: remaining balance amount. */
            __('Your remaining balance of %s is ready to pay now.', Constants::TEXT_DOMAIN),
            $amountLabel,
        );
    }

    private function scheduledCopy(
        string $amountLabel,
        string $availableOn,
        string $productTitle,
        string $sourceReference,
    ): string {
        $subject = $this->subjectText($productTitle, $sourceReference);
        $dateText = $availableOn !== '' ? $availableOn : __('the scheduled date', Constants::TEXT_DOMAIN);

        if ($subject !== '') {
            return sprintf(
                /* translators: 1: remaining balance amount, 2: product or order reference, 3: availability date. */
                __('The remaining balance of %1$s for %2$s is already prepared. It becomes payable on %3$s.', Constants::TEXT_DOMAIN),
                $amountLabel,
                $subject,
                $dateText,
            );
        }

        return sprintf(
            /* translators: 1: remaining balance amount, 2: availability date. */
            __('Your remaining balance of %1$s is already prepared. It becomes payable on %2$s.', Constants::TEXT_DOMAIN),
            $amountLabel,
            $dateText,
        );
    }

    private function subjectText(string $productTitle, string $sourceReference): string
    {
        if ($productTitle !== '' && $sourceReference !== '') {
            return sprintf(
                /* translators: 1: source product title, 2: source order reference. */
                __('%1$s from %2$s', Constants::TEXT_DOMAIN),
                $productTitle,
                $sourceReference,
            );
        }

        return $productTitle !== '' ? $productTitle : $sourceReference;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scheduleForOrder(object $order): ?array
    {
        $scheduleId = $this->orderMeta->scheduleId($order);
        if ($scheduleId > 0) {
            return $this->schedules->find($scheduleId);
        }

        return isset($order->id) ? $this->schedules->findByDepositOrderId((int) $order->id) : null;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function availableOnText(array $schedule): string
    {
        $resolved = $this->policy->resolveForSchedule($schedule);

        return $this->display->formatUtcDate(
            (string) ($resolved['payable_from_gmt'] ?? ''),
            (string) ($schedule['due_timezone'] ?? 'UTC'),
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function dueDateText(array $schedule): string
    {
        $local = $this->display->stringValue($schedule['due_at_local'] ?? '');
        $timezone = $this->display->stringValue($schedule['due_timezone'] ?? '');

        if ($local !== '') {
            return $this->display->formatDueDate($local, $timezone);
        }

        $gmt = $this->display->stringValue($schedule['due_at_gmt'] ?? '');

        return $gmt !== '' ? $this->display->formatUtcDate($gmt, $timezone !== '' ? $timezone : 'UTC') : '';
    }

    private function customerPortalUrl(): string
    {
        $urlClass = '\\FluentCart\\App\\Services\\URL';
        if (! class_exists($urlClass)) {
            return '';
        }

        $getter = [$urlClass, 'getCustomerDashboardUrl'];
        if (! is_callable($getter)) {
            return '';
        }

        $url = $getter('payment-plans');

        return is_string($url) ? trim($url) : '';
    }

    private function nowGmt(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
