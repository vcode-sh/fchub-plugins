<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Blocks;

use FChubCustomerPortal\Frontend\WidgetContext;

defined('ABSPATH') || exit;

/** Renders the saved Home tree only inside the admitted dashboard's native context. */
final readonly class HomeContent
{
    public static function render(\WP_Block $block, WidgetContext $context): string
    {
        $chunks = $block->inner_content;
        // Core merges context into its protected available-context cache; isolate that mutation too.
        $home = clone $block;
        $home->context[WidgetContext::KEY] = $context;
        $home->refresh_context_dependents();
        $html = '';
        $index = 0;
        foreach ($chunks as $chunk) {
            $html .= is_string($chunk) ? $chunk : ($home->inner_blocks[$index++]?->render() ?? '');
        }
        return $html;
    }
}
