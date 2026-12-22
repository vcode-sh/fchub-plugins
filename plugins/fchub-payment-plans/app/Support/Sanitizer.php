<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class Sanitizer
{
    public static function text(mixed $value): string
    {
        return sanitize_text_field((string) $value);
    }

    public static function key(mixed $value): string
    {
        return sanitize_key((string) $value);
    }

    public static function textarea(mixed $value): string
    {
        return sanitize_textarea_field((string) $value);
    }
}
