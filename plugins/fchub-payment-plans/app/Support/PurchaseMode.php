<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class PurchaseMode
{
    public const PAYMENT_PLAN = 'payment_plan';
    public const FULL_PAYMENT = 'full_payment';

    public static function normalize(mixed $value): string
    {
        $value = is_scalar($value) ? sanitize_key((string) $value) : '';

        return match ($value) {
            self::PAYMENT_PLAN, self::FULL_PAYMENT => $value,
            default => '',
        };
    }
}
