<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

defined('ABSPATH') || exit;

/** Shares scoped action state while inheriting readiness from the owned region. */
final readonly class ActionForm
{
    /** @param array<string, mixed> $record */
    public static function attributes(string $operation, array $record = []): string
    {
        $context = [
            'operation' => $operation, 'id' => '', 'addressType' => '',
            'busy' => false, 'error' => '', 'success' => '', 'mustReload' => false,
            'lookupBusy' => false, 'lookupError' => '', 'country' => '', 'states' => [],
            'stateRequired' => false, 'confirmation' => '',
        ];
        foreach (['id', 'addressType', 'country', 'states', 'stateRequired', 'confirmation'] as $key) {
            if (array_key_exists($key, $record)) {
                $context[$key] = $record[$key];
            }
        }
        $key = $operation . ':' . (string) $context['id'] . ':' . (string) $context['addressType'];
        return ' ' . wp_interactivity_data_wp_context($context)
            . ' data-wp-key="' . esc_attr($key) . '" data-wp-on--submit="actions.submit"'
            . ' data-wp-bind--aria-busy="context.busy" method="post"';
    }

    public static function status(): string
    {
        return '<div class="fcp-form-status" aria-live="polite">'
            . '<p hidden data-wp-bind--hidden="!context.busy">' . esc_html__('Saving…', 'fchub-customer-portal') . '</p>'
            . '<p role="alert" hidden data-wp-bind--hidden="!context.error" data-wp-text="context.error"></p>'
            . '<p hidden data-wp-bind--hidden="!context.success" data-wp-text="context.success"></p>'
            . '<p role="alert" hidden data-wp-bind--hidden="!context.lookupError" data-wp-text="context.lookupError"></p>'
            . '<p hidden data-wp-bind--hidden="!context.mustReload"><a href="">'
            . esc_html__('Reload this page to continue', 'fchub-customer-portal') . '</a></p></div>';
    }
}
