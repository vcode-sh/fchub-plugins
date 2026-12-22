<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\PurchaseMode;

final class ProductPagePanelRenderer
{
    /**
     * @param array<string, mixed> $preview
     */
    public function render(array $preview, string $previewEndpoint): string
    {
        if (($preview['enabled'] ?? false) !== true) {
            return '';
        }

        $productId = (int) ($preview['product_id'] ?? 0);
        $variationId = (int) ($preview['variation_id'] ?? 0);
        $selectedMode = $this->selectedMode($preview);
        $allowFull = ($preview['allow_full_payment_upfront'] ?? false) === true;
        $forcedFull = ($preview['forced_full_payment'] ?? false) === true;
        $activeVariationEnabled = ($preview['active_variation_enabled'] ?? true) === true;

        if (! $allowFull && ! $forcedFull) {
            $selectedMode = PurchaseMode::PAYMENT_PLAN;
        }

        $planSelected = $selectedMode === PurchaseMode::PAYMENT_PLAN;
        $fullSelected = $selectedMode === PurchaseMode::FULL_PAYMENT;

        $label = $this->stringValue($preview['plan_label'] ?? '');
        $priceLabel = $this->stringValue($preview['price_label'] ?? '');
        $depositLabel = $this->stringValue($preview['deposit_label'] ?? '');
        $balanceLabel = $this->stringValue($preview['balance_label'] ?? '');
        $dueDateLabel = $this->stringValue($preview['due_date_label'] ?? '');
        $disclosure = $this->stringValue($preview['checkout_disclosure'] ?? '');
        $collectionMode = $this->stringValue($preview['collection_mode'] ?? '');
        $projectionMode = $this->stringValue($preview['projection_mode'] ?? '');
        $planSubtitle = $this->planSubtitle($depositLabel, $balanceLabel, $dueDateLabel, $collectionMode, $projectionMode);
        $fullSubtitle = __('One-time payment, no later balance', Constants::TEXT_DOMAIN);
        $paymentChoiceLabel = __('Payment option', Constants::TEXT_DOMAIN);
        $paymentPlanOptionLabel = $this->optionTitle($label);
        $fullPaymentOptionLabel = __('Pay in full', Constants::TEXT_DOMAIN);
        $todayCaption = __('today', Constants::TEXT_DOMAIN);
        $variationMap = $this->serializeVariationMap($preview);
        $hasDisclosure = $disclosure !== '' && ! $forcedFull;
        $disclosureInactive = ! $hasDisclosure || ! $planSelected;

        ob_start();
        ?>
        <div
            class="fchub-payment-plan-product-card"
            data-fchub-payment-plan-product-card
            data-product-id="<?php echo esc_attr((string) $productId); ?>"
            data-variation-id="<?php echo esc_attr((string) $variationId); ?>"
            data-preview-endpoint="<?php echo esc_url($previewEndpoint); ?>"
            data-allow-full="<?php echo $allowFull ? 'yes' : 'no'; ?>"
            data-forced-full="<?php echo $forcedFull ? 'yes' : 'no'; ?>"
            <?php echo $activeVariationEnabled ? '' : ' hidden'; ?>
        >
            <?php if ($variationMap !== '') : ?>
                <script type="application/json" data-fchub-plan-variations><?php echo $variationMap; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON encoded with HEX flags. ?></script>
            <?php endif; ?>

            <div class="fchub-pp-notice" data-fchub-forced-notice<?php echo $forcedFull ? '' : ' hidden'; ?>>
                <span class="fchub-pp-notice__dot" aria-hidden="true"></span>
                <span data-fchub-forced-text>
                    <?php
                    echo esc_html(sprintf(
                        /* translators: %s: full price label. */
                        __('Full payment required today (%s) — the balance due date has passed.', Constants::TEXT_DOMAIN),
                        $priceLabel,
                    ));
                    ?>
                </span>
            </div>

            <fieldset
                class="fchub-pp-choices"
                data-fchub-choices-group
                <?php echo (! $forcedFull && $allowFull) ? '' : ' hidden'; ?>
            >
                <legend class="screen-reader-text"><?php echo esc_html($paymentChoiceLabel); ?></legend>

                <label
                    class="fchub-pp-option<?php echo $planSelected ? ' is-selected' : ''; ?>"
                    data-fchub-mode-option
                    data-mode="<?php echo esc_attr(PurchaseMode::PAYMENT_PLAN); ?>"
                >
                    <input
                        class="fchub-pp-option__input"
                        type="radio"
                        name="fchub-payment-plan-mode-<?php echo esc_attr((string) $productId); ?>"
                        value="<?php echo esc_attr(PurchaseMode::PAYMENT_PLAN); ?>"
                        <?php checked($planSelected); ?>
                    />
                    <span class="fchub-pp-option__radio" aria-hidden="true"></span>
                    <span class="fchub-pp-option__body">
                        <span class="fchub-pp-option__title" data-fchub-plan-title><?php echo esc_html($paymentPlanOptionLabel); ?></span>
                        <span class="fchub-pp-option__sub" data-fchub-plan-sub><?php echo esc_html($planSubtitle); ?></span>
                    </span>
                    <span class="fchub-pp-option__amount">
                        <strong data-fchub-deposit-amount><?php echo esc_html($depositLabel); ?></strong>
                        <small><?php echo esc_html($todayCaption); ?></small>
                    </span>
                </label>

                <label
                    class="fchub-pp-option<?php echo $fullSelected ? ' is-selected' : ''; ?>"
                    data-fchub-mode-option
                    data-mode="<?php echo esc_attr(PurchaseMode::FULL_PAYMENT); ?>"
                >
                    <input
                        class="fchub-pp-option__input"
                        type="radio"
                        name="fchub-payment-plan-mode-<?php echo esc_attr((string) $productId); ?>"
                        value="<?php echo esc_attr(PurchaseMode::FULL_PAYMENT); ?>"
                        <?php checked($fullSelected); ?>
                    />
                    <span class="fchub-pp-option__radio" aria-hidden="true"></span>
                    <span class="fchub-pp-option__body">
                        <span class="fchub-pp-option__title"><?php echo esc_html($fullPaymentOptionLabel); ?></span>
                        <span class="fchub-pp-option__sub"><?php echo esc_html($fullSubtitle); ?></span>
                    </span>
                    <span class="fchub-pp-option__amount">
                        <strong data-fchub-full-amount><?php echo esc_html($priceLabel); ?></strong>
                    </span>
                </label>
            </fieldset>

            <div
                class="fchub-pp-solo"
                data-fchub-solo-summary
                <?php echo (! $forcedFull && ! $allowFull) ? '' : ' hidden'; ?>
            >
                <div class="fchub-pp-solo__main">
                    <span class="fchub-pp-solo__title" data-fchub-solo-title><?php echo esc_html($paymentPlanOptionLabel); ?></span>
                    <span class="fchub-pp-solo__sub" data-fchub-solo-sub><?php echo esc_html($planSubtitle); ?></span>
                </div>
                <span class="fchub-pp-option__amount">
                    <strong data-fchub-solo-deposit><?php echo esc_html($depositLabel); ?></strong>
                    <small><?php echo esc_html($todayCaption); ?></small>
                </span>
            </div>

            <p
                class="fchub-pp-disclosure<?php echo $disclosureInactive ? ' is-inactive' : ''; ?>"
                data-fchub-disclosure
                <?php echo $hasDisclosure ? '' : ' hidden'; ?>
                <?php echo $disclosureInactive ? ' aria-hidden="true"' : ''; ?>
            ><?php echo esc_html($disclosure); ?></p>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    private function optionTitle(string $label): string
    {
        $normalized = strtolower(trim($label));
        $defaultLabel = strtolower(__('Payment plan', Constants::TEXT_DOMAIN));

        if (
            $normalized === ''
            || $normalized === 'deposit + balance'
            || $normalized === 'payment plan'
            || $normalized === $defaultLabel
        ) {
            return __('Pay with deposit', Constants::TEXT_DOMAIN);
        }

        return $label;
    }

    private function planSubtitle(
        string $depositLabel,
        string $balanceLabel,
        string $dueDateLabel,
        string $collectionMode = '',
        string $projectionMode = '',
    ): string {
        if ($balanceLabel !== '' && $dueDateLabel !== '') {
            $base = sprintf(
                /* translators: 1: remaining balance amount, 2: due date. */
                __('%1$s remaining due %2$s', Constants::TEXT_DOMAIN),
                $balanceLabel,
                $dueDateLabel,
            );
        } elseif ($balanceLabel !== '') {
            $base = sprintf(
                /* translators: %s: remaining balance amount. */
                __('%s remaining due later', Constants::TEXT_DOMAIN),
                $balanceLabel,
            );
        } else {
            $base = sprintf(
                /* translators: %s: deposit amount. */
                __('%s due today', Constants::TEXT_DOMAIN),
                $depositLabel,
            );
        }

        $collectionNote = $this->collectionNote($collectionMode, $projectionMode);

        return $collectionNote !== '' ? $base . ' · ' . $collectionNote : $base;
    }

    private function collectionNote(string $collectionMode, string $projectionMode): string
    {
        if ($collectionMode === 'require_auto' || $projectionMode === 'native_subscription') {
            return __('Charged automatically', Constants::TEXT_DOMAIN);
        }

        if ($collectionMode === 'prefer_auto') {
            return __('Auto-charged when supported', Constants::TEXT_DOMAIN);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $preview
     */
    private function serializeVariationMap(array $preview): string
    {
        $variations = is_array($preview['variations'] ?? null) ? $preview['variations'] : [];
        if ($variations === []) {
            $variationId = (int) ($preview['variation_id'] ?? 0);
            if ($variationId > 0) {
                $variations[(string) $variationId] = $preview;
            }
        }

        if ($variations === []) {
            return '';
        }

        $compact = [];
        foreach ($variations as $vid => $entry) {
            if (! is_array($entry) || ($entry['enabled'] ?? false) !== true) {
                continue;
            }

            $label = $this->stringValue($entry['plan_label'] ?? '');
            $depositLabel = $this->stringValue($entry['deposit_label'] ?? '');
            $balanceLabel = $this->stringValue($entry['balance_label'] ?? '');
            $dueDateLabel = $this->stringValue($entry['due_date_label'] ?? '');
            $priceLabel = $this->stringValue($entry['price_label'] ?? '');
            $collectionMode = $this->stringValue($entry['collection_mode'] ?? '');
            $projectionMode = $this->stringValue($entry['projection_mode'] ?? '');

            $compact[(string) $vid] = [
                'variation_id' => (int) ($entry['variation_id'] ?? $vid),
                'plan_title' => $this->optionTitle($label),
                'plan_subtitle' => $this->planSubtitle($depositLabel, $balanceLabel, $dueDateLabel, $collectionMode, $projectionMode),
                'deposit_label' => $depositLabel,
                'balance_label' => $balanceLabel,
                'price_label' => $priceLabel,
                'due_date_label' => $dueDateLabel,
                'disclosure' => $this->stringValue($entry['checkout_disclosure'] ?? ''),
                'allow_full' => ($entry['allow_full_payment_upfront'] ?? false) === true,
                'forced_full' => ($entry['forced_full_payment'] ?? false) === true,
                'forced_text' => sprintf(
                    /* translators: %s: full price label. */
                    __('Full payment required today (%s) — the balance due date has passed.', Constants::TEXT_DOMAIN),
                    $priceLabel,
                ),
            ];
        }

        if ($compact === []) {
            return '';
        }

        $encoded = wp_json_encode(
            $compact,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE,
        );

        return is_string($encoded) ? $encoded : '';
    }

    /**
     * @param array<string, mixed> $preview
     */
    private function selectedMode(array $preview): string
    {
        $selected = PurchaseMode::normalize($preview['selected_mode'] ?? null);

        if ($selected !== '') {
            return $selected;
        }

        return ($preview['forced_full_payment'] ?? false) === true
            ? PurchaseMode::FULL_PAYMENT
            : PurchaseMode::PAYMENT_PLAN;
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
