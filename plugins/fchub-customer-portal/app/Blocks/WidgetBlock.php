<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Blocks;

use FChubCustomerPortal\Domain\Data\SubscriptionSummary;
use FChubCustomerPortal\Domain\{PortalUrls, Widget};
use FChubCustomerPortal\FluentCart\{PortalApi, PortalFormatting};
use FChubCustomerPortal\Frontend\WidgetContext;
use FChubCustomerPortal\Views\{Display, WidgetView};

defined('ABSPATH') || exit;

/** Renders only within an admitted native portal context or trusted sample preview. */
final readonly class WidgetBlock
{
    private const MAX_SUBSCRIPTION_PAGES = 5;

    /** @param array<string, mixed> $attributes */
    public static function render(array $attributes, string $content, \WP_Block $block): string
    {
        $context = $block->context[WidgetContext::KEY] ?? null;
        $name = $block->parsed_block['blockName'] ?? '';
        $prefix = 'fchub-customer-portal/';
        if (!$context instanceof WidgetContext || !is_string($name) || !str_starts_with($name, $prefix)) {
            return '';
        }
        $widget = Widget::tryFrom(substr($name, strlen($prefix)));
        if ($widget === null) {
            return '';
        }
        $view = new WidgetView(new Display(new PortalFormatting()), new PortalUrls($context->portal->location->baseUrl), $context->preview);
        $count = $widget->count($attributes['count'] ?? null);
        $html = match ($widget) {
            Widget::Greeting => $view->greeting($context->portal->customer),
            Widget::ActiveSubscriptions => $view->activeSubscriptions(
                $context->portal->customer->hasSubscriptions ? self::activeSubscriptions($context->api) : []
            ),
            Widget::RecentOrders => $view->recentOrders(array_slice($context->api->orders(1, '')->items, 0, $count)),
            Widget::Downloads => $view->downloads(array_slice($context->api->downloads(1)->items, 0, $count)),
        };
        $wrapper = get_block_wrapper_attributes(['class' => 'fcp-widget fcp-card fcp-view']);
        return '<section ' . $wrapper . '>' . $html . '</section>';
    }

    /** @return list<SubscriptionSummary> */
    private static function activeSubscriptions(PortalApi $api): array
    {
        $active = [];
        $pageNumber = 1;
        do {
            $page = $api->subscriptions($pageNumber);
            foreach ($page->items as $subscription) {
                if (in_array($subscription->status, ['active', 'trialing'], true)) {
                    $active[] = $subscription;
                    if (count($active) === 3) {
                        return $active;
                    }
                }
            }
            $pageNumber++;
        } while ($page->hasNext() && $pageNumber <= self::MAX_SUBSCRIPTION_PAGES);
        return $active;
    }
}
