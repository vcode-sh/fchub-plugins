<?php

namespace FChubFakturownia\Checkout;

defined('ABSPATH') || exit;

use FChubFakturownia\Integration\FakturowniaSettings;

class CheckoutFields
{
    /**
     * Register checkout field hooks
     */
    public static function register(): void
    {
        if (!FakturowniaSettings::isNipToggleEnabled()) {
            return;
        }

        add_filter('fluent_cart/checkout_page_name_fields_schema', [self::class, 'addNipFields'], 20, 2);
        add_action('wp_enqueue_scripts', [self::class, 'enqueueCheckoutScript']);
        add_filter('fluent_cart/checkout/validate_data', [self::class, 'validateCheckoutNip'], 20, 2);
    }

    /**
     * Add NIP text field to checkout personal info section.
     * FluentCart's checkout Vue only renders 'text' and 'email' types,
     * so the toggle checkbox is injected via JS instead.
     */
    public static function addNipFields($fields, $args = []): array
    {
        $fields['billing_nip'] = [
            'name'         => 'billing_nip',
            'id'           => 'billing_nip',
            'type'         => 'text',
            'data-type'    => 'text',
            'label'        => '',
            'required'     => '',
            'placeholder'  => esc_attr__('NIP (Tax ID)', 'fchub-fakturownia'),
            'aria-label'   => esc_attr__('NIP Tax Identification Number', 'fchub-fakturownia'),
            'autocomplete' => 'off',
            'value'        => '',
            'wrapper_class' => 'fchub-nip-field-wrapper',
        ];

        return $fields;
    }

    /**
     * Enqueue checkout JS for toggle behavior
     */
    public static function enqueueCheckoutScript(): void
    {
        if (!self::isCheckoutPage()) {
            return;
        }

        wp_register_script(
            'fchub-fakturownia-checkout',
            FCHUB_FAKTUROWNIA_URL . 'assets/checkout.js',
            [],
            FCHUB_FAKTUROWNIA_VERSION,
            true
        );
        wp_localize_script('fchub-fakturownia-checkout', 'FCHubFakturowniaCheckout', [
            'toggleLabel' => __('I want a company invoice', 'fchub-fakturownia'),
        ]);
        wp_enqueue_script('fchub-fakturownia-checkout');
    }

    /**
     * Check if current page renders FluentCart checkout.
     */
    private static function isCheckoutPage(): bool
    {
        if (is_admin()) {
            return false;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only checkout route detection.
        $fcRoute = isset($_GET['fluent-cart'])
            ? sanitize_key(wp_unslash((string) $_GET['fluent-cart']))
            : '';
        if (
            isset($_GET['fct_cart_hash'])
            || in_array($fcRoute, ['custom_checkout', 'modal_checkout', 'instant_checkout'], true)
        ) {
            return true;
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if (
            class_exists('\FluentCart\App\Services\TemplateService')
            && \FluentCart\App\Services\TemplateService::getCurrentFcPageType() === 'checkout'
        ) {
            return true;
        }

        if (class_exists('\FluentCart\Api\StoreSettings') && function_exists('is_page')) {
            $checkoutPageId = (int) (new \FluentCart\Api\StoreSettings())->getCheckoutPageId();
            if ($checkoutPageId > 0 && is_page($checkoutPageId)) {
                return true;
            }
        }

        global $post;
        if ($post instanceof \WP_Post) {
            if (function_exists('has_shortcode') && has_shortcode((string) $post->post_content, 'fluent_cart_checkout')) {
                return true;
            }
            if (function_exists('has_block') && has_block('fluent-cart/checkout', $post)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate Polish NIP or EU VAT number at checkout.
     * FluentCart passes ['data' => $formData, 'cart' => $cart] as second arg.
     */
    public static function validateCheckoutNip($errors, $data): mixed
    {
        // FluentCart wraps checkout data: $data = ['data' => [...], 'cart' => [...]]
        $formData = $data['data'] ?? $data;
        $nip = $formData['billing_nip'] ?? '';
        if (empty($nip)) {
            return $errors;
        }

        if (!self::isValidTaxId((string) $nip)) {
            if (is_wp_error($errors)) {
                $errors->add('billing_nip', __('Invalid NIP (Tax ID). Please check the number.', 'fchub-fakturownia'));
            } else {
                $errors = new \WP_Error('billing_nip', __('Invalid NIP (Tax ID). Please check the number.', 'fchub-fakturownia'));
            }
        }

        return $errors;
    }

    /**
     * Validate either a Polish NIP (with optional PL prefix) or an EU VAT ID.
     */
    public static function isValidTaxId(string $taxId): bool
    {
        $normalized = strtoupper((string) preg_replace('/[\s\-]+/', '', trim($taxId)));
        if ($normalized === '') {
            return false;
        }

        if (str_starts_with($normalized, 'PL')) {
            return self::validateNip(substr($normalized, 2));
        }

        if (preg_match('/^[A-Z]{2}/', $normalized) === 1) {
            return self::validateEuVat($normalized);
        }

        return self::validateNip($taxId);
    }

    /**
     * Validate non-PL EU VAT number format by member-state prefix.
     */
    public static function validateEuVat(string $vatId): bool
    {
        $normalized = strtoupper((string) preg_replace('/[\s\-]+/', '', trim($vatId)));

        $patterns = [
            'AT' => '/^ATU\d{8}$/',
            'BE' => '/^BE[01]\d{9}$/',
            'BG' => '/^BG\d{9,10}$/',
            'CY' => '/^CY\d{8}[A-Z]$/',
            'CZ' => '/^CZ\d{8,10}$/',
            'DE' => '/^DE\d{9}$/',
            'DK' => '/^DK\d{8}$/',
            'EE' => '/^EE\d{9}$/',
            'EL' => '/^EL\d{9}$/',
            'ES' => '/^ES[A-Z0-9]\d{7}[A-Z0-9]$/',
            'FI' => '/^FI\d{8}$/',
            'FR' => '/^FR[A-Z0-9]{2}\d{9}$/',
            'HR' => '/^HR\d{11}$/',
            'HU' => '/^HU\d{8}$/',
            'IE' => '/^IE(?:\d{7}[A-Z]{1,2}|\d[A-Z+*]\d{5}[A-Z])$/',
            'IT' => '/^IT\d{11}$/',
            'LT' => '/^LT(?:\d{9}|\d{12})$/',
            'LU' => '/^LU\d{8}$/',
            'LV' => '/^LV\d{11}$/',
            'MT' => '/^MT\d{8}$/',
            'NL' => '/^NL\d{9}B\d{2}$/',
            'PT' => '/^PT\d{9}$/',
            'RO' => '/^RO\d{2,10}$/',
            'SE' => '/^SE\d{12}$/',
            'SI' => '/^SI\d{8}$/',
            'SK' => '/^SK\d{10}$/',
        ];

        $prefix = substr($normalized, 0, 2);
        if (!isset($patterns[$prefix])) {
            return false;
        }

        return preg_match($patterns[$prefix], $normalized) === 1;
    }

    /**
     * Validate Polish NIP checksum
     */
    public static function validateNip(string $nip): bool
    {
        $nip = preg_replace('/[^0-9]/', '', $nip);

        if (strlen($nip) !== 10) {
            return false;
        }

        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;

        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $nip[$i] * $weights[$i];
        }

        $checkDigit = $sum % 11;

        // Mod-11 = 10 means the NIP is invalid (no valid check digit exists)
        if ($checkDigit === 10) {
            return false;
        }

        return $checkDigit === (int) $nip[9];
    }
}
