<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class MoneyFormatter
{
    public function formatMinor(int $amount, string $currency = 'EUR'): string
    {
        $currencyCode = strtoupper(trim($currency));

        if (class_exists('\\FluentCart\\Api\\CurrencySettings')) {
            $formatter = ['\\FluentCart\\Api\\CurrencySettings', 'getFormattedPrice'];
            if (is_callable($formatter)) {
                $formatted = $formatter($amount, $currencyCode !== '' ? $currencyCode : null);

                return trim(html_entity_decode(
                    strip_tags(is_scalar($formatted) ? (string) $formatted : ''),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8',
                ));
            }
        }

        return number_format($amount / 100, 2, '.', ',') . ' ' . ($currencyCode !== '' ? $currencyCode : 'EUR');
    }
}
