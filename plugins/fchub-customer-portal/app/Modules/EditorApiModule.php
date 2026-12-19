<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Modules;

use FChubCustomerPortal\Bootstrap\ModuleContract;
use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\PortalContext;
use FChubCustomerPortal\Domain\RouteContext;
use FChubCustomerPortal\Editor\Preview;
use FChubCustomerPortal\FluentCart\PortalGate;
use FChubCustomerPortal\Navigation\NavItem;
use FChubCustomerPortal\Navigation\NavItems;

defined('ABSPATH') || exit;

/** Registers editor-only navigation discovery and the post-permission core preview adapter. */
final class EditorApiModule implements ModuleContract
{
    private ?Preview $preview = null;

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
        add_filter('rest_dispatch_request', [$this, 'dispatchPreview'], 10, 4);
    }

    /** @param array<string, mixed> $handler */
    public function dispatchPreview(mixed $result, \WP_REST_Request $request, string $route, array $handler): mixed
    {
        if ($result !== null || $request->get_param('context') !== 'edit') {
            return $result;
        }
        $this->preview ??= new Preview(PortalGate::fromRuntime());

        return $this->preview->dispatch($result, $request, $route, $handler);
    }

    public function registerRoutes(): void
    {
        register_rest_route('fchub-customer-portal/v1', '/nav-items', [
            'methods' => 'GET',
            'permission_callback' => [$this, 'permitted'],
            'callback' => [$this, 'catalogue'],
        ]);
    }

    public function permitted(): bool
    {
        return current_user_can('edit_posts');
    }

    /** @return list<array{key: string, label: string}> */
    public function catalogue(): array
    {
        $gate = PortalGate::fromRuntime();
        $context = new PortalContext(
            $gate->location(),
            new CustomerIdentity('', '', '', false),
            new RouteContext(false, false, false, []),
        );
        return array_map(
            static fn (NavItem $item): array => ['key' => $item->key, 'label' => $item->label],
            (new NavItems($gate))->catalogue($context),
        );
    }
}
