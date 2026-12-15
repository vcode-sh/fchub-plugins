<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain;

use FChubCustomerPortal\Domain\Data\CustomerIdentity;

defined('ABSPATH') || exit;

final readonly class PortalContext
{
    public function __construct(
        public PortalLocation $location,
        public CustomerIdentity $customer,
        public RouteContext $routing,
    ) {
    }
}
