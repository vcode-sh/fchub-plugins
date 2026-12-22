<?php

declare(strict_types=1);

namespace FChubRedsys\Support;

final class ObjectAccess
{
    public static function get(object $target, string $property, mixed $default = null): mixed
    {
        if (method_exists($target, 'getAttribute')) {
            $value = $target->getAttribute($property);

            return $value ?? $default;
        }

        $vars = get_object_vars($target);
        if (array_key_exists($property, $vars)) {
            return $vars[$property] ?? $default;
        }

        if (method_exists($target, '__get') && isset($target->{$property})) {
            return $target->{$property} ?? $default;
        }

        return $default;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getArray(object $target, string $property): array
    {
        $value = self::get($target, $property, []);

        return is_array($value) ? $value : [];
    }

    public static function getString(object $target, string $property, string $default = ''): string
    {
        $value = self::get($target, $property, $default);

        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        return $default;
    }

    public static function getInt(object $target, string $property, int $default = 0): int
    {
        $value = self::get($target, $property, $default);

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * @param array<string, mixed> $value
     */
    public static function setArray(object $target, string $property, array $value): void
    {
        $target->{$property} = $value;
    }

    public static function setString(object $target, string $property, string $value): void
    {
        $target->{$property} = $value;
    }
}
