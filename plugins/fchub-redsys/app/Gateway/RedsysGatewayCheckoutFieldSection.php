<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysGatewayCheckoutFieldSection
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function build(): array
    {
        return [
            'checkout_settings_intro' => [
                'value' => self::renderCheckoutIntro(),
                'label' => __('Checkout settings intro', Constants::TEXT_DOMAIN),
                'type' => 'html_attr',
            ],
            'enable_refunds' => [
                'value' => 'no',
                'label' => __('Enable Redsys refunds', Constants::TEXT_DOMAIN),
                'type' => 'select',
                'options' => self::yesNoOptions(),
                'description' => __(
                    'Enable this only when the Redsys terminal supports refunds and you want FluentCart to send them.',
                    Constants::TEXT_DOMAIN
                ),
            ],
            'enable_recurring' => [
                'value' => 'no',
                'label' => __('Prepare recurring payments', Constants::TEXT_DOMAIN),
                'type' => 'select',
                'options' => self::yesNoOptions(),
                'description' => self::recurringHelpText(),
            ],
        ];
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private static function yesNoOptions(): array
    {
        return [
            [
                'label' => __('Yes', Constants::TEXT_DOMAIN),
                'value' => 'yes',
            ],
            [
                'label' => __('No', Constants::TEXT_DOMAIN),
                'value' => 'no',
            ],
        ];
    }

    private static function recurringHelpText(): string
    {
        return __('Enable only when the Redsys terminal supports COF/MIT recurring charges.', Constants::TEXT_DOMAIN)
            . ' '
            . __('FluentCart will schedule merchant-initiated renewals from the original payment context.', Constants::TEXT_DOMAIN);
    }

    private static function renderCheckoutIntro(): string
    {
        return
            '<div class="fchub-redsys-settings-block" style="padding:12px 0;">'
            . '<p>' . esc_html__(
                'These options control what customers see at checkout and which Redsys features FluentCart is allowed to use.',
                Constants::TEXT_DOMAIN
            ) . '</p>'
            . '</div>';
    }
}
// phpcs:enable WordPress.WP.I18n.NonSingularStringLiteralDomain
