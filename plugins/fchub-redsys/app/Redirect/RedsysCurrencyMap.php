<?php

declare(strict_types=1);

namespace FChubRedsys\Redirect;

final class RedsysCurrencyMap
{
    /** @var array<string, string> */
    private const ISO_4217_NUMERIC = [
        'AUD' => '036',
        'BGN' => '975',
        'BRL' => '986',
        'CAD' => '124',
        'CHF' => '756',
        'CNY' => '156',
        'CZK' => '203',
        'DKK' => '208',
        'EUR' => '978',
        'GBP' => '826',
        'HKD' => '344',
        'HUF' => '348',
        'JPY' => '392',
        'MXN' => '484',
        'NOK' => '578',
        'NZD' => '554',
        'PLN' => '985',
        'RON' => '946',
        'SEK' => '752',
        'SGD' => '702',
        'USD' => '840',
        'ZAR' => '710',
    ];

    /** @var list<string> */
    private const ZERO_DECIMAL_CURRENCIES = [
        'JPY',
        '392',
    ];

    public static function toNumericIso(string $currency): string
    {
        $currency = strtoupper(trim($currency));

        if (!isset(self::ISO_4217_NUMERIC[$currency])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
            throw new \InvalidArgumentException("Unsupported Redsys currency: {$currency}");
        }

        return self::ISO_4217_NUMERIC[$currency];
    }

    public static function isZeroDecimal(string $currency): bool
    {
        $normalized = strtoupper(trim($currency));
        if ($normalized === '') {
            return false;
        }

        if (preg_match('/\A\d{1,4}\z/', $normalized) === 1) {
            $stripped = ltrim($normalized, '0');
            $normalized = str_pad($stripped === '' ? '0' : $stripped, 3, '0', STR_PAD_LEFT);
        }

        return in_array($normalized, self::ZERO_DECIMAL_CURRENCIES, true);
    }

    /**
     * Convert FluentCart's internal ×100 amount into Redsys DS_MERCHANT_AMOUNT units.
     * Two-decimal currencies pass through unchanged; zero-decimal currencies (JPY) scale down by 100.
     */
    public static function toWireAmount(int $internalAmount, string $currency): int
    {
        if (self::isZeroDecimal($currency)) {
            return (int) round($internalAmount / 100);
        }

        return $internalAmount;
    }

    /**
     * Convert a Redsys wire amount back into FluentCart's internal ×100 amount.
     */
    public static function toInternalAmount(int $wireAmount, string $currency): int
    {
        if (self::isZeroDecimal($currency)) {
            return $wireAmount * 100;
        }

        return $wireAmount;
    }
}
