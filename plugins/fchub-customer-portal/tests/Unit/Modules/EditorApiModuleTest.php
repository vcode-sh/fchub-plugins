<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Modules;

use FChubCustomerPortal\Modules\EditorApiModule;
use FluentCart\Api\Resource\CustomerResource;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/stubs/editor.php';

final class EditorApiModuleTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['fchub_cp_test_actions'], $GLOBALS['fchub_cp_test_filters'], $GLOBALS['fchub_cp_test_filter_registration'], $GLOBALS['fchub_cp_test_rest_routes'], $GLOBALS['fchub_cp_test_capabilities']);
    }

    public function testRegisteredCatalogueIsEditorOnlyAndProjectsExtensionKeysAndLabels(): void
    {
        CustomerResource::$linkCalls = [];
        $module = new EditorApiModule();
        $module->register();
        self::assertSame([10, 4], $GLOBALS['fchub_cp_test_filter_registration']['rest_dispatch_request'][0]);
        do_action('rest_api_init');
        $route = $GLOBALS['fchub_cp_test_rest_routes']['fchub-customer-portal/v1/nav-items'];
        self::assertSame('GET', $route['methods']);
        $GLOBALS['fchub_cp_test_capabilities']['edit_posts'] = false;
        self::assertFalse(($route['permission_callback'])());
        $GLOBALS['fchub_cp_test_capabilities']['edit_posts'] = true;
        self::assertTrue(($route['permission_callback'])());
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/global_customer_menu_items'][] = static fn (array $items): array => $items + [
            'support' => ['label' => 'Support', 'link' => 'https://example.test/help', 'icon_svg' => '<svg>private</svg>', 'private' => 'do not expose'],
        ];
        $items = ($route['callback'])();
        self::assertSame(['dashboard', 'purchase-history', 'subscriptions', 'licenses', 'downloads', 'reviews', 'profile', 'support'], array_column($items, 'key'));
        self::assertSame(['key' => 'support', 'label' => 'Support'], $items[7]);
        foreach ($items as $item) {
            self::assertSame(['key', 'label'], array_keys($item));
        }
        self::assertSame([], CustomerResource::$linkCalls);
        self::assertSame($items, ($route['callback'])());
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/global_customer_menu_items'][] = static fn (array $menu): array => $menu + [
            'new-extension' => ['label' => 'New extension', 'link' => 'https://example.test/new'],
        ];
        self::assertSame(['key' => 'new-extension', 'label' => 'New extension'], ($route['callback'])()[8]);
    }

    public function testDispatchPreviewSkipsNonEditRequestsAndDelegatesPermittedEditPreview(): void
    {
        $module = new EditorApiModule();
        $route = '/wp/v2/block-renderer/(?P<name>[a-z0-9-]+/[a-z0-9-]+)';
        $capturedContext = null;
        $controller = new \WP_REST_Block_Renderer_Controller(static function (\WP_REST_Request $req) use (&$capturedContext): array {
            $capturedContext = apply_filters('render_block_context', [], ['blockName' => 'fchub-customer-portal/greeting'], null);
            return ['rendered' => '<section>preview</section>'];
        });
        $handler = [
            'callback' => [$controller, 'get_item'],
            'permission_callback' => [$controller, 'get_item_permissions_check'],
        ];

        // Non-edit request short-circuits without invoking controller
        $viewRequest = new \WP_REST_Request('GET', '/wp/v2/block-renderer/fchub-customer-portal/greeting');
        $viewRequest->set_param('context', 'view');
        $viewRequest->set_param('name', 'fchub-customer-portal/greeting');
        self::assertNull($module->dispatchPreview(null, $viewRequest, $route, $handler));
        self::assertSame(0, $controller->calls);

        // Pre-existing result short-circuits without invoking controller
        $editRequest = new \WP_REST_Request('GET', '/wp/v2/block-renderer/fchub-customer-portal/greeting');
        $editRequest->set_param('context', 'edit');
        $editRequest->set_param('name', 'fchub-customer-portal/greeting');
        self::assertSame(['rendered' => 'already'], $module->dispatchPreview(['rendered' => 'already'], $editRequest, $route, $handler));
        self::assertSame(0, $controller->calls);

        // Permitted edit request delegates to Preview and injects sample WidgetContext
        $GLOBALS['fchub_cp_test_user_id'] = 7;
        $GLOBALS['fchub_cp_test_capabilities']['edit_posts'] = true;
        try {
            $response = $module->dispatchPreview(null, $editRequest, $route, $handler);
            self::assertSame(['rendered' => '<section>preview</section>'], $response);
            self::assertSame(1, $controller->calls);
            self::assertInstanceOf(
                \FChubCustomerPortal\Frontend\WidgetContext::class,
                $capturedContext[\FChubCustomerPortal\Frontend\WidgetContext::KEY] ?? null
            );
            self::assertTrue($capturedContext[\FChubCustomerPortal\Frontend\WidgetContext::KEY]->preview);
        } finally {
            unset($GLOBALS['fchub_cp_test_user_id']);
        }
    }
}
