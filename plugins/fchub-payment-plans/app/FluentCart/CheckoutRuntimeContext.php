<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

final class CheckoutRuntimeContext
{
    /**
     * @param mixed $cartData
     * @return list<array<string, mixed>>
     */
    public function cartData(mixed $cartData): array
    {
        if (! is_array($cartData)) {
            return [];
        }

        return array_values(array_filter($cartData, static fn (mixed $item): bool => is_array($item)));
    }

    /**
     * @param array<string, mixed> $checkoutData
     * @param array<string, mixed> $context
     */
    public function paymentMethod(array $checkoutData, array $context): string
    {
        $formData = is_array($checkoutData['form_data'] ?? null) ? $checkoutData['form_data'] : [];
        $candidates = [
            $context['changes']['_fct_pay_method'] ?? null,
            $context['all_data']['_fct_pay_method'] ?? null,
            $context['all_data']['payment_method'] ?? null,
            $formData['_fct_pay_method'] ?? null,
            $formData['payment_method'] ?? null,
            $checkoutData['payment_method'] ?? null,
            $checkoutData['_fct_pay_method'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return sanitize_key((string) $candidate);
            }
        }

        $cart = $context['cart'] ?? null;
        if (is_object($cart) && class_exists('\\FluentCart\\Api\\PaymentMethods')) {
            $resolver = ['\\FluentCart\\Api\\PaymentMethods', 'getEffectiveMethod'];
            if (is_callable($resolver)) {
                try {
                    $effective = $resolver($cart);
                    if (is_scalar($effective) && trim((string) $effective) !== '') {
                        return sanitize_key((string) $effective);
                    }
                } catch (\Throwable) {
                    // Fall back to empty string if gateway resolution is unavailable.
                }
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $context
     */
    public function currency(array $context): string
    {
        $cart = $context['cart'] ?? null;
        if (is_object($cart) && isset($cart->currency) && is_scalar($cart->currency) && trim((string) $cart->currency) !== '') {
            return strtoupper(trim((string) $cart->currency));
        }

        if (
            class_exists('\\FluentCart\\Api\\CurrencySettings')
            && is_callable(['\\FluentCart\\Api\\CurrencySettings', 'get'])
        ) {
            $currency = \FluentCart\Api\CurrencySettings::get('currency');
            if (is_scalar($currency) && trim((string) $currency) !== '') {
                return strtoupper(trim((string) $currency));
            }
        }

        return 'EUR';
    }

    public function locale(): string
    {
        if (function_exists('determine_locale')) {
            return determine_locale();
        }

        return function_exists('get_locale') ? get_locale() : 'en_US';
    }

    public function siteTimezone(): string
    {
        return function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
    }

    public function currentCart(): mixed
    {
        if (! class_exists('\\FluentCart\\App\\Helpers\\CartHelper')) {
            return null;
        }

        return \FluentCart\App\Helpers\CartHelper::getCart();
    }
}
