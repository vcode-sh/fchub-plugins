<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain;

use FChubCustomerPortal\FluentCart\PortalApi;

defined('ABSPATH') || exit;

/** The four Home blocks and their bounded optional item counts. */
enum Widget: string
{
    case Greeting = 'greeting';
    case ActiveSubscriptions = 'active-subscriptions';
    case RecentOrders = 'recent-orders';
    case Downloads = 'downloads';

    public function count(mixed $value): int
    {
        $default = $this === self::Downloads ? 5 : 3;
        return is_int($value) && $value >= 1 && $value <= PortalApi::PER_PAGE ? $value : $default;
    }
}
