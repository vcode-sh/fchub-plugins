<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Blocks;

use FChubCustomerPortal\Blocks\WidgetBlock;
use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\{PortalContext, PortalLocation, RouteContext};
use FChubCustomerPortal\FluentCart\{PortalApi, RestResult, RestTransport};
use FChubCustomerPortal\Frontend\WidgetContext;
use FChubCustomerPortal\Modules\WidgetsModule;
use FChubCustomerPortal\Tests\Support\ApiFixtures;
use PHPUnit\Framework\TestCase;

final class WidgetBlockTest extends TestCase
{
    private array $moneyCalls;
    private string $moneyOutput;

    protected function setUp(): void
    {
        $this->moneyCalls = \FluentCart\App\Helpers\Helper::$moneyCalls;
        $this->moneyOutput = \FluentCart\App\Helpers\Helper::$formatted;
        \FluentCart\App\Helpers\Helper::$moneyCalls = [];
        \FluentCart\App\Helpers\Helper::$formatted = 'PLN <49.00>';
    }

    protected function tearDown(): void
    {
        \FluentCart\App\Helpers\Helper::$moneyCalls = $this->moneyCalls;
        \FluentCart\App\Helpers\Helper::$formatted = $this->moneyOutput;
    }

    public function testOnlyTypedNativeContextAdmitsKnownWidgetsAndGreetingReadsNothing(): void
    {
        $transport = $this->transport([]);
        $context = $this->context($transport);
        self::assertSame('', WidgetBlock::render([], '', new \WP_Block(['blockName' => 'fchub-customer-portal/downloads'])));
        self::assertSame('', $this->render('downloads', [WidgetContext::KEY => ['portal' => $context->portal]]));
        self::assertSame('', $this->render('unknown', [WidgetContext::KEY => $context]));
        $html = $this->render('greeting', [WidgetContext::KEY => $context]);
        self::assertStringContainsString('Welcome back, Jane &lt;script&gt;', $html);
        self::assertStringContainsString('jane&lt;script&gt;@example.test', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('total', strtolower($html));
        self::assertSame([], $transport->calls);
    }

    public function testOrdersKeepMetadataAndBoundCountsWithoutInheritingRouteQuery(): void
    {
        $rows = [];
        for ($i = 1; $i <= 10; $i++) {
            $row = ApiFixtures::orderRow('order/' . $i);
            $row['invoice_no'] = 'Order <' . $i . '>';
            $row['order_items'][0]['post_title'] = 'Course <script>';
            $row['status'] = 'completed <script>';
            $row['renewals_count'] = 2;
            $rows[] = $row;
        }
        $transport = $this->transport(['orders:1' => ['orders' => $this->page($rows, 1, 2)]]);
        $context = $this->context($transport);
        foreach ([[null, 3], ['10', 3], [0, 3], [11, 3], [1, 1], [10, 10]] as [$count, $expected]) {
            $html = $this->render('recent-orders', [WidgetContext::KEY => $context], ['count' => $count]);
            self::assertSame($expected, substr_count($html, '<li class="fcp-card">'));
            self::assertStringContainsString('/order/order%2F1" data-wp-on--click="actions.navigate"', $html);
            self::assertStringContainsString('Course &lt;script&gt;', $html);
            self::assertStringContainsString('Completed &lt;script&gt;', $html);
            self::assertStringContainsString('Renewals', $html);
            self::assertStringContainsString('October 1, 2026', $html);
            self::assertStringContainsString('PLN &lt;49.00&gt;', $html);
            self::assertStringContainsString('/purchase-history" data-wp-on--click=', $html);
            self::assertStringNotContainsString('fcp_search', $html);
            self::assertStringNotContainsString('<script>', $html);
        }
        self::assertContains([4900, true, 'PLN'], \FluentCart\App\Helpers\Helper::$moneyCalls);
        foreach ($transport->calls as $call) {
            self::assertSame(['orders', ['page' => 1, 'per_page' => 10, 'search' => '']], $call);
        }
    }

    public function testDownloadsUseDefaultFiveAndNativeSignedFileLinks(): void
    {
        $rows = array_fill(0, 10, ['title' => 'Handbook <script>.pdf', 'file_size' => '2 <MB>',
            'download_url' => 'https://example.test/download?signature=a%2Fb&expires=123']);
        $transport = $this->transport(['downloads:1' => ['downloads' => $this->page($rows, 1, 2)]]);
        $context = $this->context($transport);
        foreach ([[null, 5], ['10', 5], [0, 5], [11, 5], [1, 1], [10, 10]] as [$count, $expected]) {
            $html = $this->render('downloads', [WidgetContext::KEY => $context], ['count' => $count]);
            self::assertSame($expected, substr_count($html, '<li class="fcp-card">'));
            self::assertStringContainsString('Handbook &lt;script&gt;.pdf', $html);
            self::assertStringContainsString('2 &lt;MB&gt;', $html);
            self::assertStringContainsString('href="https://example.test/download?signature=a%2Fb&expires=123">', html_entity_decode($html));
            self::assertStringContainsString('/downloads" data-wp-on--click=', $html);
            self::assertStringNotContainsString('latest', strtolower($html));
        }
        foreach ($transport->calls as $call) {
            self::assertSame(['downloads', ['page' => 1, 'per_page' => 10]], $call);
        }
    }

    public function testActiveSubscriptionsScanPagesAndUseEffectiveStatusWithoutDroppingMetadata(): void
    {
        $row = ApiFixtures::subscriptions()['subscriptions']['data'][0];
        $paused = array_replace($row, ['item_name' => 'Excluded paused', 'overridden_status' => 'paused']);
        $trial = array_replace($row, ['uuid' => 'trial/a', 'item_name' => 'Trial <script>', 'status' => 'paused',
            'overridden_status' => 'trialing', 'payment_method_title' => 'Card <visa>']);
        $active = array_replace($row, ['item_name' => 'Included active']);
        $transport = $this->transport([
            'subscriptions:1' => ['subscriptions' => $this->page([$paused], 1, 4)],
            'subscriptions:2' => ['subscriptions' => $this->page([$trial, $active], 2, 4)],
            'subscriptions:3' => ['subscriptions' => $this->page([$active, $active], 3, 4)],
        ]);
        $html = $this->render('active-subscriptions', [WidgetContext::KEY => $this->context($transport)]);
        self::assertSame(3, substr_count($html, '<li class="fcp-card">'));
        self::assertStringNotContainsString('Excluded paused', $html);
        self::assertStringNotContainsString('No active subscriptions', $html);
        self::assertStringContainsString('Trial &lt;script&gt;', $html);
        self::assertStringContainsString('Trialing', $html);
        self::assertStringContainsString('December 1, 2026', $html);
        self::assertStringContainsString('Card &lt;visa&gt;', $html);
        self::assertStringContainsString('/subscription/trial%2Fa" data-wp-on--click=', $html);
        self::assertStringContainsString('/subscriptions" data-wp-on--click=', $html);
        self::assertSame([
            ['subscriptions', ['page' => 1, 'per_page' => 10]],
            ['subscriptions', ['page' => 2, 'per_page' => 10]],
            ['subscriptions', ['page' => 3, 'per_page' => 10]],
        ], $transport->calls);
    }

    public function testActiveEmptyClaimRequiresExhaustingPagesAndPreviewLinksAreInert(): void
    {
        $row = array_replace(ApiFixtures::subscriptions()['subscriptions']['data'][0], ['status' => 'paused']);
        $transport = $this->transport([
            'subscriptions:1' => ['subscriptions' => $this->page([$row], 1, 2)],
            'subscriptions:2' => ['subscriptions' => $this->page([], 2, 2)],
        ]);
        $html = $this->render('active-subscriptions', [WidgetContext::KEY => $this->context($transport, true)]);
        self::assertStringContainsString('No active subscriptions.', $html);
        self::assertStringContainsString('href="#">View all subscriptions', $html);
        self::assertStringNotContainsString('data-wp-on--click', $html);
        self::assertCount(2, $transport->calls);
    }

    public function testActiveSubscriptionsShortCircuitsWhenCustomerHasNoSubscriptions(): void
    {
        $transport = $this->transport([]);
        $html = $this->render('active-subscriptions', [WidgetContext::KEY => $this->context($transport, false, false)]);
        self::assertStringContainsString('No active subscriptions.', $html);
        self::assertSame([], $transport->calls);
    }

    public function testActiveSubscriptionsCapsPaginationScanAtFivePages(): void
    {
        $row = array_replace(ApiFixtures::subscriptions()['subscriptions']['data'][0], ['status' => 'canceled']);
        $responses = [];
        for ($page = 1; $page <= 8; $page++) {
            $responses['subscriptions:' . $page] = ['subscriptions' => $this->page([$row], $page, 8)];
        }
        $transport = $this->transport($responses);
        $html = $this->render('active-subscriptions', [WidgetContext::KEY => $this->context($transport)]);
        self::assertStringContainsString('No active subscriptions.', $html);
        self::assertCount(5, $transport->calls);
    }

    public function testWidgetMetadataAndRegistrationShareTheFrozenEditorHandle(): void
    {
        $before = [];
        foreach (['actions', 'scripts', 'blocks'] as $key) {
            $before[$key] = $GLOBALS['fchub_cp_test_' . $key] ?? null;
            unset($GLOBALS['fchub_cp_test_' . $key]);
        }
        try {
            defined('FCHUB_CP_URL') || define('FCHUB_CP_URL', 'https://example.test/portal/');
            defined('FCHUB_CP_VERSION') || define('FCHUB_CP_VERSION', '0.0.0');
            (new WidgetsModule())->register();
            do_action('init');
            self::assertSame(['wp-blocks', 'wp-block-editor', 'wp-element', 'wp-components', 'wp-i18n', 'wp-server-side-render'],
                $GLOBALS['fchub_cp_test_scripts']['fchub-cp-widgets-editor']['deps']);
            foreach (['greeting', 'active-subscriptions', 'recent-orders', 'downloads'] as $slug) {
                $path = FCHUB_CP_PATH . 'blocks/' . $slug;
                self::assertSame([WidgetBlock::class, 'render'], $GLOBALS['fchub_cp_test_blocks'][$path]['render_callback']);
                $metadata = json_decode(file_get_contents($path . '/block.json'), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('fchub-customer-portal/' . $slug, $metadata['name']);
                self::assertSame(['fchub-customer-portal/dashboard'], $metadata['ancestor']);
                self::assertSame([WidgetContext::KEY], $metadata['usesContext']);
                self::assertFalse($metadata['supports']['html']);
                self::assertSame('fchub-cp-widgets-editor', $metadata['editorScript']);
                self::assertSame(in_array($slug, ['recent-orders', 'downloads'], true), isset($metadata['attributes']['count']));
                if (isset($metadata['attributes']['count'])) {
                    self::assertSame(['type' => 'integer', 'default' => $slug === 'downloads' ? 5 : 3, 'minimum' => 1, 'maximum' => 10], $metadata['attributes']['count']);
                }
            }
        } finally {
            foreach ($before as $key => $value) {
                if ($value === null) {
                    unset($GLOBALS['fchub_cp_test_' . $key]);
                } else {
                    $GLOBALS['fchub_cp_test_' . $key] = $value;
                }
            }
        }
    }

    private function render(string $slug, array $context, array $attributes = []): string
    {
        return WidgetBlock::render($attributes, '', new \WP_Block(['blockName' => 'fchub-customer-portal/' . $slug], $context));
    }

    private function context(RestTransport $transport, bool $preview = false, bool $hasSubscriptions = true): WidgetContext
    {
        return new WidgetContext(new PortalContext(new PortalLocation(8, 'https://example.test/account', '', '', true),
            new CustomerIdentity('Jane <script>', 'jane<script>@example.test', '', $hasSubscriptions),
            new RouteContext(false, false, false, [])), new PortalApi($transport), $preview);
    }

    private function page(array $rows, int $page, int $last): array
    {
        return ['data' => $rows, 'total' => 99, 'current_page' => $page, 'last_page' => $last];
    }

    private function transport(array $responses): RestTransport
    {
        return new class ($responses) implements RestTransport {
            public array $calls = [];
            public function __construct(private array $responses) {}
            public function get(string $route, array $query): RestResult
            {
                $this->calls[] = [$route, $query];
                return new RestResult(200, $this->responses[$route . ':' . $query['page']] ?? []);
            }
        };
    }
}
