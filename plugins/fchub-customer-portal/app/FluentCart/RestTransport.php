<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

defined('ABSPATH') || exit;

/** A GET against FluentCart's customer-profile REST group, relative to `/fluent-cart/v2/customer-profile`. */
interface RestTransport
{
    /** @param array<string, scalar> $query */
    public function get(string $route, array $query): RestResult;
}
