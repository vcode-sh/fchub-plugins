<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain;

defined('ABSPATH') || exit;

final readonly class PortalLocation
{
    public function __construct(
        public int $pageId,
        public string $baseUrl,
        public string $shopUrl,
        public string $relativePath,
        public bool $isProfilePage,
    ) {
    }
}
