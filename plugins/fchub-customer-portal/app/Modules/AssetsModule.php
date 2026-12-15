<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Modules;

use FChubCustomerPortal\Bootstrap\ModuleContract;

defined('ABSPATH') || exit;

/** Registers the classic bridge; only embedded native views enqueue it. */
final readonly class AssetsModule implements ModuleContract
{
    public function register(): void
    {
        add_action('init', [$this, 'registerAssets']);
    }

    public function registerAssets(): void
    {
        wp_register_script(
            'fchub-cp-fluentcart-bridge',
            (string) constant('FCHUB_CP_URL') . 'blocks/dashboard/fluentcart-bridge.js',
            ['wp-hooks'],
            FCHUB_CP_VERSION,
            true,
        );
    }
}
