<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use FChubCustomerPortal\Frontend\WidgetContext;
use FChubCustomerPortal\Tests\Home\Markup;
use FChubCustomerPortal\Tests\Surface\RenderSession;
use FluentCart\Api\Resource\CustomerResource;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/surface/RenderSession.php';
require_once dirname(__DIR__) . '/home/Markup.php';

/** Real core dispatch and saved block rendering; no live HTTP or owner writes. */
final class PortalEditorContractTest extends TestCase
{
    private MutationGuard $guard;
    private ContractFixture $fixture;
    private RenderSession $session;
    private array $registries = [];
    private array $extraUsers = [];
    private array $extraPosts = [];
    private array $extraSubscriptions = [];

    protected function setUp(): void
    {
        $this->guard = new MutationGuard();
        try {
            $this->fixture = new ContractFixture(hostile: true, managedTransaction: true);
            $this->session = new RenderSession();
            // Native signed links must not create a store encryption option during acceptance.
            add_filter('pre_option_fluent-cart_enc_key', static fn (): string => base64_encode('0123456789abcdef'));
            $this->session->route('', [], false);
            foreach (['wp_scripts', 'wp_styles', 'wp_script_modules', 'wp_interactivity'] as $key) {
                $this->registries[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
                if (is_object($GLOBALS[$key] ?? null)) {
                    $GLOBALS[$key] = clone $GLOBALS[$key];
                }
            }
            wp_set_current_user($this->fixture->userId);
            CustomerResource::resetCurrentCustomerRuntimeCache();
        } catch (\Throwable $error) {
            $this->tearDown();
            throw $error;
        }
    }

    protected function tearDown(): void
    {
        global $wpdb;
        try {
            if (isset($this->session)) {
                $this->session->restore();
            }
        } finally {
            try {
                if (isset($this->fixture)) {
                    $this->fixture->cleanup();
                }
            } finally {
                foreach ($this->extraUsers as $id) {
                    clean_user_cache($id);
                    wp_cache_delete($id, 'user_meta');
                }
                foreach ($this->extraPosts as $id) {
                    clean_post_cache($id);
                }
                foreach ($this->registries as $key => [$exists, $value]) {
                    if ($exists) {
                        $GLOBALS[$key] = $value;
                    } else {
                        unset($GLOBALS[$key]);
                    }
                }
                $this->guard->restore();
            }
        }
        self::assertSame([], $this->guard->blocked);
        self::assertSame('0', (string) $wpdb->get_var('SELECT @@in_transaction'));
        foreach ($this->extraUsers as $id) {
            self::assertNull($wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $id)));
        }
        foreach ($this->extraPosts as $id) {
            self::assertNull($wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $id)));
        }
        foreach ($this->extraSubscriptions as $id) {
            self::assertNull($wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}fct_subscriptions WHERE id = %d", $id)));
        }
    }

    public function testCoreGetAndPostPreviewUseFictionalContextWithoutCustomerOrClientBootstrap(): void
    {
        $this->editor();
        $beforeModules = wp_script_modules()->get_queue();
        $rootRenders = [];
        add_filter('render_block_context', static function (array $context, array $parsed, ?\WP_Block $parent) use (&$rootRenders): array {
            if ($parent === null && str_starts_with((string) ($parsed['blockName'] ?? ''), 'fchub-customer-portal/')) {
                $rootRenders[] = [$parsed['blockName'], $context[WidgetContext::KEY] ?? null];
            }
            return $context;
        }, PHP_INT_MAX, 3);
        $this->withoutCustomerAccess(function () use (&$rootRenders): void {
            foreach (['GET', 'POST'] as $method) {
                foreach (['dashboard', 'greeting', 'active-subscriptions', 'recent-orders', 'downloads'] as $slug) {
                    $before = count($rootRenders);
                    $response = $this->ssr($slug, method: $method);
                    self::assertSame(200, $response->get_status(), $method . ' ' . $slug);
                    $html = $response->get_data()['rendered'];
                    self::assertNotSame('', $html, $method . ' ' . $slug);
                    self::assertSame($before + 1, count($rootRenders), 'Core must render its requested root exactly once.');
                    $context = $rootRenders[$before][1];
                    self::assertInstanceOf(WidgetContext::class, $context);
                    self::assertTrue($context->preview);
                    self::assertSame('Alex Sample', $context->portal->customer->name);
                    self::assertSame('alex@example.test', $context->portal->customer->email);
                    self::assertStringNotContainsString('fchub-cp-contract-', $html);
                    self::assertStringNotContainsString($this->fixture->orderUuid, $html);
                    self::assertStringNotContainsString('data-wp-router-region=', $html);
                    self::assertStringNotContainsString('data-fluent-cart-customer-profile-app', $html);
                }
            }
        });
        self::assertSame($beforeModules, wp_script_modules()->get_queue());
        foreach (['fchub-cp-fluentcart-bridge', 'fluentcart-customer-js'] as $handle) {
            self::assertFalse(wp_script_is($handle, 'enqueued'));
        }
        self::assertFalse(wp_style_is('fluentcart-customer-css', 'enqueued'));
    }

    public function testNativePermissionSchemaAndContextChecksCannotBeBypassed(): void
    {
        $this->withoutCustomerAccess(function (): void {
            foreach ([0, $this->fixture->userId] as $user) {
                wp_set_current_user($user);
                self::assertContains($this->ssr('greeting')->get_status(), [401, 403]);
                self::assertContains(rest_do_request(new \WP_REST_Request('GET', '/fchub-customer-portal/v1/nav-items'))->get_status(), [401, 403]);
            }
        });
        $this->editor();
        $own = $this->post($this->fixture->userId);
        $foreign = $this->post($this->fixture->foreignUserId);
        $this->withoutCustomerAccess(function () use ($own, $foreign): void {
            self::assertSame(200, $this->ssr('greeting', ['post_id' => $own])->get_status());
            self::assertSame(403, $this->ssr('greeting', ['post_id' => $foreign])->get_status());
            self::assertSame(403, $this->ssr('greeting', ['post_id' => 2147483647])->get_status());
            self::assertSame(400, $this->ssr('recent-orders', ['attributes' => ['count' => 11]])->get_status());
            self::assertSame(400, $this->ssr('greeting', ['attributes' => ['preview' => true]])->get_status());
            $view = $this->ssr('greeting', ['context' => 'view']);
            self::assertSame(400, $view->get_status());
            self::assertSame('rest_invalid_param', $view->get_data()['code']);
            self::assertSame(404, $this->ssr('invented-widget')->get_status());
            self::assertSame('', do_blocks('<!-- wp:fchub-customer-portal/greeting /-->'));
        });
    }

    public function testCatalogueNeedsOnlyEditorCapabilityAndKeepsExtensionLabelsWithoutPrivateFields(): void
    {
        global $wpdb;
        $token = 'fchub-cp-editor-' . bin2hex(random_bytes(5));
        self::assertNotFalse($wpdb->insert($wpdb->users, ['user_login' => $token, 'user_pass' => '*',
            'user_email' => $token . '@example.invalid', 'display_name' => 'Synthetic editor']));
        $id = (int) $wpdb->insert_id;
        $this->extraUsers[] = $id;
        $this->editor($id);
        self::assertNull($wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}fct_customers WHERE user_id = %d", $id)));
        add_filter('fluent_cart/global_customer_menu_items', static function (array $items): array {
            $items['acceptance-extension'] = ['label' => 'Extension <label>', 'link' => '/private-extension',
                'private' => 'never-return-this', 'icon_svg' => '<svg></svg>'];
            return $items;
        });
        $this->withoutCustomerAccess(function (): void {
            $response = rest_do_request(new \WP_REST_Request('GET', '/fchub-customer-portal/v1/nav-items'));
            self::assertSame(200, $response->get_status());
            $rows = $response->get_data();
            foreach ($rows as $row) {
                self::assertSame(['key', 'label'], array_keys($row));
                self::assertIsString($row['key']);
                self::assertIsString($row['label']);
            }
            $items = array_column($rows, 'label', 'key');
            foreach (['dashboard', 'purchase-history', 'subscriptions', 'downloads', 'licenses', 'profile', 'reviews'] as $key) {
                self::assertArrayHasKey($key, $items);
            }
            self::assertSame('Extension <label>', $items['acceptance-extension']);
            self::assertStringNotContainsString('never-return-this', wp_json_encode($rows));
        });
    }

    public function testOnlyTheUnmodifiedCoreHandlerAndAllowlistedNameReceiveSamples(): void
    {
        $this->editor();
        foreach (['callback', 'permission_callback'] as $changed) {
            $replaced = false;
            $replace = static function (array $routes) use ($changed, &$replaced): array {
                foreach ($routes as $route => &$handlers) {
                    if ($route !== '/wp/v2/block-renderer/(?P<name>[a-z0-9-]+/[a-z0-9-]+)') {
                        continue;
                    }
                    foreach ($handlers as &$handler) {
                        if (is_array($handler['callback'] ?? null)
                            && $handler['callback'][0] instanceof \WP_REST_Block_Renderer_Controller) {
                            $original = $handler[$changed];
                            $handler[$changed] = static fn ($request) => $original($request);
                            $replaced = true;
                        }
                    }
                    unset($handler);
                }
                unset($handlers);
                return $routes;
            };
            add_filter('rest_endpoints', $replace);
            try {
                $this->withoutCustomerAccess(function (): void {
                    $response = $this->ssr('greeting');
                    self::assertSame(200, $response->get_status());
                    self::assertSame('', $response->get_data()['rendered']);
                });
                self::assertTrue($replaced, 'Exercise the actual installed core route.');
            } finally {
                remove_filter('rest_endpoints', $replace);
            }
        }
        $contexts = [];
        register_block_type('fchub-customer-portal/foreign-widget', [
            'uses_context' => [WidgetContext::KEY],
            'render_callback' => static function (array $attributes, string $content, \WP_Block $block) use (&$contexts): string {
                $contexts[] = $block->context[WidgetContext::KEY] ?? null;
                return '';
            },
        ]);
        try {
            $this->withoutCustomerAccess(fn () => self::assertSame(200, $this->ssr('foreign-widget')->get_status()));
            self::assertSame([null], $contexts);
        } finally {
            unregister_block_type('fchub-customer-portal/foreign-widget');
        }
    }

    public function testNestedSameNameCorePreviewBeforeOuterContextPreservesBothSamples(): void
    {
        $this->editor();
        $before = $this->filterIds('render_block_context');
        $nested = false;
        $samples = [];
        $preRender = function ($preRendered, array $parsed, ?\WP_Block $parent) use (&$nested) {
            if ($parent === null && ($parsed['blockName'] ?? '') === 'fchub-customer-portal/greeting' && !$nested) {
                $nested = true;
                $response = $this->ssr('greeting');
                self::assertSame(200, $response->get_status());
                self::assertStringContainsString('Alex Sample', $response->get_data()['rendered']);
            }
            return $preRendered;
        };
        $probe = static function (array $context, array $parsed, ?\WP_Block $parent) use (&$samples): array {
            if ($parent === null && ($parsed['blockName'] ?? '') === 'fchub-customer-portal/greeting') {
                $samples[] = $context[WidgetContext::KEY] ?? null;
            }
            return $context;
        };
        add_filter('pre_render_block', $preRender, 10, 3);
        add_filter('render_block_context', $probe, PHP_INT_MAX, 3);
        try {
            $this->withoutCustomerAccess(function (): void {
                $response = $this->ssr('greeting');
                self::assertSame(200, $response->get_status());
                self::assertStringContainsString('Alex Sample', $response->get_data()['rendered']);
            });
        } finally {
            remove_filter('pre_render_block', $preRender, 10);
            remove_filter('render_block_context', $probe, PHP_INT_MAX);
        }
        self::assertTrue($nested);
        self::assertCount(2, $samples, 'Both core callbacks must render their root exactly once.');
        foreach ($samples as $sample) {
            self::assertInstanceOf(WidgetContext::class, $sample);
            self::assertTrue($sample->preview);
        }
        self::assertSame($before, $this->filterIds('render_block_context'));
        $this->withoutCustomerAccess(static fn () => self::assertSame('', do_blocks('<!-- wp:fchub-customer-portal/greeting /-->')));
    }

    public function testPreviewRestoresScopeAfterExceptionAndNestedDispatch(): void
    {
        $this->editor();
        $before = $this->filterIds('render_block_context');
        $nested = false;
        $probe = function (string $html, array $parsed) use (&$nested): string {
            if (($parsed['blockName'] ?? '') === 'fchub-customer-portal/greeting' && !$nested) {
                $nested = true;
                self::assertSame(200, $this->ssr('downloads')->get_status());
                throw new \RuntimeException('Controlled preview render failure');
            }
            return $html;
        };
        add_filter('render_block', $probe, 10, 2);
        try {
            $this->withoutCustomerAccess(function (): void {
                try {
                    $this->ssr('greeting');
                    self::fail('The controlled core callback failure must propagate.');
                } catch (\RuntimeException $error) {
                    self::assertSame('Controlled preview render failure', $error->getMessage());
                }
            });
        } finally {
            remove_filter('render_block', $probe, 10);
        }
        self::assertTrue($nested);
        self::assertSame($before, $this->filterIds('render_block_context'));
        $this->withoutCustomerAccess(static fn () => self::assertSame('', do_blocks('<!-- wp:fchub-customer-portal/downloads /-->')));
        $override = static fn ($result, $request) => $request->get_route() === '/wp/v2/block-renderer/fchub-customer-portal/greeting'
            ? ['rendered' => 'Earlier dispatch owner'] : $result;
        add_filter('rest_dispatch_request', $override, -100, 2);
        self::assertSame('Earlier dispatch owner', $this->ssr('greeting')->get_data()['rendered']);
    }

    public function testSavedNestedWidgetsReadRealFixtureOnlyAfterAdmittedHome(): void
    {
        $this->session->route();
        $api = new \FChubCustomerPortal\FluentCart\PortalApi(new \FChubCustomerPortal\FluentCart\WpRestTransport());
        self::assertCount(1, $api->subscriptions(1)->items);
        self::assertCount(1, $api->orders(1, '')->items);
        self::assertCount(1, $api->downloads(1)->items);
        $html = $this->session->render([], Markup::widgets());
        self::assertSame(4, preg_match_all('/class="[^"]*\bfcp-widget\b/', $html), strip_tags($html));
        foreach ([$this->fixture->orderUuid, $this->fixture->subscriptionUuid, 'Contract file',
            esc_html($this->fixture->productTitle), esc_html($this->fixture->customerName),
            'Saved before widgets', 'Saved after widgets'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<svg onload=', $html);
        self::assertStringNotContainsString($this->fixture->foreignOrderUuid, $html);
        self::assertStringNotContainsString($this->fixture->foreignSubscriptionUuid, $html);
        self::assertSame(1, substr_count($html, 'data-home-freeform="before"'));
        self::assertSame(1, substr_count($html, 'data-home-freeform="after"'));

        $calls = 0;
        register_block_type('fchub-acceptance/private-child', ['render_callback' => static function () use (&$calls): string {
            ++$calls;
            throw new \RuntimeException('Private child evaluated outside admitted Home');
        }]);
        try {
            $children = Markup::widgets() . '<!-- wp:fchub-acceptance/private-child /-->';
            $this->session->route('', ['context' => 'edit', 'preview' => 'true'], false);
            $this->withoutCustomerAccess(fn () => self::assertSame('', $this->session->render([], $children)));
            $this->session->route('purchase-history');
            self::assertStringContainsString('CONTRACT-1', $this->session->render([], $children));
            $this->session->route();
            wp_set_current_user(0);
            CustomerResource::resetCurrentCustomerRuntimeCache();
            $this->withoutCustomerAccess(fn () => self::assertStringContainsString('fct_auth_wrap', $this->session->render([], $children)));
            wp_set_current_user($this->fixture->userId);
            $this->fixture->markEmailUnverified();
            CustomerResource::resetCurrentCustomerRuntimeCache();
            self::assertStringNotContainsString('fcp-widget', $this->session->render([], $children));
            self::assertSame(0, $calls);
        } finally {
            unregister_block_type('fchub-acceptance/private-child');
        }
    }

    public function testActiveWidgetTraversesRealPagesAndUsesEffectiveStatusBeforeLimitingToThree(): void
    {
        global $wpdb;
        $source = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}fct_subscriptions WHERE uuid = %s",
            $this->fixture->subscriptionUuid), ARRAY_A);
        unset($source['id']);
        $qualifying = [
            ['status' => 'trialing', 'trial_days' => 0, 'config' => '{"is_trial_days_simulated":"yes"}'],
            ['status' => 'active', 'trial_days' => 5, 'config' => '{}'],
            ['status' => 'active', 'trial_days' => 0, 'config' => '{}'],
        ];
        for ($index = 0; $index < 13; $index++) {
            $row = array_replace($source, $qualifying[$index] ?? ['status' => 'paused', 'trial_days' => 0, 'config' => '{}'], [
                'uuid' => $this->fixture->subscriptionUuid . '-page-' . $index,
                'item_name' => 'Acceptance subscription ' . $index,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'fct_subscriptions', $row));
            $this->extraSubscriptions[] = (int) $wpdb->insert_id;
        }
        $pages = [];
        add_filter('rest_pre_dispatch', static function ($result, $server, $request) use (&$pages) {
            if ($request->get_route() === '/fluent-cart/v2/customer-profile/subscriptions') {
                $pages[] = [$request->get_param('page'), $request->get_param('per_page')];
            }
            return $result;
        }, 10, 3);
        $this->session->route();
        $html = $this->session->render([], '<!-- wp:fchub-customer-portal/active-subscriptions /-->');
        self::assertSame([[1, 10], [2, 10]], $pages);
        self::assertSame(3, substr_count($html, '<li class="fcp-card">'));
        foreach ([0, 1, 2] as $index) {
            self::assertStringContainsString($this->fixture->subscriptionUuid . '-page-' . $index . '"', $html);
        }
        self::assertSame(2, substr_count($html, '>Active</span>'));
        self::assertSame(1, substr_count($html, '>Trialing</span>'));
        self::assertStringNotContainsString('>Paused</span>', $html);
        self::assertStringNotContainsString('No active subscriptions', $html);
        self::assertStringNotContainsString($this->fixture->subscriptionUuid . '"', $html);
    }

    private function ssr(string $slug, array $params = [], string $method = 'GET'): \WP_REST_Response
    {
        $request = new \WP_REST_Request($method, '/wp/v2/block-renderer/fchub-customer-portal/' . $slug);
        if ($method === 'POST') {
            $request->set_body_params($params + ['context' => 'edit']);
        } else {
            $request->set_query_params($params + ['context' => 'edit']);
        }
        return rest_do_request($request);
    }

    private function editor(?int $userId = null): void
    {
        global $wpdb;
        $id = $userId ?? $this->fixture->userId;
        self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id,
            'meta_key' => $wpdb->prefix . 'capabilities', 'meta_value' => serialize(['edit_posts' => true])]));
        clean_user_cache($id);
        wp_cache_delete($id, 'user_meta');
        wp_set_current_user(0);
        wp_set_current_user($id);
        self::assertTrue(current_user_can('edit_posts'));
    }

    private function post(int $author): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['post_author' => $author, 'post_status' => 'draft',
            'post_type' => 'post', 'post_title' => 'Synthetic preview permission', 'post_content' => '',
            'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '']));
        $this->extraPosts[] = (int) $wpdb->insert_id;
        return (int) $wpdb->insert_id;
    }

    private function withoutCustomerAccess(callable $callback): void
    {
        global $wpdb;
        CustomerResource::resetCurrentCustomerRuntimeCache();
        $queries = [];
        $routes = [];
        $customerTables = '/' . preg_quote($wpdb->prefix, '/')
            . 'fct_(?:customers|orders|subscriptions|customer_addresses|order_items|product_downloads)\b/i';
        $query = static function (string $sql) use (&$queries, $customerTables): string {
            if (preg_match($customerTables, $sql)) {
                $queries[] = $sql;
                throw new \RuntimeException('Preview accessed real customer storage');
            }
            return $sql;
        };
        $rest = static function ($result, $server, $request) use (&$routes) {
            if (str_starts_with($request->get_route(), '/fluent-cart/')) {
                $routes[] = $request->get_route();
                throw new \RuntimeException('Preview dispatched real customer REST');
            }
            return $result;
        };
        add_filter('query', $query, PHP_INT_MIN);
        add_filter('rest_pre_dispatch', $rest, PHP_INT_MIN, 3);
        try {
            $callback();
        } finally {
            remove_filter('query', $query, PHP_INT_MIN);
            remove_filter('rest_pre_dispatch', $rest, PHP_INT_MIN);
        }
        self::assertSame([], $queries);
        self::assertSame([], $routes);
    }

    private function filterIds(string $name): array
    {
        return isset($GLOBALS['wp_filter'][$name]) ? array_map('array_keys', $GLOBALS['wp_filter'][$name]->callbacks) : [];
    }
}
