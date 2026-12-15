<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Modules;

use FChubCustomerPortal\Blocks\DashboardBlock;
use FChubCustomerPortal\Bootstrap\ModuleContract;
use FChubCustomerPortal\Frontend\WidgetContext;

defined('ABSPATH') || exit;

/** Registers the native block and its plain WordPress editor script. */
final readonly class BlocksModule implements ModuleContract
{
    public function register(): void
    {
        add_action('init', [$this, 'registerBlock']);
    }

    public function registerBlock(): void
    {
        wp_register_script(
            'fchub-cp-sections-editor',
            (string) constant('FCHUB_CP_URL') . 'blocks/dashboard/sections.js',
            [],
            FCHUB_CP_VERSION,
            true,
        );
        wp_register_script(
            'fchub-cp-dashboard-editor',
            (string) constant('FCHUB_CP_URL') . 'blocks/dashboard/editor.js',
            ['wp-blocks', 'wp-block-editor', 'wp-element', 'wp-data', 'wp-i18n', 'fchub-cp-sections-editor', 'wp-components', 'wp-api-fetch', 'wp-a11y'],
            FCHUB_CP_VERSION,
            true,
        );
        wp_register_script_module(
            'fchub-cp-dashboard-view',
            (string) constant('FCHUB_CP_URL') . 'blocks/dashboard/view.js',
            ['@wordpress/interactivity', '@wordpress/interactivity-router'],
            FCHUB_CP_VERSION,
        );
        register_block_type((string) constant('FCHUB_CP_PATH') . 'blocks/dashboard', [
            'render_callback' => [DashboardBlock::class, 'render'],
            'skip_inner_blocks' => true,
            'uses_context' => [WidgetContext::KEY],
        ]);
    }
}
