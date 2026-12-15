<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class CustomerIdentity
{
    public function __construct(
        public string $name,
        public string $email,
        public string $avatarUrl,
        public bool $hasSubscriptions,
    ) {
    }
}
