<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapability;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityResolver;
use FChubPaymentPlans\Domain\Checkout\CartPlanDetection;
use FChubPaymentPlans\Domain\Checkout\CartPlanDetector;
use FChubPaymentPlans\Domain\Checkout\CartPlanItem;
use FChubPaymentPlans\Domain\Checkout\CartProjection;
use FChubPaymentPlans\Domain\Checkout\CheckoutProjectionMode;
use FChubPaymentPlans\Domain\Checkout\CheckoutQuote;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;

final readonly class CheckoutProjectionHooks
{
    /**
     * @var list<string>
     */
    private const STALE_PROJECTION_OTHER_INFO_KEYS = [
        'trial_days',
        'repeat_interval',
        'times',
        'manage_setup_fee',
        'signup_fee_name',
        'signup_fee',
        'billing_summary',
        'is_price_locked',
        'fchub_payment_plan_projected',
        'fchub_payment_plan',
        'fchub_payment_plan_original_payment_type',
        'fchub_payment_plan_projected_quantity',
    ];
    public function __construct(
        private CartPlanDetector $detector,
        private QuoteCalculator $quoteCalculator,
        private GatewayCapabilityResolver $gatewayCapabilityResolver,
        private CartProjection $cartProjection,
        private Clock $clock,
        private CheckoutRuntimeContext $runtimeContext,
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
    ) {
    }

    public function register(): void
    {
        add_action('fluent_cart/cart/cart_data_items_updated', [$this, 'syncCartItems'], 8, 1);
        add_filter('fluent_cart/checkout/before_patch_checkout_data', [$this, 'patchCheckoutData'], 5, 2);
        add_filter('fluent_cart/checkout/after_patch_checkout_data_fragments', [$this, 'appendDisclosureFragment'], 20, 2);
        add_filter('fluent_cart/checkout/validate_before_process', [$this, 'validateCheckout'], 20, 2);
        add_filter('fluent_cart/coupon/can_use_coupon', [$this, 'filterCanUseCoupon'], 20, 2);
        add_action('fluent_cart/checkout/before_summary_total', [$this, 'renderCheckoutSummary'], 20, 1);
    }

    /**
     * Keep cart_data and checkout_data projected immediately on add/update/load
     * so cart drawer and initial checkout render show deposit pricing without
     * waiting for an AJAX checkout field change.
     *
     * @param array<string, mixed> $event
     */
    public function syncCartItems(array $event): void
    {
        $cart = $event['cart'] ?? null;
        if (! is_object($cart) || ! isset($cart->cart_data)) {
            return;
        }

        $originalCartData = $this->runtimeContext->cartData($cart->cart_data);
        $originalCheckoutData = isset($cart->checkout_data) && is_array($cart->checkout_data)
            ? $cart->checkout_data
            : [];

        if ($this->isBalanceSettlementCheckout($originalCartData, $originalCheckoutData)) {
            return;
        }

        $fillData = $this->patchCheckoutData([
            'cart_data' => $originalCartData,
            'checkout_data' => $originalCheckoutData,
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'cart' => $cart,
        ]);

        $nextCartData = $fillData['cart_data'] ?? $originalCartData;
        $nextCheckoutData = $fillData['checkout_data'] ?? $originalCheckoutData;

        if ($nextCartData === $originalCartData && $nextCheckoutData === $originalCheckoutData) {
            return;
        }

        if (method_exists($cart, 'setAttribute')) {
            $cart->setAttribute('cart_data', $nextCartData);
            $cart->setAttribute('checkout_data', $nextCheckoutData);
        } else {
            $cart->cart_data = $nextCartData;
            /** @phpstan-ignore property.notFound */
            $cart->checkout_data = $nextCheckoutData;
        }

        if (method_exists($cart, 'save')) {
            $cart->save();
        }
    }

    /**
     * @param array<string, mixed> $fillData
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function patchCheckoutData(array $fillData, array $context): array
    {
        $cartData = $this->runtimeContext->cartData($fillData['cart_data'] ?? ($context['cart']->cart_data ?? []));
        $checkoutData = is_array($fillData['checkout_data'] ?? null) ? $fillData['checkout_data'] : [];

        if ($this->isBalanceSettlementCheckout($cartData, $checkoutData)) {
            return $fillData;
        }

        $restoredCartData = $this->cartDataForQuote($cartData, $checkoutData);
        $resolved = $this->resolveQuote($restoredCartData, $checkoutData, $context);
        $quote = $resolved['quote'];
        $planItem = $resolved['plan_item'];

        if (! $quote instanceof CheckoutQuote || $quote->blocked() || $planItem === null) {
            return $this->clearStaleProjection($fillData, $restoredCartData, $checkoutData);
        }

        $charges = $this->extractOrderCharges($checkoutData, $restoredCartData, $context['cart'] ?? null);
        $quote = $quote->withOrderCharges($charges['tax_amount'], $charges['shipping_amount'], $charges['fee_amount']);

        $fillData['checkout_data'] = $this->withCheckoutSnapshot($checkoutData, $quote);
        $fillData['cart_data'] = $this->cartProjection->project($restoredCartData, $planItem, $quote);
        $fillData['hook_changes']['tax'] = true;

        if ($quote->projectionMode() === CheckoutProjectionMode::NativeSubscription) {
            $fillData['hook_changes']['shipping'] = true;
        }

        return $fillData;
    }

    /**
     * @param list<array<string, mixed>> $fragments
     * @param array<string, mixed> $context
     * @return list<array<string, mixed>>
     */
    public function appendDisclosureFragment(array $fragments, array $context): array
    {
        $cart = $context['cart'] ?? null;
        $checkoutData = is_object($cart) && isset($cart->checkout_data) && is_array($cart->checkout_data) ? $cart->checkout_data : [];
        $cartData = $this->runtimeContext->cartData(is_object($cart) && isset($cart->cart_data) ? $cart->cart_data : []);

        if ($this->isBalanceSettlementCheckout($cartData, $checkoutData)) {
            return $fragments;
        }

        $snapshot = $checkoutData['fchub_payment_plan'] ?? null;

        if (! is_array($snapshot)) {
            return $fragments;
        }

        $consentChecked = $this->hasConsentConfirmation($context['all_data'] ?? null)
            || $this->hasConsentConfirmation($checkoutData);
        $content = $this->disclosureHtml($snapshot, $consentChecked);

        if ($content === '') {
            return $fragments;
        }

        $fragments[] = [
            'selector' => '[data-fchub-payment-plan-disclosure]',
            'content' => $content,
            'type' => 'replace',
        ];

        return $fragments;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function renderCheckoutSummary(array $context): void
    {
        $cart = $context['cart'] ?? null;
        $cartData = $this->runtimeContext->cartData(is_object($cart) && isset($cart->cart_data) ? $cart->cart_data : []);
        $checkoutData = is_object($cart) && isset($cart->checkout_data) && is_array($cart->checkout_data)
            ? $cart->checkout_data
            : [];

        if ($this->isBalanceSettlementCheckout($cartData, $checkoutData)) {
            return;
        }

        $snapshot = $checkoutData['fchub_payment_plan'] ?? null;

        if (! is_array($snapshot)) {
            return;
        }

        echo $this->display->checkoutSummaryHtml($snapshot);

        $consentChecked = $this->hasConsentConfirmation($context['all_data'] ?? null)
            || $this->hasConsentConfirmation($checkoutData);
        $disclosureHtml = $this->disclosureHtml($snapshot, $consentChecked);
        if ($disclosureHtml !== '') {
            echo '<li class="fchub-payment-plan-disclosure-row" style="display:block;">' . $disclosureHtml . '</li>';
        }
    }

    public function filterCanUseCoupon(mixed $canUse, mixed $context = []): mixed
    {
        if (! $canUse || $canUse instanceof \WP_Error) {
            return $canUse;
        }

        $cart = is_array($context) ? ($context['cart'] ?? null) : null;
        $checkoutData = is_object($cart) && isset($cart->checkout_data) && is_array($cart->checkout_data)
            ? $cart->checkout_data
            : [];
        $rawCartItems = is_array($context) && is_array($context['cart_items'] ?? null)
            ? $context['cart_items']
            : (is_object($cart) && isset($cart->cart_data) ? $cart->cart_data : []);
        $cartData = $this->runtimeContext->cartData($rawCartItems);

        if ($cartData === [] || $this->isBalanceSettlementCheckout($cartData, $checkoutData)) {
            return $canUse;
        }

        $restoredCartData = $this->cartDataForQuote($cartData, $checkoutData);
        $detection = $this->detector->detect($restoredCartData);

        foreach ($detection->items() as $planItem) {
            if ($planItem->config()->bool('block_coupons')) {
                return new \WP_Error(
                    'fchub_payment_plan_coupon_blocked',
                    __('Coupons cannot be applied to payment-plan orders.', Constants::TEXT_DOMAIN),
                );
            }
        }

        return $canUse;
    }

    public function validateCheckout(mixed $validation, mixed $data): mixed
    {
        if ($validation instanceof \WP_Error) {
            return $validation;
        }

        $cart = is_array($data) ? ($data['_fchub_payment_plan_test_cart'] ?? null) : null;
        $cart = $cart ?? $this->runtimeContext->currentCart();
        $cartData = $this->runtimeContext->cartData(is_object($cart) && isset($cart->cart_data) ? $cart->cart_data : []);
        $checkoutData = is_object($cart) && isset($cart->checkout_data) && is_array($cart->checkout_data) ? $cart->checkout_data : [];

        if ($this->isBalanceSettlementCheckout($cartData, $checkoutData)) {
            return $validation;
        }

        $restoredCartData = $this->cartDataForQuote($cartData, $checkoutData);
        $resolved = $this->resolveQuote(
            $restoredCartData,
            $checkoutData,
            is_array($data) ? ['all_data' => $data, 'cart' => $cart] : ['cart' => $cart],
        );
        $quote = $resolved['quote'];
        $planItem = $resolved['plan_item'];

        if (! $quote instanceof CheckoutQuote) {
            return $validation;
        }

        if ($quote->blocked()) {
            $reason = $quote->errors()[0] ?? 'checkout_blocked';

            return $this->error(
                'fchub_payment_plan_checkout_blocked',
                $this->blockedErrorMessage($reason),
                ['reason' => $reason],
            );
        }

        if ($planItem !== null && $planItem->config()->bool('block_coupons') && $this->cartHasAppliedCoupons($cart, $cartData)) {
            return $this->error(
                'fchub_payment_plan_coupon_blocked',
                __('Coupons cannot be applied to payment-plan orders.', Constants::TEXT_DOMAIN),
            );
        }

        $postedSnapshot = is_array($data) ? ($data['fchub_payment_plan'] ?? null) : null;

        if (is_array($postedSnapshot) && $this->snapshotWasLowered($postedSnapshot, $quote)) {
            return $this->error('fchub_payment_plan_quote_tampered', __('Payment plan quote changed. Refresh checkout and try again.', Constants::TEXT_DOMAIN));
        }

        if (
            $quote->projectionMode() === CheckoutProjectionMode::NativeSubscription
            && $quote->consentText() !== ''
            && ! $this->hasConsentConfirmation($data)
        ) {
            return $this->error(
                'fchub_payment_plan_consent_required',
                __('Please confirm your consent to automatic balance collection before completing checkout.', Constants::TEXT_DOMAIN),
            );
        }

        return $validation;
    }

    /**
     * @param list<array<string, mixed>> $restoredCartData
     * @param array<string, mixed> $checkoutData
     * @param array<string, mixed> $context
     * @return array{quote: ?CheckoutQuote, plan_item: ?CartPlanItem}
     */
    private function resolveQuote(array $restoredCartData, array $checkoutData, array $context): array
    {
        $detection = $this->detector->detect($restoredCartData);

        if (! $detection->valid()) {
            return [
                'quote' => $this->blockedQuote($detection, $restoredCartData, $checkoutData, $context),
                'plan_item' => null,
            ];
        }

        $planItem = $detection->single();

        if ($planItem === null) {
            return [
                'quote' => null,
                'plan_item' => null,
            ];
        }

        $paymentMethod = $this->runtimeContext->paymentMethod($checkoutData, $context);

        return [
            'quote' => $this->quoteCalculator->quote(
                $planItem->item(),
                $planItem->config(),
                $this->clock->now(),
                $this->runtimeContext->siteTimezone(),
                $this->runtimeContext->locale(),
                $paymentMethod,
                $this->gatewayCapabilityResolver->supports($paymentMethod, GatewayCapability::Subscriptions),
                $this->runtimeContext->currency($context),
            ),
            'plan_item' => $planItem,
        ];
    }

    /**
     * @param list<array<string, mixed>> $cartData
     * @param array<string, mixed> $checkoutData
     * @param array<string, mixed> $context
     */
    private function blockedQuote(CartPlanDetection $detection, array $cartData, array $checkoutData, array $context): ?CheckoutQuote
    {
        $planItem = $detection->items()[0] ?? null;

        if ($planItem === null) {
            return null;
        }

        $quote = $this->quoteCalculator->quote(
            $planItem->item(),
            $planItem->config(),
            $this->clock->now(),
            $this->runtimeContext->siteTimezone(),
            $this->runtimeContext->locale(),
            $this->runtimeContext->paymentMethod($checkoutData, $context),
            false,
            $this->runtimeContext->currency($context),
        );

        return $quote->withBlockedErrors($detection->errors());
    }

    /**
     * FluentCart persists our projected cart line after checkout recalculations.
     * Rebuild the quote from the original snapshot total so a deposit line is not
     * later treated as the full product price.
     *
     * @param list<array<string, mixed>> $cartData
     * @param array<string, mixed> $checkoutData
     * @return list<array<string, mixed>>
     */
    private function cartDataForQuote(array $cartData, array $checkoutData): array
    {
        $snapshot = $this->snapshotFromCheckoutData($checkoutData) ?? $this->snapshotFromProjectedCart($cartData);

        if ($snapshot === null) {
            return $cartData;
        }

        $productId = $this->positiveInt($snapshot['product_id'] ?? null);
        $variationId = $this->positiveInt($snapshot['variation_id'] ?? null);
        $productTotal = $this->positiveInt($snapshot['product_total'] ?? null);
        $originalQuantity = max(1, $this->positiveInt($snapshot['original_quantity'] ?? 1));

        if ($productId <= 0 || $variationId <= 0 || $productTotal <= 0) {
            return $cartData;
        }

        $unitPriceOriginal = $productTotal % $originalQuantity === 0
            ? intdiv($productTotal, $originalQuantity)
            : (int) round($productTotal / $originalQuantity);

        foreach ($cartData as $index => $item) {
            $cartItem = \FChubPaymentPlans\Domain\Checkout\CartItemContext::fromArray($item);
            $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];

            if (
                $cartItem === null
                || $cartItem->productId() !== $productId
                || $cartItem->variationId() !== $variationId
                || ($otherInfo['fchub_payment_plan_projected'] ?? '') !== 'yes'
            ) {
                continue;
            }

            $currentQuantity = max(1, $this->positiveInt($item['quantity'] ?? 1));
            $projectedQuantity = $this->positiveInt($otherInfo['fchub_payment_plan_projected_quantity'] ?? null);
            if ($projectedQuantity > 0) {
                $effectiveQuantity = $currentQuantity !== $projectedQuantity ? $currentQuantity : $originalQuantity;
            } else {
                $effectiveQuantity = (($item['payment_type'] ?? '') === 'subscription' && $currentQuantity === 1)
                    ? $originalQuantity
                    : $currentQuantity;
            }

            $effectiveTotal = $effectiveQuantity === $originalQuantity
                ? $productTotal
                : $unitPriceOriginal * $effectiveQuantity;

            $item['quantity'] = $effectiveQuantity;
            $item['unit_price'] = $effectiveTotal % $effectiveQuantity === 0
                ? intdiv($effectiveTotal, $effectiveQuantity)
                : $effectiveTotal;
            $item['subtotal'] = $effectiveTotal;
            $item['line_total'] = $effectiveTotal;
            $item['payment_type'] = $this->restorePaymentType($otherInfo);
            $item['other_info'] = array_replace($otherInfo, [
                'payment_type' => $item['payment_type'],
                'fchub_payment_plan' => $snapshot,
            ]);
            $cartData[$index] = $item;

            return $cartData;
        }

        return $cartData;
    }

    /**
     * @param array<string, mixed> $checkoutData
     * @return array<string, mixed>|null
     */
    private function snapshotFromCheckoutData(array $checkoutData): ?array
    {
        $snapshot = $checkoutData['fchub_payment_plan'] ?? null;

        return is_array($snapshot) ? $snapshot : null;
    }

    /**
     * @param list<array<string, mixed>> $cartData
     * @return array<string, mixed>|null
     */
    private function snapshotFromProjectedCart(array $cartData): ?array
    {
        foreach ($cartData as $item) {
            $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];
            $snapshot = $otherInfo['fchub_payment_plan'] ?? null;

            if (($otherInfo['fchub_payment_plan_projected'] ?? '') === 'yes' && is_array($snapshot)) {
                return $snapshot;
            }
        }

        return null;
    }

    private function positiveInt(mixed $value): int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : 0;
    }

    /**
     * Native subscription projection temporarily rewrites the cart line into a
     * subscription so FluentCart can prepare the later balance charge. When the
     * quote is recalculated, restore the original one-time payment type or the
     * detector will reject the cart as if the merchant added a real subscription
     * product by hand.
     *
     * @param array<string, mixed> $otherInfo
     */
    private function restorePaymentType(array $otherInfo): string
    {
        $paymentType = $otherInfo['fchub_payment_plan_original_payment_type'] ?? $otherInfo['payment_type'] ?? 'onetime';

        return is_scalar($paymentType) && trim((string) $paymentType) !== ''
            ? sanitize_key((string) $paymentType)
            : 'onetime';
    }

    /**
     * @param list<array<string, mixed>> $cartData
     * @param array<string, mixed> $checkoutData
     */
    private function isBalanceSettlementCheckout(array $cartData, array $checkoutData): bool
    {
        if (($checkoutData['custom_checkout'] ?? '') !== 'yes') {
            return false;
        }

        foreach ($cartData as $item) {
            $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];
            if (($otherInfo['fchub_payment_plan_balance'][Constants::BALANCE_ORDER_SETTLEMENT_KEY] ?? '') === 'yes') {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove any stale checkout snapshot and un-project lines when no payment plan
     * applies (for example after switching to full payment or removing the item).
     *
     * @param array<string, mixed> $fillData
     * @param list<array<string, mixed>> $restoredCartData
     * @param array<string, mixed> $checkoutData
     * @return array<string, mixed>
     */
    private function clearStaleProjection(array $fillData, array $restoredCartData, array $checkoutData): array
    {
        $changed = false;

        if (array_key_exists('fchub_payment_plan', $checkoutData)) {
            unset($checkoutData['fchub_payment_plan']);
            $fillData['checkout_data'] = $checkoutData;
            $changed = true;
        }

        foreach ($restoredCartData as $index => $item) {
            $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];
            if (($otherInfo['fchub_payment_plan_projected'] ?? '') !== 'yes') {
                continue;
            }

            $paymentType = $this->restorePaymentType($otherInfo);
            foreach (self::STALE_PROJECTION_OTHER_INFO_KEYS as $key) {
                unset($otherInfo[$key]);
            }

            $otherInfo['payment_type'] = $paymentType;
            $item['payment_type'] = $paymentType;
            $item['other_info'] = $otherInfo;
            $restoredCartData[$index] = $item;
            $changed = true;
        }

        if ($changed) {
            $fillData['cart_data'] = $restoredCartData;
        }

        return $fillData;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function disclosureHtml(array $snapshot, bool $consentChecked = false): string
    {
        $disclosureText = is_array($snapshot['disclosure'] ?? null) && is_scalar($snapshot['disclosure']['text'] ?? null)
            ? trim((string) $snapshot['disclosure']['text'])
            : '';
        $consentHtml = $this->consentHtml($snapshot, $consentChecked);

        if ($disclosureText === '' && $consentHtml === '') {
            return '';
        }

        $html = '<div data-fchub-payment-plan-disclosure class="fchub-payment-plan-disclosure">';
        if ($disclosureText !== '') {
            $html .= '<div class="fchub-payment-plan-disclosure__text">' . esc_html($disclosureText) . '</div>';
        }
        $html .= $consentHtml;
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function consentHtml(array $snapshot, bool $consentChecked = false): string
    {
        if (($snapshot['projection_mode'] ?? '') !== CheckoutProjectionMode::NativeSubscription->value) {
            return '';
        }

        $consentText = is_array($snapshot['consent'] ?? null) && is_scalar($snapshot['consent']['text'] ?? null)
            ? trim((string) $snapshot['consent']['text'])
            : '';

        if ($consentText === '') {
            return '';
        }

        return '<label class="fchub-payment-plan-consent" data-fchub-payment-plan-consent>'
            . '<input type="checkbox" name="fchub_payment_plan_consent" value="1" required' . ($consentChecked ? ' checked' : '') . ' />'
            . '<span>' . esc_html($consentText) . '</span>'
            . '</label>';
    }

    /**
     * @param array<string, mixed> $checkoutData
     * @param list<array<string, mixed>> $cartData
     * @return array{tax_amount: int, shipping_amount: int, fee_amount: int}
     */
    private function extractOrderCharges(array $checkoutData, array $cartData, mixed $cart): array
    {
        $taxData = is_array($checkoutData['tax_data'] ?? null) ? $checkoutData['tax_data'] : [];
        $taxAmount = isset($taxData['tax_total']) && is_numeric($taxData['tax_total']) ? max(0, (int) $taxData['tax_total']) : 0;
        if ($taxAmount === 0) {
            foreach ($cartData as $item) {
                $taxAmount += isset($item['tax_amount']) && is_numeric($item['tax_amount']) ? max(0, (int) $item['tax_amount']) : 0;
            }
        }

        $shippingData = is_array($checkoutData['shipping_data'] ?? null) ? $checkoutData['shipping_data'] : [];
        $shippingAmount = isset($shippingData['shipping_charge']) && is_numeric($shippingData['shipping_charge'])
            ? max(0, (int) $shippingData['shipping_charge'])
            : 0;
        if ($shippingAmount === 0 && is_object($cart) && method_exists($cart, 'getShippingTotal')) {
            $fromCart = $cart->getShippingTotal();
            $shippingAmount = is_numeric($fromCart) ? max(0, (int) $fromCart) : 0;
        }

        $feeAmount = 0;
        if (is_array($checkoutData['fees'] ?? null)) {
            foreach ($checkoutData['fees'] as $fee) {
                if (is_array($fee) && isset($fee['amount']) && is_numeric($fee['amount'])) {
                    $feeAmount += max(0, (int) $fee['amount']);
                }
            }
        } elseif (is_object($cart) && method_exists($cart, 'getFeeTotal')) {
            $fromCart = $cart->getFeeTotal();
            $feeAmount = is_numeric($fromCart) ? max(0, (int) $fromCart) : 0;
        }

        return [
            'tax_amount' => $taxAmount,
            'shipping_amount' => $shippingAmount,
            'fee_amount' => $feeAmount,
        ];
    }

    /**
     * @param list<array<string, mixed>> $cartData
     */
    private function cartHasAppliedCoupons(mixed $cart, array $cartData): bool
    {
        if (is_object($cart) && isset($cart->coupons) && is_array($cart->coupons) && $cart->coupons !== []) {
            return true;
        }

        foreach ($cartData as $item) {
            if (isset($item['coupon_discount']) && is_numeric($item['coupon_discount']) && (int) $item['coupon_discount'] > 0) {
                return true;
            }
        }

        return false;
    }

    private function hasConsentConfirmation(mixed $data): bool
    {
        $candidates = [];
        if (is_array($data)) {
            $candidates[] = $data['fchub_payment_plan_consent'] ?? null;
            if (is_array($data['form_data'] ?? null)) {
                $candidates[] = $data['form_data']['fchub_payment_plan_consent'] ?? null;
            }
        }
        $candidates[] = $_POST['fchub_payment_plan_consent'] ?? null;

        foreach ($candidates as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }
        }

        return false;
    }

    private function blockedErrorMessage(string $code): string
    {
        return match ($code) {
            'automatic_collection_unsupported_gateway' => __(
                'The selected payment method does not support automatic balance collection. Please choose another payment method.',
                Constants::TEXT_DOMAIN,
            ),
            'automatic_collection_due_date_out_of_range' => __(
                'The balance due date for this payment plan is outside the supported window for automatic collection.',
                Constants::TEXT_DOMAIN,
            ),
            'late_purchase_blocked' => __(
                'This payment plan is no longer available because the balance due date has already passed.',
                Constants::TEXT_DOMAIN,
            ),
            'multiple_payment_plan_products', 'multiple_payment_plan_items' => __(
                'Only one payment-plan product can be checked out at a time. Please purchase them in separate orders.',
                Constants::TEXT_DOMAIN,
            ),
            'mixed_cart_not_allowed' => __(
                'Payment-plan products cannot be combined with other items in the same order.',
                Constants::TEXT_DOMAIN,
            ),
            'native_subscription_product_not_supported' => __(
                'Payment plans are not supported on subscription products.',
                Constants::TEXT_DOMAIN,
            ),
            'invalid_product_total', 'invalid_deposit_amount', 'invalid_balance_amount', 'plan_amounts_exceed_total' => __(
                'This payment plan configuration is not valid for the current product price. Please contact the store owner.',
                Constants::TEXT_DOMAIN,
            ),
            default => __(
                'This payment plan cannot be used with the selected payment method.',
                Constants::TEXT_DOMAIN,
            ),
        };
    }

    /**
     * @param mixed $checkoutData
     * @return array<string, mixed>
     */
    private function withCheckoutSnapshot(mixed $checkoutData, CheckoutQuote $quote): array
    {
        $data = is_array($checkoutData) ? $checkoutData : [];
        $data['fchub_payment_plan'] = $quote->toCheckoutData();

        return $data;
    }

    /**
     * @param array<string, mixed> $postedSnapshot
     */
    private function snapshotWasLowered(array $postedSnapshot, CheckoutQuote $quote): bool
    {
        $postedDeposit = isset($postedSnapshot['deposit_amount']) && is_numeric($postedSnapshot['deposit_amount'])
            ? (int) $postedSnapshot['deposit_amount']
            : $quote->depositAmountMinor();
        $postedBalance = isset($postedSnapshot['balance_amount']) && is_numeric($postedSnapshot['balance_amount'])
            ? (int) $postedSnapshot['balance_amount']
            : $quote->balanceAmountMinor();

        return $postedDeposit < $quote->depositAmountMinor() || $postedBalance < $quote->balanceAmountMinor();
    }

    /**
     * @param array<string, mixed> $extraData
     */
    private function error(string $code, string $message, array $extraData = []): \WP_Error
    {
        return new \WP_Error($code, $message, ['status' => 403] + $extraData);
    }
}
