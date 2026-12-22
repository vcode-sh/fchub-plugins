<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysGatewayNoticeFieldSection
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
            'notice' => [
                'value' => self::renderStoreModeNotice($presented['store_mode']),
                'label' => __('Store Mode notice', Constants::TEXT_DOMAIN),
                'type' => 'notice',
            ],
        ];
    }

    /**
     * @param string|array<string, mixed> $listenerUrlOrDiagnostics
     * @param array<string, mixed> $diagnostics
     * @return array<string, array<string, mixed>>
     */
    public static function buildDiagnosticsOnly(string|array $listenerUrlOrDiagnostics, array $diagnostics = []): array
    {
        $presented = RedsysGatewayDiagnosticsPresenter::describe($listenerUrlOrDiagnostics, $diagnostics);

        return [
            'gateway_diagnostics' => self::htmlField(
                __('Advanced diagnostics', Constants::TEXT_DOMAIN),
                self::renderDiagnostics($presented)
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function htmlField(string $translatedLabel, string $value): array
    {
        return [
            'value' => $value,
            'label' => $translatedLabel,
            'type' => 'html_attr',
        ];
    }

    private static function renderStoreModeNotice(string $storeMode): string
    {
        /* translators: %s: current FluentCart store mode, for example live or test. */
        $message = __(
            'FluentCart is currently in %s mode. Fill in the matching Redsys credentials below.',
            Constants::TEXT_DOMAIN
        );

        return
            '<div class="fchub-redsys-settings-notice" style="margin-top:16px;">'
            . '<p style="margin:0;">'
            . esc_html(sprintf($message, $storeMode))
            . '</p>'
            . '</div>';
    }

    /**
     * @param array<string, string> $presented
     */
    private static function renderDiagnostics(array $presented): string
    {
        return
            '<div class="fchub-redsys-settings-block" style="padding:12px 0;">'
            . '<p>' . esc_html__(
                'Use these details when checking callbacks, endpoints, or sandbox responses.',
                Constants::TEXT_DOMAIN
            ) . '</p>'
            . '<p><strong>' . esc_html__('Current mode', Constants::TEXT_DOMAIN) . ':</strong> '
            . esc_html($presented['store_mode']) . '</p>'
            . '<p><strong>' . esc_html__('Redirect endpoint', Constants::TEXT_DOMAIN) . ':</strong> '
            . '<code class="copyable-content" data-copy="' . esc_attr($presented['redirect_endpoint']) . '">'
            . esc_html($presented['redirect_endpoint'])
            . '</code></p>'
            . '<p><strong>' . esc_html__('REST endpoint', Constants::TEXT_DOMAIN) . ':</strong> '
            . '<code class="copyable-content" data-copy="' . esc_attr($presented['rest_endpoint']) . '">'
            . esc_html($presented['rest_endpoint'])
            . '</code></p>'
            . '<p><strong>' . esc_html__('Callback uses HTTPS', Constants::TEXT_DOMAIN) . ':</strong> '
            . esc_html($presented['callback_https']) . '</p>'
            . '<p><strong>' . esc_html__('Latest callback notification', Constants::TEXT_DOMAIN) . ':</strong> '
            . esc_html($presented['latest_notification']) . '</p>'
            . '<p><strong>' . esc_html__('Latest gateway error', Constants::TEXT_DOMAIN) . ':</strong> '
            . esc_html($presented['latest_error']) . '</p>'
            . '</div>';
    }
}
// phpcs:enable WordPress.WP.I18n.NonSingularStringLiteralDomain
