<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\PurchaseMode;
use FluentCart\App\Helpers\CartHelper;

final class ProductPageSelection
{
    private const REQUEST_KEY = 'fchub_payment_plan_mode';
    private const COOKIE_PREFIX = 'fchub_pp_mode_';
    private const PRODUCT_COOKIE_PREFIX = 'fchub_pp_product_';

    public function currentMode(int $variationId, int $productId = 0): string
    {
        if ($variationId <= 0 && $productId <= 0) {
            return '';
        }

        $requested = PurchaseMode::normalize($_REQUEST[self::REQUEST_KEY] ?? null);
        if ($requested !== '') {
            return $requested;
        }

        if ($variationId > 0) {
            $cookieMode = PurchaseMode::normalize($_COOKIE[$this->cookieName($variationId)] ?? null);
            if ($cookieMode !== '') {
                return $cookieMode;
            }
        }

        if ($productId > 0) {
            $productCookieMode = PurchaseMode::normalize($_COOKIE[$this->productCookieName($productId)] ?? null);
            if ($productCookieMode !== '') {
                return $productCookieMode;
            }
        }

        return $variationId > 0 ? $this->existingCartMode($variationId) : '';
    }

    private function existingCartMode(int $variationId): string
    {
        if (! class_exists(CartHelper::class) || ! is_callable([CartHelper::class, 'getCart'])) {
            return '';
        }

        $cart = CartHelper::getCart();
        $cartData = is_object($cart) && isset($cart->cart_data) && is_array($cart->cart_data)
            ? $cart->cart_data
            : [];

        foreach ($cartData as $item) {
            if (! is_array($item) || (int) ($item['object_id'] ?? 0) !== $variationId) {
                continue;
            }

            return PurchaseMode::normalize($item['other_info']['fchub_payment_plan_purchase_mode'] ?? null);
        }

        return '';
    }

    private function cookieName(int $variationId): string
    {
        return self::COOKIE_PREFIX . $variationId;
    }

    private function productCookieName(int $productId): string
    {
        return self::PRODUCT_COOKIE_PREFIX . $productId;
    }
}
