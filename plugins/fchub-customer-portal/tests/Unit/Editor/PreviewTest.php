<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Editor;

use FChubCustomerPortal\Editor\Preview;
use FChubCustomerPortal\FluentCart\PortalGate;
use FChubCustomerPortal\Frontend\WidgetContext;
use FluentCart\Api\Resource\CustomerResource;
use PHPUnit\Framework\TestCase;
use WP_REST_Block_Renderer_Controller;
use WP_REST_Request;

require_once dirname(__DIR__, 2) . '/stubs/editor.php';

final class PreviewTest extends TestCase
{
    private const ROUTE = '/wp/v2/block-renderer/(?P<name>[a-z0-9-]+/[a-z0-9-]+)';

    protected function setUp(): void
    {
        $GLOBALS['fchub_cp_test_user_id'] = 7;
        $GLOBALS['fchub_cp_test_capabilities']['edit_posts'] = true;
        CustomerResource::$linkCalls = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['fchub_cp_test_user_id'], $GLOBALS['fchub_cp_test_capabilities'], $GLOBALS['fchub_cp_test_filters'], $GLOBALS['fchub_cp_test_filter_registration']);
    }

    public function testEveryAllowedCoreEditRequestGetsOneRootOnlySampleContext(): void
    {
        foreach (['dashboard', 'greeting', 'active-subscriptions', 'recent-orders', 'downloads'] as $slug) {
            foreach (['GET', 'POST'] as $method) {
                $name = 'fchub-customer-portal/' . $slug;
                $controller = new WP_REST_Block_Renderer_Controller(static function () use ($name): object {
                    self::assertSame([], apply_filters('render_block_context', [], ['blockName' => 'core/group'], null));
                    self::assertSame([], apply_filters('render_block_context', [], ['blockName' => $name], new \WP_Block()));
                    $context = apply_filters('render_block_context', ['retained' => 'yes'], ['blockName' => $name], null);
                    self::assertSame('yes', $context['retained']);
                    $sample = $context[WidgetContext::KEY];
                    self::assertInstanceOf(WidgetContext::class, $sample);
                    self::assertTrue($sample->preview);
                    self::assertSame('Alex Sample', $sample->portal->customer->name);
                    self::assertNotEmpty($sample->api->orders(1, '')->items);
                    self::assertSame([], apply_filters('render_block_context', [], ['blockName' => $name], null));
                    return (object) ['rendered' => 'core response'];
                });
                $response = $this->preview()->dispatch(null, $this->request($name, $method), self::ROUTE, $this->handler($controller));
                self::assertSame('core response', $response->rendered);
                self::assertSame(1, $controller->calls);
                self::assertEmpty($GLOBALS['fchub_cp_test_filters']['render_block_context']);
            }
        }
        self::assertSame([], CustomerResource::$linkCalls);
    }

    public function testRejectedRequestsAndExistingResultsNeverInvokeCoreOrInstallScope(): void
    {
        $name = 'fchub-customer-portal/dashboard';
        $controller = new WP_REST_Block_Renderer_Controller(static fn () => 'unexpected');
        $valid = $this->handler($controller);
        $cases = [
            [$this->request($name, 'PUT'), self::ROUTE, $valid],
            [$this->request($name, 'GET', 'view'), self::ROUTE, $valid],
            [$this->request('fchub-customer-portal/unknown'), self::ROUTE, $valid],
            [$this->request($name, 'GET', 'edit', '/frontend'), self::ROUTE, $valid],
            [$this->request($name, 'GET', 'edit', '/wp/v2/block-renderer/fchub-customer-portal/downloads'), self::ROUTE, $valid],
            [$this->request($name), '/different/route', $valid],
            [$this->request($name), self::ROUTE, ['callback' => [$controller, 'get_item']]],
            [$this->request($name), self::ROUTE, ['callback' => [$controller, 'get_item'], 'permission_callback' => static fn () => true]],
            [$this->request($name), self::ROUTE, ['callback' => [$controller, 'other']]],
            [$this->request($name), self::ROUTE, ['callback' => static fn () => 'spoof']],
        ];
        $subclass = new class (static fn () => 'spoof') extends WP_REST_Block_Renderer_Controller {};
        $cases[] = [$this->request($name), self::ROUTE, $this->handler($subclass)];
        foreach ($cases as [$request, $route, $handler]) {
            self::assertNull($this->preview()->dispatch(null, $request, $route, $handler));
        }
        foreach ([false, '', 0, (object) ['existing' => true]] as $existing) {
            self::assertSame($existing, $this->preview()->dispatch($existing, $this->request($name), self::ROUTE, $valid));
        }
        $GLOBALS['fchub_cp_test_capabilities']['edit_posts'] = false;
        self::assertNull($this->preview()->dispatch(null, $this->request($name), self::ROUTE, $valid));
        $GLOBALS['fchub_cp_test_capabilities']['edit_posts'] = true;
        $GLOBALS['fchub_cp_test_user_id'] = 0;
        self::assertNull($this->preview()->dispatch(null, $this->request($name), self::ROUTE, $valid));
        self::assertSame(0, $controller->calls);
        self::assertArrayNotHasKey('render_block_context', $GLOBALS['fchub_cp_test_filters'] ?? []);
        self::assertSame([], CustomerResource::$linkCalls);
        self::assertSame([], apply_filters('render_block_context', [], ['blockName' => $name, 'attrs' => ['preview' => true]], null));
    }

    public function testNestedDispatchAndExceptionsRestoreExistingFilters(): void
    {
        $name = 'fchub-customer-portal/dashboard';
        $existing = static fn (array $context): array => $context + ['existing' => true];
        add_filter('render_block_context', $existing, 10, 3);
        $nested = new WP_REST_Block_Renderer_Controller(static function () use ($name): void {
            self::assertTrue(apply_filters('render_block_context', [], ['blockName' => $name], null)[WidgetContext::KEY]->preview);
            throw new \RuntimeException('Synthetic render failure');
        });
        $outer = new WP_REST_Block_Renderer_Controller(function () use ($name, $nested): string {
            self::assertTrue(apply_filters('render_block_context', [], ['blockName' => $name], null)[WidgetContext::KEY]->preview);
            try {
                $this->preview()->dispatch(null, $this->request($name), self::ROUTE, $this->handler($nested));
                self::fail('Expected render failure');
            } catch (\RuntimeException $exception) {
                self::assertSame('Synthetic render failure', $exception->getMessage());
            }
            self::assertCount(2, $GLOBALS['fchub_cp_test_filters']['render_block_context']);
            self::assertSame(['existing' => true], apply_filters('render_block_context', [], ['blockName' => $name], null));
            return 'outer';
        });
        self::assertSame('outer', $this->preview()->dispatch(null, $this->request($name), self::ROUTE, $this->handler($outer)));
        self::assertSame([$existing], array_values($GLOBALS['fchub_cp_test_filters']['render_block_context']));
        self::assertSame(1, $outer->calls);
        self::assertSame(1, $nested->calls);
    }

    public function testNestedSameNameDispatchBeforeOuterRootPreservesBothScopes(): void
    {
        $name = 'fchub-customer-portal/greeting';
        $preview = $this->preview();
        $existing = static fn (array $context): array => $context + ['existing' => true];
        add_filter('render_block_context', $existing, 10, 3);
        foreach ([false, true] as $throw) {
            $inner = new WP_REST_Block_Renderer_Controller(static function () use ($name, $throw): string {
                $context = apply_filters('render_block_context', [], ['blockName' => $name], null);
                self::assertTrue($context[WidgetContext::KEY]->preview);
                if ($throw) {
                    throw new \RuntimeException('Nested preview failed');
                }
                return 'inner';
            });
            $outer = new WP_REST_Block_Renderer_Controller(function () use ($name, $preview, $inner, $throw): string {
                try {
                    self::assertSame('inner', $preview->dispatch(null, $this->request($name), self::ROUTE, $this->handler($inner)));
                    self::assertFalse($throw, 'The failing nested callback must propagate its exception.');
                } catch (\RuntimeException $error) {
                    self::assertTrue($throw);
                    self::assertSame('Nested preview failed', $error->getMessage());
                }
                self::assertCount(2, $GLOBALS['fchub_cp_test_filters']['render_block_context']);
                $context = apply_filters('render_block_context', [], ['blockName' => $name], null);
                self::assertArrayHasKey(WidgetContext::KEY, $context, 'The inner render must not consume the outer injector.');
                self::assertTrue($context[WidgetContext::KEY]->preview);
                return 'outer';
            });
            self::assertSame('outer', $preview->dispatch(null, $this->request($name), self::ROUTE, $this->handler($outer)));
            self::assertSame(1, $outer->calls);
            self::assertSame(1, $inner->calls);
            self::assertSame([$existing], array_values($GLOBALS['fchub_cp_test_filters']['render_block_context']));
        }
    }

    private function handler(WP_REST_Block_Renderer_Controller $controller): array
    {
        return ['callback' => [$controller, 'get_item'], 'permission_callback' => [$controller, 'get_item_permissions_check']];
    }

    private function preview(): Preview
    {
        return new Preview(new PortalGate('2.3.1'));
    }

    private function request(string $name, string $method = 'GET', string $context = 'edit', ?string $route = null): WP_REST_Request
    {
        $request = new WP_REST_Request($method, $route ?? '/wp/v2/block-renderer/' . $name);
        $request->set_param('name', $name);
        $request->set_param('context', $context);
        return $request;
    }
}
