<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\Data\{Address, AddressType, Profile};
use FChubCustomerPortal\FluentCart\PortalForms;

defined('ABSPATH') || exit;

final readonly class AddressBookView
{
    public function __construct(private PortalForms $forms)
    {
    }

    public function render(Profile $profile): string
    {
        return '<div class="fcp-grid">'
            . $this->group(AddressType::Billing, $profile->billing, $profile)
            . $this->group(AddressType::Shipping, $profile->shipping, $profile) . '</div>';
    }

    /** @param list<Address> $addresses */
    private function group(AddressType $type, array $addresses, Profile $profile): string
    {
        $billing = $type === AddressType::Billing;
        $defaultOptions = $this->forms->address('', $type);
        $html = '<section><h3>' . esc_html($billing ? __('Billing addresses', 'fchub-customer-portal')
            : __('Shipping addresses', 'fchub-customer-portal')) . '</h3>';
        if ($addresses === []) {
            $html .= '<p class="fcp-muted">' . esc_html($billing ? __('No billing addresses saved.', 'fchub-customer-portal')
                : __('No shipping addresses saved.', 'fchub-customer-portal')) . '</p>';
        }
        foreach ($addresses as $address) {
            $html .= '<article class="fcp-card"><h4>' . esc_html($address->label ?: $address->name) . '</h4>';
            if ($address->isPrimary) {
                $html .= '<p class="fcp-muted">' . esc_html__('Primary', 'fchub-customer-portal') . '</p>';
            }
            $html .= '<p>' . esc_html($address->name) . '</p><p>' . nl2br(esc_html($address->fullAddress)) . '</p><dl class="fcp-meta">';
            foreach (
                ['Company' => $address->companyName, 'VAT number' => $address->vatNumber,
                'Legal registration ID' => $address->legalRegistrationId, 'Phone' => $address->phone, 'Email' => $address->email] as $label => $value
            ) {
                if ($value !== '') {
                    $html .= Parts::meta($label, esc_html($value));
                }
            }
            $defaultLabels = $address->type === $type
                ? $defaultOptions->labels
                : $this->forms->address('', $address->type)->labels;
            $html .= '</dl><div hidden data-wp-bind--hidden="!context.ready"><details><summary>'
                . esc_html__('Edit address', 'fchub-customer-portal') . '</summary>'
                . (new AddressForm())->render(
                    $address->type,
                    $this->forms->address($address->country, $address->type),
                    $profile,
                    $address,
                    $defaultLabels,
                )
                . '</details>';
            if (!$address->isPrimary) {
                $html .= $this->action('address-primary', $address, __('Make primary', 'fchub-customer-portal'));
                if (count($profile->billing) + count($profile->shipping) > 1) {
                    $html .= $this->action('address-delete', $address, __('Delete address', 'fchub-customer-portal'));
                }
            }
            $html .= '</div></article>';
        }
        return $html . '<details hidden data-wp-bind--hidden="!context.ready"><summary>'
            . esc_html__('Add address', 'fchub-customer-portal') . '</summary>'
            . (new AddressForm())->render($type, $defaultOptions, $profile) . '</details></section>';
    }

    private function action(string $operation, Address $address, string $label): string
    {
        return '<form ' . ActionForm::attributes($operation, [
            'id' => (string) $address->id, 'addressType' => $address->type->value,
            'confirmation' => $operation === 'address-delete' ? __('Delete this saved address?', 'fchub-customer-portal') : '',
        ]) . '>' . AddressForm::hidden('addressId', (string) $address->id)
            . ($operation === 'address-primary' ? AddressForm::hidden('type', $address->type->value) : '')
            . ActionForm::status() . '<button type="submit" data-wp-bind--disabled="state.actionDisabled">'
            . esc_html($label) . '</button></form>';
    }
}
