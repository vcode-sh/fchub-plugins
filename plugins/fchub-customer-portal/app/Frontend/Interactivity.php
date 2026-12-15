<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Frontend;

use FChubCustomerPortal\Domain\{PortalContext, PortalRoute, View};
use FChubCustomerPortal\FluentCart\PortalForms;

defined('ABSPATH') || exit;

/** Bootstraps only admitted, portal-owned regions and their known read links. */
final readonly class Interactivity
{
    public static function ownedLink(): string
    {
        return ' data-wp-on--click="actions.navigate"';
    }

    public static function navigationLink(string $url, PortalContext $context): string
    {
        $base = wp_parse_url($context->location->baseUrl);
        $target = wp_parse_url($url);
        if (!is_array($base) || !is_array($target) || isset($target['user']) || isset($target['pass'])) {
            return '';
        }
        $scheme = strtolower($target['scheme'] ?? '');
        $baseScheme = strtolower($base['scheme'] ?? '');
        if (
            !in_array($scheme, ['http', 'https'], true) || $scheme !== $baseScheme
            || strtolower($base['host'] ?? '') !== strtolower($target['host'] ?? '')
            || ($base['port'] ?? ($baseScheme === 'https' ? 443 : 80)) !== ($target['port'] ?? ($scheme === 'https' ? 443 : 80))
        ) {
            return '';
        }
        $basePath = rtrim($base['path'] ?? '', '/');
        $path = $target['path'] ?? '';
        if ($path !== $basePath && !str_starts_with($path, $basePath . '/')) {
            return '';
        }
        $query = [];
        parse_str($target['query'] ?? '', $query);
        $route = PortalRoute::resolve(substr($path, strlen($basePath)), $query, $context->routing);
        return in_array($route->view, [View::FluentCart, View::Custom, View::NotFound], true) ? '' : self::ownedLink();
    }

    public static function region(string $wrapperAttributes, PortalContext $context, PortalRoute $route): string
    {
        if (in_array($route->view, [View::FluentCart, View::Custom], true)) {
            return $wrapperAttributes;
        }
        wp_interactivity_config('fchub/customer-portal', array_merge((new PortalForms())->browserConfig(), [
            'nonce' => wp_create_nonce('wp_rest'),
            'baseUrl' => $context->location->baseUrl,
        ]));
        wp_enqueue_script_module('fchub-cp-dashboard-view');
        return $wrapperAttributes . ' data-wp-interactive="fchub/customer-portal" data-wp-router-region="fchub-customer-portal"'
            . ' data-wp-init="callbacks.ready" ' . wp_interactivity_data_wp_context([
                'ready' => false, 'navigationBusy' => false, 'navigationError' => '',
            ]);
    }
}
