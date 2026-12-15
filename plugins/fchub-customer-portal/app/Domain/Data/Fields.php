<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/**
 * Typed reads over one decoded FluentCart object. Every failure names the full path
 * (`order.order_items[2].unit_price`), so a FluentCart change shows up as one clear message.
 */
final readonly class Fields
{
    /** @param array<array-key, mixed> $raw */
    private function __construct(private array $raw, private string $context)
    {
    }

    public static function of(mixed $raw, string $context): self
    {
        if (!is_array($raw)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
            throw PortalDataError::invalid($context, '', 'object');
        }

        return new self($raw, $context);
    }

    public function context(): string
    {
        return $this->context;
    }

    public function string(string $key): string
    {
        $value = $this->value($key);
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
            throw PortalDataError::invalid($this->context, $key, 'string');
        }

        return (string) $value;
    }

    /** Null and absent both read as '' — FluentCart uses either for "not set". */
    public function optionalString(string $key): string
    {
        $value = $this->raw[$key] ?? null;

        return $value === null ? '' : $this->string($key);
    }

    public function int(string $key): int
    {
        $value = $this->value($key);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
        throw PortalDataError::invalid($this->context, $key, 'integer');
    }

    public function bool(string $key): bool
    {
        $value = $this->value($key);
        if (!is_bool($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
            throw PortalDataError::invalid($this->context, $key, 'boolean');
        }

        return $value;
    }

    /** FluentCart stores some booleans as "1"/"0" or 1/0. */
    public function flag(string $key): bool
    {
        return match ($this->value($key)) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
            default => throw PortalDataError::invalid($this->context, $key, 'flag'),
        };
    }

    public function fields(string $key): self
    {
        return self::of($this->value($key), $this->context . '.' . $key);
    }

    /** @return list<self> */
    public function list(string $key): array
    {
        $value = $this->value($key);
        if (!is_array($value) || !array_is_list($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
            throw PortalDataError::invalid($this->context, $key, 'list');
        }

        return array_map(
            fn (mixed $item, int $i): self => self::of($item, sprintf('%s.%s[%d]', $this->context, $key, $i)),
            $value,
            array_keys($value),
        );
    }

    /**
     * FluentCart's `section_parts`: add-on HTML injected around a view. Absent means none.
     *
     * @return array<string, string>
     */
    public function htmlParts(string $key): array
    {
        $value = $this->raw[$key] ?? [];
        if (!is_array($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
            throw PortalDataError::invalid($this->context, $key, 'map');
        }

        return array_filter($value, 'is_string');
    }

    private function value(string $key): mixed
    {
        if (!array_key_exists($key, $this->raw)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
            throw PortalDataError::missing($this->context, $key);
        }

        return $this->raw[$key];
    }
}
