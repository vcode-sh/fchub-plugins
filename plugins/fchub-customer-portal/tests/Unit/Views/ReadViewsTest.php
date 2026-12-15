<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Views;

use FChubCustomerPortal\Domain\Data\{Fields, Order, OrderSummary, Page, Profile};
use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\FluentCart\PortalFormatting;
use FChubCustomerPortal\Tests\Support\ApiFixtures;
use FChubCustomerPortal\Views\{Display, OrderView, OrdersView, ProfileView};
use PHPUnit\Framework\TestCase;

final class ReadViewsTest extends TestCase
{
    private array $moneyCalls;

    protected function setUp(): void
    {
        $this->moneyCalls = \FluentCart\App\Helpers\Helper::$moneyCalls;
        \FluentCart\App\Helpers\Helper::$moneyCalls = [];
    }

    protected function tearDown(): void
    {
        \FluentCart\App\Helpers\Helper::$moneyCalls = $this->moneyCalls;
    }

    public function testOrderEscapesFieldsCombinesDiscountAndKeepsSlotsOnce(): void
    {
        $raw = ApiFixtures::order()['order'];
        $raw['invoice_no'] = '<script>bad</script>';
        $raw['manual_discount_total'] = 200;
        $raw['order_items'][0]['url'] = 'javascript:alert(1)';
        $raw['order_items'][0]['image'] = 'https://example.test/course.png';
        $raw['order_items'][0]['meta_lines'] = [['label' => 'Setup <fee>', 'value' => 'PLN 9.00 <b>one time</b>']];
        $order = Order::fromApi(Fields::of($raw, 'order'), ['before_summary' => '<i>before</i>', 'end_of_order' => '<b>end</b>', 'extra' => '<u>extra</u>']);
        $html = (new OrderView(new Display(new PortalFormatting()), new PortalUrls('https://example.test/account')))->render($order);
        self::assertStringContainsString('&lt;script&gt;bad&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('src="https://example.test/course.png"', $html);
        self::assertStringContainsString('href="https://example.test/receipt"', $html);
        self::assertStringContainsString('Setup &lt;fee&gt;: PLN 9.00 &lt;b&gt;one time&lt;/b&gt;', $html);
        self::assertContains([300, true, 'PLN'], \FluentCart\App\Helpers\Helper::$moneyCalls);
        self::assertSame(1, substr_count($html, '<i>before</i>'));
        self::assertSame(1, substr_count($html, '<b>end</b>'));
        self::assertSame(1, substr_count($html, '<u>extra</u>'));
        self::assertLessThan(strpos($html, 'Subtotal'), strpos($html, '<i>before</i>'));
    }

    public function testPaginationPreservesOnlyExplicitSearchAndEncodesIdentifiers(): void
    {
        $raw = ApiFixtures::orders()['orders'];
        $raw['last_page'] = 3;
        $raw['data'][0]['uuid'] = 'a/b';
        $page = Page::fromApi(Fields::of($raw, 'orders'), OrderSummary::fromApi(...));
        $html = (new OrdersView(new Display(new PortalFormatting()), new PortalUrls('https://example.test/account')))->render($page, 'a&b');
        self::assertStringContainsString('/order/a%2Fb', $html);
        self::assertStringContainsString('fcp_page=2&fcp_search=a%26b', html_entity_decode($html));
        self::assertStringContainsString('name="fcp_search"', $html);
        self::assertStringNotContainsString('name="fcp_page"', $html);
    }

    public function testCalendarDatesStayPutWhileUtcTimestampsUseSiteTimezone(): void
    {
        $GLOBALS['fchub_cp_test_timezone'] = 'America/Los_Angeles';
        $GLOBALS['fchub_cp_test_options']['date_format'] = 'Y-m-d';
        try {
            $display = new Display(new PortalFormatting());
            self::assertSame('2026-10-01', $display->date('2026-10-01'));
            self::assertSame('2026-09-30', $display->date('2026-10-01 00:30:00'));
            self::assertSame('—', $display->date('not a date'));
        } finally {
            unset($GLOBALS['fchub_cp_test_timezone'], $GLOBALS['fchub_cp_test_options']);
        }
    }

    public function testProfileAllowsNullFieldsAndHonestEmptyAddressGroup(): void
    {
        $raw = ApiFixtures::profile()['data'];
        $raw['shipping_address'] = [];
        $profile = Profile::fromApi(Fields::of($raw, 'profile'));
        $html = (new ProfileView(new \FChubCustomerPortal\FluentCart\PortalForms()))->render($profile);
        self::assertStringContainsString('No shipping addresses saved.', $html);
        self::assertStringContainsString('Street 1', $html);
        self::assertStringContainsString('hidden data-wp-bind--hidden="!context.ready"', $html);
    }
    public function testLicensesPreserveLifetimeUnlimitedAndStockDetail(): void
    {
        $rows = [];
        foreach ([null, '', 'lifetime'] as $expiration) {
            $rows[] = ['license_key' => 'key/a', 'title' => '<em>Plugin</em>', 'subtitle' => null,
                'status' => 'Active <b>now</b>', 'expiration_date' => $expiration, 'activation_count' => 2, 'limit' => 0];
        }
        $page = Page::fromApi(Fields::of(['data' => $rows, 'total' => 3, 'current_page' => 1, 'last_page' => 1], 'licenses'),
            \FChubCustomerPortal\Domain\Data\LicenseSummary::fromApi(...));
        $html = (new \FChubCustomerPortal\Views\LicensesView(new Display(new PortalFormatting()), new PortalUrls('https://example.test/account')))->render($page);
        self::assertSame(3, substr_count($html, '<dd>Lifetime</dd>'));
        self::assertSame(3, substr_count($html, '2 / Unlimited'));
        self::assertStringContainsString('/licenses/key%2Fa/view', $html);
        self::assertStringContainsString('&lt;em&gt;Plugin&lt;/em&gt;', $html);
        self::assertStringContainsString('Active &lt;b&gt;now&lt;/b&gt;', $html);
    }

    public function testDownloadsKeepSignedUrlAndRejectUnsafeShopCta(): void
    {
        $raw = ApiFixtures::downloads()['downloads'];
        $raw['data'][0]['download_url'] = 'https://example.test/dl?sig=a%2Fb&expires=123';
        $page = Page::fromApi(Fields::of($raw, 'downloads'), \FChubCustomerPortal\Domain\Data\Download::fromApi(...));
        $view = new \FChubCustomerPortal\Views\DownloadsView(new PortalUrls('https://example.test/account'), 'javascript:alert(1)');
        self::assertStringContainsString('https://example.test/dl?sig=a%2Fb&expires=123', html_entity_decode($view->render($page)));
        $empty = Page::fromApi(Fields::of(ApiFixtures::downloads(0)['downloads'], 'downloads'), \FChubCustomerPortal\Domain\Data\Download::fromApi(...));
        self::assertStringNotContainsString('<a ', $view->render($empty));
        $safe = new \FChubCustomerPortal\Views\DownloadsView(new PortalUrls('https://example.test/account'), 'https://example.test/shop');
        self::assertStringContainsString('href="https://example.test/shop"', $safe->render($empty));
    }

    public function testSubscriptionKeepsStockManagementAlongsideScopedCancellation(): void
    {
        $raw = ApiFixtures::subscription();
        $subscription = \FChubCustomerPortal\Domain\Data\Subscription::fromApi(Fields::of($raw['subscription'], 'subscription'),
            ['end_of_subscription' => '<aside>extension</aside>']);
        $html = (new \FChubCustomerPortal\Views\SubscriptionView(new Display(new PortalFormatting()), new PortalUrls('https://example.test/account')))->render($subscription);
        self::assertStringContainsString('/subscription/sub-1?fcp=manage', $html);
        self::assertStringContainsString('cancel-auto-renew:sub-1:', $html);
        self::assertStringNotContainsString('fcp=manage" data-wp-on--click', $html);
        self::assertStringContainsString('/order/ord-1', $html);
        self::assertStringContainsString('<dd>visa</dd>', $html);
        self::assertSame(1, substr_count($html, '<aside>extension</aside>'));
        self::assertStringContainsString('hidden data-wp-bind--hidden="!context.ready"', $html);
    }

    public function testEmptyOutOfRangeDownloadsRetainThePreviousPage(): void
    {
        $raw = ApiFixtures::downloads(0)['downloads'];
        $raw['total'] = 11;
        $raw['current_page'] = 3;
        $raw['last_page'] = 2;
        $page = Page::fromApi(Fields::of($raw, 'downloads'), \FChubCustomerPortal\Domain\Data\Download::fromApi(...));
        $html = (new \FChubCustomerPortal\Views\DownloadsView(new PortalUrls('https://example.test/account')))->render($page);
        self::assertStringContainsString('No downloads on this page.', $html);
        self::assertStringContainsString('fcp_page=2', $html);
        self::assertStringNotContainsString('fcp_page=4', $html);
    }

}
