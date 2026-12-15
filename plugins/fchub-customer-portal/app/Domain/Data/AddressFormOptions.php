<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class AddressFormOptions
{
    /**
     * @param list<array{value:string,name:string}> $countries
     * @param list<array{value:string,name:string}> $states
     * @param array<string,string> $labels
     * @param list<string> $required
     * @param list<string> $hidden
     * @param list<string> $businessFields
     */
    public function __construct(
        public array $countries,
        public array $states,
        public array $labels,
        public array $required,
        public array $hidden,
        public array $businessFields,
    ) {
    }
}
