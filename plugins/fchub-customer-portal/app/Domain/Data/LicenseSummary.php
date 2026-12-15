<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class LicenseSummary
{
    private function __construct(
        public string $key,
        public string $title,
        public string $subtitle,
        public string $status,
        public string $expiration,
        public int $activationCount,
        public int $activationLimit,
    ) {
    }

    public static function fromApi(Fields $f): self
    {
        return new self(
            $f->string('license_key'),
            $f->string('title'),
            $f->optionalString('subtitle'),
            $f->string('status'),
            $f->optionalString('expiration_date'),
            $f->int('activation_count'),
            $f->int('limit'),
        );
    }
}
