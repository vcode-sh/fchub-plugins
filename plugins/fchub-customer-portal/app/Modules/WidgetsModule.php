<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Modules;

use FChubCustomerPortal\Blocks\WidgetBlock;
use FChubCustomerPortal\Bootstrap\ModuleContract;
use FChubCustomerPortal\Domain\Widget;

defined('ABSPATH') || exit;

/** Registers Home widgets and their shared native editor. */
final readonly class WidgetsModule implements ModuleContract
{
    public function register(): void
    {
        add_action('init', [$this, 'registerBlocks']);
    }

    public function registerBlocks(): void
    {
        wp_register_script(
            'fchub-cp-widgets-editor',
            (string) constant('FCHUB_CP_URL') . 'blocks/widgets/editor.js',
            ['wp-blocks', 'wp-block-editor', 'wp-element', 'wp-components', 'wp-i18n', 'wp-server-side-render'],
            FCHUB_CP_VERSION,
            true,
        );
        foreach (Widget::cases() as $widget) {
            register_block_type((string) constant('FCHUB_CP_PATH') . 'blocks/' . $widget->value, ['render_callback' => [WidgetBlock::class, 'render']]);
        }
    }
}
