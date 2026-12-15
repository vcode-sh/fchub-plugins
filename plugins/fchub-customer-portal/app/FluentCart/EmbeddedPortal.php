<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

use FChubCustomerPortal\Domain\PortalContext;
use FluentCart\App\Hooks\Handlers\ShortCodes\CustomerProfileHandler;
use FluentCart\App\Modules\Templating\AssetLoader;

defined('ABSPATH') || exit;

/** Mounts the native customer app inside an already-admitted portal frame. */
final readonly class EmbeddedPortal
{
    public function render(PortalContext $context): string
    {
        $configuration = wp_json_encode([
            'baseUrl' => $context->location->baseUrl,
            'licensesEnabled' => $context->routing->licensesEnabled,
            'profileHasSections' => $context->routing->profileHasSections,
            'customEndpoints' => $context->routing->customEndpoints,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        wp_add_inline_script('fchub-cp-fluentcart-bridge', 'window.fchubCustomerPortalBridge = ' . $configuration . ';', 'before');
        wp_enqueue_script('fchub-cp-fluentcart-bridge');
        AssetLoader::loadCustomerDashboardGlobalAssets();
        AssetLoader::loadCustomerDashboardAssets();

        $level = ob_get_level();
        ob_start();
        try {
            (new CustomerProfileHandler())->renderCustomerApp();
            return '<div class="fcp-fluentcart fluent-cart-customer-profile-app fct-customer-dashboard-app-container">'
                . '<div class="fct-customer-dashboard-main-content">' . (string) ob_get_contents() . '</div></div>';
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
