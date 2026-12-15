<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class Profile
{
    /**
     * @param list<Address> $billing
     * @param list<Address> $shipping
     */
    private function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public array $billing,
        public array $shipping,
    ) {
    }

    public static function fromApi(Fields $f): self
    {
        return new self(
            $f->string('email'),
            $f->optionalString('first_name'),
            $f->optionalString('last_name'),
            array_map(Address::fromApi(...), $f->list('billing_address')),
            array_map(Address::fromApi(...), $f->list('shipping_address')),
        );
    }
}
