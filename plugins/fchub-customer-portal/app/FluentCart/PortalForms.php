<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

use FChubCustomerPortal\Domain\Data\{AddressFormOptions, AddressType};
use FluentCart\App\Services\Localization\LocalizationManager;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;

defined('ABSPATH') || exit;

/** Converts public Core form metadata into portal-owned values. */
final class PortalForms
{
    /** @var ?list<array{value:string,name:string}> */
    private ?array $countries = null;
    /** @return array{restRoot:string,countryInfoUrl:string} */
    public function browserConfig(): array
    {
        return [
            'restRoot' => rest_url('fluent-cart/v2/customer-profile/'),
            'countryInfoUrl' => rest_url('fluent-cart/v2/checkout/get-country-info'),
        ];
    }

    public function address(string $country, AddressType $type): AddressFormOptions
    {
        $localization = LocalizationManager::getInstance();
        $labels = [
            'label' => __('Label', 'fchub-customer-portal'), 'name' => __('Name', 'fchub-customer-portal'),
            'email' => __('Email', 'fchub-customer-portal'), 'address_1' => __('Address', 'fchub-customer-portal'),
            'address_2' => __('Address line 2', 'fchub-customer-portal'), 'city' => __('City', 'fchub-customer-portal'),
            'state' => __('State', 'fchub-customer-portal'), 'postcode' => __('Postcode', 'fchub-customer-portal'),
            'country' => __('Country', 'fchub-customer-portal'), 'phone' => __('Phone', 'fchub-customer-portal'),
            'company_name' => __('Company', 'fchub-customer-portal'), 'vat_number' => __('VAT number', 'fchub-customer-portal'),
            'legal_registration_id' => __('Legal registration ID', 'fchub-customer-portal'),
        ];
        $required = ['name', 'email', 'postcode', 'country'];
        $hidden = [];
        foreach ($localization->addressLocales($country) as $key => $field) {
            if (!isset($labels[$key]) || !is_array($field)) {
                continue;
            }
            if (isset($field['label']) && is_string($field['label'])) {
                $labels[$key] = $field['label'];
            }
            if (!empty($field['required']) && !in_array($key, $required, true)) {
                $required[] = $key;
            }
            if (!empty($field['hidden']) && !in_array($key, $required, true)) {
                $hidden[] = $key;
            }
        }
        $business = [];
        if ($type === AddressType::Billing) {
            foreach (
                [
                'company_name' => [CheckoutFieldsSchema::isCompanyNameEnabled(), CheckoutFieldsSchema::isCompanyNameRequired()],
                'vat_number' => [CheckoutFieldsSchema::isVatNumberEnabled(), CheckoutFieldsSchema::isVatNumberRequired()],
                'legal_registration_id' => [CheckoutFieldsSchema::isLegalRegistrationIdEnabled(), CheckoutFieldsSchema::isLegalRegistrationIdRequired()],
                ] as $key => [$enabled, $mandatory]
            ) {
                if ($enabled) {
                    $business[] = $key;
                    if ($mandatory) {
                        $required[] = $key;
                    }
                }
            }
        }
        $this->countries ??= $this->options($localization->countriesOptions());

        return new AddressFormOptions(
            $this->countries,
            $country === '' ? [] : $this->options($localization->statesOptions($country)),
            $labels,
            $required,
            $hidden,
            $business,
        );
    }
    /** @param array<mixed> $options
     * @return list<array{value:string,name:string}>
     */
    private function options(array $options): array
    {
        $result = [];
        foreach ($options as $option) {
            if (
                is_array($option) && isset($option['value'], $option['name'])
                && (is_string($option['value']) || is_int($option['value'])) && is_string($option['name'])
            ) {
                $result[] = ['value' => (string) $option['value'], 'name' => $option['name']];
            }
        }
        return $result;
    }
}
