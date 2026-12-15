<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

defined('ABSPATH') || exit;

/** A REST answer with the body decoded to plain arrays. */
final readonly class RestResult
{
    public function __construct(public int $status, public mixed $body)
    {
    }
}
