<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain;

defined('ABSPATH') || exit;

/** The site facts routing depends on, gathered by the caller so routing stays pure. */
final readonly class RouteContext
{
    /** @param list<string> $customEndpoints slugs registered via `customer_portal/custom_endpoints` */
    public function __construct(
        public bool $licensesEnabled,
        public bool $reviewsEnabled,
        public bool $profileHasSections,
        public array $customEndpoints,
    ) {
    }
}
