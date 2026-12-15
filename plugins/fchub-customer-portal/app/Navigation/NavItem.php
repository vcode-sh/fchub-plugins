<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Navigation;

defined('ABSPATH') || exit;

final readonly class NavItem
{
    public function __construct(
        public string $key,
        public string $label,
        public string $url,
        public string $iconHtml = '',
        public string $iconUrl = '',
        public string $cssClass = '',
    ) {
    }
}
