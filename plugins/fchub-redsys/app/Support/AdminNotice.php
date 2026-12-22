<?php

declare(strict_types=1);

namespace FChubRedsys\Support;

use FChubRedsys\Gateway\RedsysSettings;
use FChubRedsys\Gateway\RedsysSettingsSelfCheck;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class AdminNotice
{
    public function __construct(
        private readonly ?RedsysSettings $settings = null,
        private readonly ?RedsysSettingsSelfCheck $settingsSelfCheck = null
    ) {
    }

    public function renderMissingFluentCart(): void
    {
        if (!function_exists('current_user_can')) {
            return;
        }

        if (!defined('FLUENTCART_VERSION')) {
            if (!current_user_can('activate_plugins')) {
                return;
            }

            $this->renderErrorNotice(
                __('FCHub Redsys requires FluentCart to be installed and activated.', Constants::TEXT_DOMAIN)
            );

            return;
        }

        if (!current_user_can('manage_options') && !current_user_can('activate_plugins')) {
            return;
        }

        if ($this->settings === null && !class_exists(\FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings::class)) {
            return;
        }

        $settings = $this->settings ?? new RedsysSettings();

        if (!$settings->isActive()) {
            return;
        }

        $settingsSelfCheck = $this->settingsSelfCheck ?? new RedsysSettingsSelfCheck($settings);
        $report = $settingsSelfCheck->inspect();
        $missingCredentialFields = $report->getMissingCredentialFields();

        if ($missingCredentialFields === []) {
            return;
        }

        $fieldLabels = array_map([$this, 'formatSettingLabel'], array_values(array_unique($missingCredentialFields)));

        /* translators: 1: active store mode, 2: comma-separated list of missing credential labels. */
        $message = __(
            'FCHub Redsys is active in %1$s mode, but the following credentials are missing: %2$s.',
            Constants::TEXT_DOMAIN
        );

        $this->renderErrorNotice(sprintf(
            $message,
            ucfirst($report->getMode()),
            implode(', ', $fieldLabels)
        ));
    }

    private function renderErrorNotice(string $message): void
    {
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($message));
    }

    private function formatSettingLabel(string $settingKey): string
    {
        return match ($settingKey) {
            'test_merchant_code', 'live_merchant_code' => __('merchant code', Constants::TEXT_DOMAIN),
            'test_terminal', 'live_terminal' => __('terminal', Constants::TEXT_DOMAIN),
            'test_signature_key', 'live_signature_key' => __('signature key', Constants::TEXT_DOMAIN),
            default => str_replace('_', ' ', $settingKey),
        };
    }
}
// phpcs:enable WordPress.WP.I18n.NonSingularStringLiteralDomain
