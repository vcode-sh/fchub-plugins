<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain;

defined('ABSPATH') || exit;

/** Every screen the portal can show. `FluentCart` means FluentCart's own Vue app renders it. */
enum View: string
{
    case Home = 'home';
    case Orders = 'orders';
    case Order = 'order';
    case Subscriptions = 'subscriptions';
    case Subscription = 'subscription';
    case Downloads = 'downloads';
    case Licenses = 'licenses';
    case Profile = 'profile';
    case Custom = 'custom';
    case FluentCart = 'fluentcart';
    case NotFound = 'not-found';
}
