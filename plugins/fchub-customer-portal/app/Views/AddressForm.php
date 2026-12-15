<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\Data\{Address, AddressFormOptions, AddressType, Profile};

defined('ABSPATH') || exit;

/** Renders the complete flat record Core requires for address replacement. */
final readonly class AddressForm
{
    /** @param array<string,string> $baseLabels */
    public function render(
        AddressType $type,
        AddressFormOptions $options,
        Profile $profile,
        ?Address $address = null,
        array $baseLabels = [],
    ): string {
        $values = [
            'label' => $address === null ? '' : $address->label,
            'name' => $address === null ? trim($profile->firstName . ' ' . $profile->lastName) : $address->name,
            'email' => $address === null ? $profile->email : $address->email,
            'address_1' => $address === null ? '' : $address->address1,
            'address_2' => $address === null ? '' : $address->address2,
            'city' => $address === null ? '' : $address->city,
            'state' => $address === null ? '' : $address->state,
            'postcode' => $address === null ? '' : $address->postcode,
            'country' => $address === null ? '' : $address->country,
            'phone' => $address === null ? '' : $address->phone,
            'company_name' => $address === null ? '' : $address->companyName,
            'vat_number' => $address === null ? '' : $address->vatNumber,
            'legal_registration_id' => $address === null ? '' : $address->legalRegistrationId,
        ];
        $html = '<form ' . ActionForm::attributes($address ? 'address-edit' : 'address-create', [
            'id' => $address ? (string) $address->id : '', 'addressType' => $type->value,
            'country' => $values['country'], 'states' => $options->states,
            'stateRequired' => in_array('state', $options->required, true),
        ]) . '><fieldset data-wp-bind--disabled="state.formLocked">' . self::hidden('type', $type->value);
        if ($address) {
            $html .= self::hidden('id', (string) $address->id);
        }
        foreach ($values as $key => $value) {
            $business = in_array($key, ['company_name', 'vat_number', 'legal_registration_id'], true);
            if ($business && !in_array($key, $options->businessFields, true)) {
                $html .= self::hidden($key, $value);
                continue;
            }
            $required = in_array($key, $options->required, true) ? ' required' : '';
            $backendRequired = in_array($key, ['name', 'email', 'postcode', 'country'], true)
                || ($business && in_array($key, $options->required, true));
            $html .= '<label class="fcp-field" data-fcp-field="' . esc_attr($key) . '"'
                . ($backendRequired ? ' data-fcp-required="true"' : '')
                . (in_array($key, $options->hidden, true) ? ' hidden' : '') . '><span data-fcp-label="' . esc_attr($key) . '"'
                . ' data-fcp-default-label="' . esc_attr($baseLabels[$key] ?? $options->labels[$key]) . '">'
                . esc_html($options->labels[$key]) . '</span>';
            if ($key === 'country') {
                $html .= $this->select($key, $value, $options->countries, $required, ' data-wp-on--change="actions.countryChange"');
            } elseif ($key === 'state') {
                $listId = 'fcp-states-' . $type->value . '-' . ($address ? $address->id : 'new');
                $html .= '<input name="state" type="text" maxlength="255" value="' . esc_attr($value) . '"'
                    . ' list="' . esc_attr($listId) . '" data-wp-bind--required="context.stateRequired"' . $required . '>'
                    . '<datalist id="' . esc_attr($listId) . '">';
                foreach ($options->states as $state) {
                    $html .= '<option value="' . esc_attr($state['value']) . '">' . esc_html($state['name']) . '</option>';
                }
                $html .= '</datalist>';
            } else {
                $html .= '<input name="' . esc_attr($key) . '" type="' . ($key === 'email' ? 'email' : 'text')
                    . '" value="' . esc_attr($value) . '"'
                    . ($key === 'label' ? ' maxlength="15"' : (in_array($key, ['name', 'city', 'company_name', 'vat_number',
                        'legal_registration_id'], true) ? ' maxlength="255"' : '')) . $required . '>';
            }
            $html .= '</label>';
        }
        return $html . '</fieldset>' . ActionForm::status() . '<button type="submit" data-wp-bind--disabled="state.actionDisabled">'
            . esc_html__('Save address', 'fchub-customer-portal') . '</button></form>';
    }

    public static function hidden(string $key, string $value): string
    {
        return '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
    }

    /** @param list<array{value:string,name:string}> $options */
    private function select(string $key, string $value, array $options, string $required, string $attributes = ''): string
    {
        return '<select name="' . esc_attr($key) . '"' . $required . $attributes . '>' . $this->stateOptions($options, $value) . '</select>';
    }

    /** @param list<array{value:string,name:string}> $options */
    private function stateOptions(array $options, string $value): string
    {
        $html = '<option value="">' . esc_html__('Select an option', 'fchub-customer-portal') . '</option>';
        foreach ($options as $option) {
            $html .= '<option value="' . esc_attr($option['value']) . '"' . ($value === $option['value'] ? ' selected' : '')
                . '>' . esc_html($option['name']) . '</option>';
        }
        return $html;
    }
}
