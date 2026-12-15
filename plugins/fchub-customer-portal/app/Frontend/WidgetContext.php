<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Frontend;

use FChubCustomerPortal\Domain\PortalContext;
use FChubCustomerPortal\FluentCart\PortalApi;

defined('ABSPATH') || exit;

/** Carries server-created admission or fictional editor provenance through native block context. */
final readonly class WidgetContext
{
    public const KEY = 'fchub-customer-portal/widget-context';

    public function __construct(public PortalContext $portal, public PortalApi $api, public bool $preview = false)
    {
    }
}
