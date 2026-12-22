<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Config\CollectionMode;
use FChubPaymentPlans\Support\Constants;

/**
 * Prevents FluentCart's SubscriptionGatewayGate from hiding non-subscription
 * gateways (such as offline/cash payment) when a one-time payment-plan cart is
 * temporarily projected into a synthetic subscription for a recurring-capable
 * gateway under `prefer_auto` or `manual_only` collection modes.
 */
final class CheckoutPaymentMethodGateHooks
{
    /**
     * @var array<int, list<list<array<string, mixed>>>>
     */
    private array $restoreStack = [];

    public function register(): void
    {
        add_filter('fluent_cart/checkout_active_payment_methods', [$this, 'beforeFilterPaymentMethods'], 5, 2);
        add_filter('fluent_cart/checkout_active_payment_methods', [$this, 'afterFilterPaymentMethods'], 15, 2);
    }

    public function beforeFilterPaymentMethods(mixed $methods, mixed $context = []): mixed
    {
        $cart = $this->extractCart($context);
        if ($cart === null) {
            return $methods;
        }

        $checkoutData = $this->readCheckoutData($cart);
        if ($this->shouldSkipCart($checkoutData)) {
            return $methods;
        }

        $cartData = $this->readCartData($cart);
        if ($cartData === [] || $this->isBalanceSettlementCheckout($cartData, $checkoutData)) {
            return $methods;
        }

        $unprojected = $this->temporarilyUnprojectItems($cartData, $checkoutData);
        if ($unprojected === null) {
            return $methods;
        }

        $cartId = spl_object_id($cart);
        $this->restoreStack[$cartId][] = $cartData;
        $this->writeCartData($cart, $unprojected);

        return $methods;
    }

    public function afterFilterPaymentMethods(mixed $methods, mixed $context = []): mixed
    {
        $cart = $this->extractCart($context);
        if ($cart === null) {
            return $methods;
        }

        $cartId = spl_object_id($cart);
        if (empty($this->restoreStack[$cartId])) {
            return $methods;
        }

        $originalCartData = array_pop($this->restoreStack[$cartId]);
        if ($this->restoreStack[$cartId] === []) {
            unset($this->restoreStack[$cartId]);
        }

        if (is_array($originalCartData)) {
            $this->writeCartData($cart, $originalCartData);
        }

        return $methods;
    }

    private function extractCart(mixed $context): ?object
    {
        if (! is_array($context)) {
            return null;
        }

        $cart = $context['cart'] ?? null;

        return is_object($cart) ? $cart : null;
    }

    /**
     * @param array<string, mixed> $checkoutData
     */
    private function shouldSkipCart(array $checkoutData): bool
    {
        if (! empty($checkoutData['renewal_order'])) {
            return true;
        }

        $renewData = $checkoutData['renew_data'] ?? null;

        return is_array($renewData) && ! empty($renewData['subscription_hash']);
    }

    /**
     * @param list<array<string, mixed>> $cartData
     * @param array<string, mixed> $checkoutData
     * @return list<array<string, mixed>>|null
     */
    private function temporarilyUnprojectItems(array $cartData, array $checkoutData): ?array
    {
        $checkoutPlan = is_array($checkoutData['fchub_payment_plan'] ?? null)
            ? $checkoutData['fchub_payment_plan']
            : null;
        $changed = false;

        foreach ($cartData as $index => $item) {
            $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];
            if (($otherInfo['fchub_payment_plan_projected'] ?? '') !== 'yes') {
                continue;
            }

            if (($otherInfo['payment_type'] ?? '') !== 'subscription') {
                continue;
            }

            $originalType = $this->resolveOriginalPaymentType($otherInfo);
            if ($originalType === 'subscription') {
                continue;
            }

            $collectionMode = $this->resolveCollectionMode($checkoutPlan, $otherInfo);
            if ($collectionMode === CollectionMode::RequireAuto->value) {
                continue;
            }

            $otherInfo['payment_type'] = $originalType;
            $item['payment_type'] = $originalType;
            $item['other_info'] = $otherInfo;
            $cartData[$index] = $item;
            $changed = true;
        }

        return $changed ? $cartData : null;
    }

    /**
     * @param array<string, mixed> $otherInfo
     */
    private function resolveOriginalPaymentType(array $otherInfo): string
    {
        $raw = $otherInfo['fchub_payment_plan_original_payment_type'] ?? 'onetime';
        if (! is_scalar($raw) || trim((string) $raw) === '') {
            return 'onetime';
        }

        return sanitize_key((string) $raw);
    }

    /**
     * @param array<string, mixed>|null $checkoutPlan
     * @param array<string, mixed> $otherInfo
     */
    private function resolveCollectionMode(?array $checkoutPlan, array $otherInfo): string
    {
        $itemPlan = is_array($otherInfo['fchub_payment_plan'] ?? null) ? $otherInfo['fchub_payment_plan'] : null;
        $raw = $checkoutPlan['collection_mode'] ?? ($itemPlan['collection_mode'] ?? '');

        return is_scalar($raw) ? sanitize_key((string) $raw) : '';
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
     * @return array<string, mixed>
     */
    private function readCheckoutData(object $cart): array
    {
        $raw = $cart->checkout_data ?? null;

        return is_array($raw) ? $raw : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readCartData(object $cart): array
    {
        $raw = $cart->cart_data ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $cartData
     */
    private function writeCartData(object $cart, array $cartData): void
    {
        if (method_exists($cart, 'setAttribute')) {
            $cart->setAttribute('cart_data', $cartData);

            return;
        }

        /** @phpstan-ignore property.notFound */
        $cart->cart_data = $cartData;
    }
}
