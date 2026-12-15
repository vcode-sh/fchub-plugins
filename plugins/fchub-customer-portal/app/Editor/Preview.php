<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Editor;

use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\PortalContext;
use FChubCustomerPortal\Domain\RouteContext;
use FChubCustomerPortal\FluentCart\PortalApi;
use FChubCustomerPortal\FluentCart\PortalGate;
use FChubCustomerPortal\Frontend\WidgetContext;
use WP_Block;
use WP_REST_Block_Renderer_Controller;
use WP_REST_Request;

defined('ABSPATH') || exit;

/** Delegates permitted core editor renders with a sample context scoped to their root. */
final readonly class Preview
{
    private const ROUTE = '/wp/v2/block-renderer/(?P<name>[a-z0-9-]+/[a-z0-9-]+)';
    private const BLOCKS = [
        'fchub-customer-portal/dashboard',
        'fchub-customer-portal/greeting',
        'fchub-customer-portal/active-subscriptions',
        'fchub-customer-portal/recent-orders',
        'fchub-customer-portal/downloads',
    ];

    /** @var \SplStack<object> */
    private \SplStack $activeDispatches;

    public function __construct(private PortalGate $gate)
    {
        $this->activeDispatches = new \SplStack();
    }

    /** @param array<string, mixed> $handler */
    public function dispatch(mixed $result, WP_REST_Request $request, string $route, array $handler): mixed
    {
        if ($result !== null || $request->get_param('context') !== 'edit') {
            return $result;
        }
        $callback = $handler['callback'] ?? null;
        $name = $request->get_param('name');
        if (
            !is_array($callback) || count($callback) !== 2
            || !($callback[0] ?? null) instanceof WP_REST_Block_Renderer_Controller
            || get_class($callback[0]) !== WP_REST_Block_Renderer_Controller::class
            || ($callback[1] ?? null) !== 'get_item'
            || ($handler['permission_callback'] ?? null) !== [$callback[0], 'get_item_permissions_check']
            || $route !== self::ROUTE || !is_string($name) || !in_array($name, self::BLOCKS, true)
            || $request->get_route() !== '/wp/v2/block-renderer/' . $name
            || !in_array($request->get_method(), ['GET', 'POST'], true)
            || !is_user_logged_in() || !current_user_can('edit_posts')
        ) {
            return $result;
        }

        $sample = new WidgetContext(
            new PortalContext(
                $this->gate->location(),
                new CustomerIdentity('Alex Sample', 'alex@example.test', '', true),
                new RouteContext(true, true, false, []),
            ),
            new PortalApi(new SampleCustomer()),
            true,
        );
        $token = new \stdClass();
        $dispatches = $this->activeDispatches;
        $consumed = false;
        $inject = static function (array $context, array $block, ?WP_Block $parent) use ($name, $sample, $dispatches, $token, &$consumed): array {
            if ($dispatches->top() === $token && !$consumed && $parent === null && ($block['blockName'] ?? null) === $name) {
                $consumed = true;
                $context[WidgetContext::KEY] = $sample;
            }
            return $context;
        };
        $dispatches->push($token);
        add_filter('render_block_context', $inject, 10, 3);
        try {
            return $callback[0]->get_item($request);
        } finally {
            remove_filter('render_block_context', $inject, 10);
            $dispatches->pop();
        }
    }
}
