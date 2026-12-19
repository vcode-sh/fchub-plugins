<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Modules;

use FChubCustomerPortal\Bootstrap\ModuleContract;
use FChubCustomerPortal\FluentCart\PortalGate;

defined('ABSPATH') || exit;

/** Keeps compatibility diagnostics in the administrator's account. */
final readonly class PortalModule implements ModuleContract
{
    public function register(): void
    {
        add_action('admin_notices', [$this, 'compatibilityNotice']);
    }

    public function compatibilityNotice(): void
    {
        if (!current_user_can('manage_options') || !$this->isDiagnosticScreen()) {
            return;
        }
        $reason = $this->cachedIncompatibility();
        if ($reason !== null) {
            echo '<div class="notice notice-warning is-dismissible"><p>'
                . esc_html__('Customer Portal compatibility check failed.', 'fchub-customer-portal')
                . ' ' . esc_html($reason) . '</p></div>';
        }
    }

    private function isDiagnosticScreen(): bool
    {
        $screen = get_current_screen();
        if ($screen === null) {
            return true;
        }
        return in_array($screen->id, ['dashboard', 'plugins', 'plugins-network'], true)
            || str_contains($screen->id, 'fluent-cart');
    }

    private function cachedIncompatibility(): ?string
    {
        $fluentCartVersion = defined('FLUENTCART_VERSION') ? (string) constant('FLUENTCART_VERSION') : '';
        $pluginVersion = defined('FCHUB_CP_VERSION') ? (string) constant('FCHUB_CP_VERSION') : '';
        $key = 'fchub_cp_compat_' . md5($fluentCartVersion . '|' . $pluginVersion);
        $cached = get_transient($key);
        if (is_string($cached)) {
            return $cached === '' ? null : $cached;
        }
        $reason = PortalGate::fromRuntime()->incompatibility();
        $ttl = defined('DAY_IN_SECONDS') ? (int) constant('DAY_IN_SECONDS') : 86400;
        set_transient($key, $reason ?? '', $ttl);
        return $reason;
    }
}
