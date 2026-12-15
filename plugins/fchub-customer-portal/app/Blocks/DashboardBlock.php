<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Blocks;

use FChubCustomerPortal\FluentCart\{PortalApi, PortalGate, WpRestTransport};
use FChubCustomerPortal\Domain\{PortalContext, PortalRoute};
use FChubCustomerPortal\Frontend\{PortalRenderer, WidgetContext};
use FChubCustomerPortal\Navigation\NavItems;
use FChubCustomerPortal\Views\Frame;
use FChubCustomerPortal\Theme\ThemeTokens;

defined('ABSPATH') || exit;

/** Adapts native block rendering and its complete Global Styles tree. */
final readonly class DashboardBlock
{
    /** @param array<string, mixed> $attributes */
    public static function render(array $attributes, string $content, \WP_Block $block): string
    {
        $styles = wp_get_global_styles();
        $tokens = ThemeTokens::resolve($attributes, $styles);
        $wrapper = get_block_wrapper_attributes(['class' => 'fcp-dashboard', 'style' => ThemeTokens::inlineStyle($tokens)]);
        $context = $block->context[WidgetContext::KEY] ?? null;
        if ($context instanceof WidgetContext && $context->preview) {
            $sections = is_array($attributes['sections'] ?? null) ? $attributes['sections'] : [];
            $items = (new NavItems(new PortalGate('')))->forCustomer($context->portal, $sections);
            $body = '<p class="fcp-muted">'
                . esc_html__('Edit your Home content below. This frame uses fictional sample data.', 'fchub-customer-portal') . '</p>';
            return '<div class="fcp-editor-preview" inert>' . Frame::render(
                $context->portal,
                PortalRoute::resolve('', [], $context->portal->routing),
                $items,
                $body,
                '',
                $wrapper,
                $attributes,
            ) . '</div>';
        }
        return (new PortalRenderer(PortalGate::fromRuntime(), new PortalApi(new WpRestTransport())))
            ->render($attributes, static fn (PortalContext $portal, PortalApi $api): string => HomeContent::render(
                $block,
                new WidgetContext($portal, $api),
            ), $wrapper);
    }
}
