<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class CustomContent
{
    public function __construct(
        public string $html,
        public string $activeTab,
    ) {
    }
}
