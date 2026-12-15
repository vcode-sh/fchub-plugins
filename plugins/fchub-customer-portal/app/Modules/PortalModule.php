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
        if (!current_user_can('manage_options')) {
            return;
        }
        $reason = PortalGate::fromRuntime()->incompatibility();
        if ($reason !== null) {
            echo '<div class="notice notice-warning is-dismissible"><p>'
                . esc_html__('Customer Portal compatibility check failed.', 'fchub-customer-portal')
                . ' ' . esc_html($reason) . '</p></div>';
        }
    }
}
