<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\Data\Profile;
use FChubCustomerPortal\FluentCart\PortalForms;

defined('ABSPATH') || exit;

final readonly class ProfileView
{
    public function __construct(private PortalForms $forms)
    {
    }

    public function render(Profile $profile): string
    {
        $html = '<section class="fcp-view">' . Parts::heading(__('Profile', 'fchub-customer-portal')) . '<dl class="fcp-meta">'
            . Parts::meta(__('Name', 'fchub-customer-portal'), esc_html(trim($profile->firstName . ' ' . $profile->lastName) ?: '—'))
            . Parts::meta(__('Email', 'fchub-customer-portal'), esc_html($profile->email)) . '</dl>'
            . '<details hidden data-wp-bind--hidden="!context.ready"><summary>' . esc_html__('Edit name', 'fchub-customer-portal')
            . '</summary><form ' . ActionForm::attributes('profile') . '><fieldset data-wp-bind--disabled="state.formLocked">';
        foreach (
            ['first_name' => [__('First name', 'fchub-customer-portal'), $profile->firstName],
            'last_name' => [__('Last name', 'fchub-customer-portal'), $profile->lastName],
            'email' => [__('Email', 'fchub-customer-portal'), $profile->email]] as $key => [$label, $value]
        ) {
            $html .= '<label class="fcp-field"><span>' . esc_html($label) . '</span><input name="' . esc_attr($key)
                . '" type="' . ($key === 'email' ? 'email' : 'text') . '" maxlength="255" value="' . esc_attr($value) . '"'
                . ($key === 'email' ? ' readonly required' : '') . '></label>';
        }
        return $html . '</fieldset>' . ActionForm::status() . '<button type="submit" data-wp-bind--disabled="state.actionDisabled">'
            . esc_html__('Save name', 'fchub-customer-portal') . '</button></form></details><noscript><p>'
            . esc_html__('Enable JavaScript to edit your name and saved addresses.', 'fchub-customer-portal') . '</p></noscript>'
            . (new AddressBookView($this->forms))->render($profile) . '</section>';
    }
}
