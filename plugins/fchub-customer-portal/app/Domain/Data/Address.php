<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/** A saved customer address, with the raw parts an edit form needs. */
final readonly class Address
{
    private function __construct(
        public int $id,
        public AddressType $type,
        public bool $isPrimary,
        public string $label,
        public string $name,
        public string $fullAddress,
        public string $address1,
        public string $address2,
        public string $city,
        public string $state,
        public string $postcode,
        public string $country,
        public string $phone,
        public string $email,
        public string $companyName,
        public string $vatNumber,
        public string $legalRegistrationId,
    ) {
    }

    public static function fromApi(Fields $f): self
    {
        $type = AddressType::tryFrom($f->string('type'))
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostic; escape at the HTML output boundary.
            ?? throw PortalDataError::invalid($f->context(), 'type', 'billing|shipping');

        return new self(
            $f->int('id'),
            $type,
            $f->flag('is_primary'),
            $f->optionalString('label'),
            $f->optionalString('name'),
            $f->fields('formatted_address')->optionalString('full_address'),
            $f->optionalString('address_1'),
            $f->optionalString('address_2'),
            $f->optionalString('city'),
            $f->optionalString('state'),
            $f->optionalString('postcode'),
            $f->optionalString('country'),
            $f->optionalString('phone'),
            $f->optionalString('email'),
            $f->optionalString('company_name'),
            $f->optionalString('vat_number'),
            $f->optionalString('legal_registration_id'),
        );
    }
}
