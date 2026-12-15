<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/** An amount in the currency's minor units, as FluentCart stores it. Formatting is a view concern. */
final readonly class Money
{
    public function __construct(public int $minor, public string $currency)
    {
    }
}
