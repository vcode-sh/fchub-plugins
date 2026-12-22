<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysGatewayCredentialFieldSection
{
    /**
     * @param string|array<string, mixed> $listenerUrlOrDiagnostics
     * @param array<string, mixed> $diagnostics
     * @return array<string, array<string, mixed>>
     */
    public static function build(string|array $listenerUrlOrDiagnostics, array $diagnostics = []): array
    {
        $presented = RedsysGatewayDiagnosticsPresenter::describe($listenerUrlOrDiagnostics, $diagnostics);

        return [
            'payment_mode' => [
                'value' => strtolower($presented['store_mode']) === 'live' ? 'live' : 'test',
                'type' => 'tabs',
                'schema' => [
                    [
                        'type' => 'tab',
                        'label' => __('Live credentials', Constants::TEXT_DOMAIN),
                        'value' => 'live',
                        'schema' => self::schemaForMode('live', $presented),
                    ],
                    [
                        'type' => 'tab',
                        'label' => __('Test credentials', Constants::TEXT_DOMAIN),
                        'value' => 'test',
                        'schema' => self::schemaForMode('test', $presented),
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, string> $presented
     * @return array<string, array<string, mixed>>
     */
    private static function schemaForMode(string $mode, array $presented): array
    {
        return [
            $mode . '_credentials_help' => [
                'value' => self::renderModeHelp($mode, $presented),
                'label' => __('Environment guide', Constants::TEXT_DOMAIN),
                'type' => 'html_attr',
            ],
            $mode . '_merchant_code' => self::textField(
                __('Merchant code (FUC)', Constants::TEXT_DOMAIN),
                self::modePlaceholder($mode, 'merchant code'),
                __('The Redsys FUC for this environment. Use the exact value from your terminal setup.', Constants::TEXT_DOMAIN)
            ),
            $mode . '_terminal' => self::textField(
                __('Terminal', Constants::TEXT_DOMAIN),
                self::modePlaceholder($mode, 'terminal'),
                __('Terminal number for this environment. Redsys expects an exact match here.', Constants::TEXT_DOMAIN)
            ),
            $mode . '_signature_key' => self::passwordField(
                __('Signature key', Constants::TEXT_DOMAIN),
                self::modePlaceholder($mode, 'signature key'),
                __(
                    'Shared secret used to sign redirects, callbacks, and REST refunds for this environment.',
                    Constants::TEXT_DOMAIN
                )
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function textField(string $translatedLabel, string $placeholder, string $helpText): array
    {
        return [
            'value' => '',
            'label' => $translatedLabel,
            'type' => 'text',
            'placeholder' => $placeholder,
            'description' => $helpText,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function passwordField(string $translatedLabel, string $placeholder, string $helpText): array
    {
        return [
            'value' => '',
            'label' => $translatedLabel,
            'type' => 'password',
            'placeholder' => $placeholder,
            'description' => $helpText,
        ];
    }

    /**
     * @param array<string, string> $presented
     */
    private static function renderModeHelp(string $mode, array $presented): string
    {
        $modeLabel = $mode === 'live' ? __('Live', Constants::TEXT_DOMAIN) : __('Test', Constants::TEXT_DOMAIN);
        $isActive = strtolower($presented['store_mode']) === $mode;

        return
            '<div class="fchub-redsys-settings-block" style="padding:12px 0;">'
            . '<p><strong>' . esc_html($modeLabel) . ':</strong> '
            . esc_html($isActive
                ? __('This is the active environment right now.', Constants::TEXT_DOMAIN)
                : __('Stored here for when FluentCart switches store mode.', Constants::TEXT_DOMAIN))
            . '</p>'
            . '<p>' . esc_html__(
                'Fill in the three values below exactly as Redsys gave them to you for this environment.',
                Constants::TEXT_DOMAIN
            ) . '</p>'
            . '</div>';
    }

    private static function modePlaceholder(string $mode, string $field): string
    {
        return match ($field) {
            'merchant code' => $mode === 'live'
                ? __('Your live Redsys FUC', Constants::TEXT_DOMAIN)
                : __('Your test Redsys FUC', Constants::TEXT_DOMAIN),
            'terminal' => $mode === 'live'
                ? __('Your live terminal number', Constants::TEXT_DOMAIN)
                : __('Your test terminal number', Constants::TEXT_DOMAIN),
            'signature key' => $mode === 'live'
                ? __('Your live Redsys signature key', Constants::TEXT_DOMAIN)
                : __('Your test Redsys signature key', Constants::TEXT_DOMAIN),
            default => '',
        };
    }
}
// phpcs:enable WordPress.WP.I18n.NonSingularStringLiteralDomain
