<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

enum AddressType: string
{
    case Billing = 'billing';
    case Shipping = 'shipping';
}
