<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Views;

use FChubCustomerPortal\Domain\Data\{AddressType, Fields, Profile};
use FChubCustomerPortal\FluentCart\PortalForms;
use FChubCustomerPortal\Tests\Support\ApiFixtures;
use FChubCustomerPortal\Views\ProfileView;
use FluentCart\App\Services\Localization\LocalizationManager;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use PHPUnit\Framework\TestCase;

final class ProfileFormsTest extends TestCase
{
    public function testLocaleCannotHideBackendRequiredFieldsAndBusinessRequirementsStayBillingOnly(): void
    {
        LocalizationManager::$locale = ['postcode' => ['hidden' => true, 'required' => false], 'state' => ['label' => 'County', 'hidden' => true]];
        CheckoutFieldsSchema::$enabled = ['legal_registration_id'];
        CheckoutFieldsSchema::$required = ['legal_registration_id'];
        try {
            $forms = new PortalForms();
            $options = $forms->address('GB', AddressType::Billing);
            self::assertContains('postcode', $options->required);
            self::assertNotContains('postcode', $options->hidden);
            self::assertContains('state', $options->hidden);
            self::assertSame('County', $options->labels['state']);
            self::assertContains('legal_registration_id', $options->required);
            self::assertSame([], $forms->address('GB', AddressType::Shipping)->businessFields);
            self::assertNotContains('legal_registration_id', $forms->address('GB', AddressType::Shipping)->required);
        } finally {
            LocalizationManager::$locale = [];
            CheckoutFieldsSchema::$enabled = CheckoutFieldsSchema::$required = [];
        }
    }

    public function testPrimaryAndDeleteActionsUseOwnedTypeAndExplicitConfirmation(): void
    {
        $raw = ApiFixtures::profile()['data'];
        $raw['shipping_address'][0]['id'] = 72;
        $raw['shipping_address'][0]['is_primary'] = '0';
        $html = (new ProfileView(new PortalForms()))->render(Profile::fromApi(Fields::of($raw, 'profile')));
        self::assertStringContainsString('address-primary:72:shipping', $html);
        self::assertStringContainsString('address-delete:72:shipping', $html);
        self::assertStringContainsString('Delete this saved address?', html_entity_decode($html));
        self::assertStringContainsString('name="addressId" value="72"', $html);
        $raw['shipping_address'][0]['is_primary'] = '1';
        $primary = (new ProfileView(new PortalForms()))->render(Profile::fromApi(Fields::of($raw, 'profile')));
        self::assertStringNotContainsString('address-delete:72:shipping', $primary);
        self::assertStringNotContainsString('address-primary:72:shipping', $primary);
    }

    public function testBrowserUrlsUseConfiguredRestRoot(): void
    {
        $GLOBALS['fchub_cp_test_rest_root'] = 'https://example.test/nested/wp-json/';
        try {
            self::assertSame([
                'restRoot' => 'https://example.test/nested/wp-json/fluent-cart/v2/customer-profile/',
                'countryInfoUrl' => 'https://example.test/nested/wp-json/fluent-cart/v2/checkout/get-country-info',
            ], (new PortalForms())->browserConfig());
        } finally {
            unset($GLOBALS['fchub_cp_test_rest_root']);
        }
    }

    public function testFormsPreserveCompleteRecordsAndReadonlyEmailWithoutExposingOwnershipControls(): void
    {
        $raw = ApiFixtures::profile()['data'];
        $raw['billing_address'][0]['legal_registration_id'] = 'REG <one>';
        $raw['billing_address'][0]['state'] = 'Custom county';
        $profile = Profile::fromApi(Fields::of($raw, 'profile'));
        LocalizationManager::$states = [['value' => 'CA', 'name' => 'California']];
        try {
            $html = (new ProfileView(new PortalForms()))->render($profile);
        } finally {
            LocalizationManager::$states = [];
        }
        self::assertStringContainsString('<datalist', $html);
        self::assertStringContainsString('<option value="CA">California</option>', $html);
        self::assertSame('REG <one>', $profile->billing[0]->legalRegistrationId);
        self::assertStringContainsString('name="email" type="email" maxlength="255" value="' . $profile->email . '" readonly required', $html);
        self::assertStringContainsString('name="legal_registration_id" value="REG &lt;one&gt;"', $html);
        self::assertStringContainsString('value="Custom county"', $html);
        self::assertStringContainsString('maxlength="15"', $html);
        foreach (['customer_id', 'user_id', 'is_primary', 'status', 'password'] as $forbidden) {
            self::assertStringNotContainsString('name="' . $forbidden . '"', $html);
        }
        foreach (['label', 'name', 'email', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone', 'company_name', 'vat_number', 'legal_registration_id'] as $field) {
            self::assertStringContainsString('name="' . $field . '"', $html);
        }
    }
    public function testNumericCoreStateCodesRemainAvailableAsStringOptions(): void
    {
        $previous = LocalizationManager::$states;
        LocalizationManager::$states = [
            ['value' => 81, 'name' => 'Baker Island'],
            ['value' => '84', 'name' => 'Howland Island'],
        ];
        try {
            self::assertSame([
                ['value' => '81', 'name' => 'Baker Island'],
                ['value' => '84', 'name' => 'Howland Island'],
            ], (new PortalForms())->address('UM', AddressType::Billing)->states);
        } finally {
            LocalizationManager::$states = $previous;
        }
    }

    public function testCountriesOptionsAreMemoizedAcrossAddressBookRender(): void
    {
        $raw = ApiFixtures::profile()['data'];
        $raw['billing_address'][] = array_replace($raw['billing_address'][0], ['id' => 99, 'is_primary' => '0']);
        $profile = Profile::fromApi(Fields::of($raw, 'profile'));

        LocalizationManager::$countriesCalls = 0;
        (new ProfileView(new PortalForms()))->render($profile);

        self::assertSame(1, LocalizationManager::$countriesCalls);
    }
}
