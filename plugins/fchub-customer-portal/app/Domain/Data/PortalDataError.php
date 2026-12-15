<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/** FluentCart answered with something the portal cannot render. Views show their error state. */
final class PortalDataError extends \RuntimeException
{
    public static function missing(string $context, string $key): self
    {
        return new self(sprintf('%s.%s: missing', $context, $key));
    }

    public static function invalid(string $context, string $key, string $expected): self
    {
        return new self(sprintf('%s%s: expected %s', $context, $key === '' ? '' : '.' . $key, $expected));
    }

    public static function http(string $route, int $status, string $message): self
    {
        return new self(sprintf('%s: HTTP %d %s', $route === '' ? '/' : $route, $status, $message));
    }
}
