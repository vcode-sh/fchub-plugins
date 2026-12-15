<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Domain;

use FChubCustomerPortal\Domain\PortalUrls;
use PHPUnit\Framework\TestCase;

final class PortalUrlsTest extends TestCase
{
    public function testNestedBaseRespectsSegmentBoundariesAndQueryEncoding(): void
    {
        $urls = new PortalUrls('https://example.test/shop/account/');
        self::assertSame('order/abc', $urls->relativePath('/shop/account/order/abc?fcp_page=2'));
        self::assertSame('', $urls->relativePath('/shop/account/'));
        self::assertSame('', $urls->relativePath('/shop/account'));
        self::assertNull($urls->relativePath('/shop/accounting/order/abc'));
        self::assertSame('order/a%2Fb', $urls->relativePath('/shop/account/order/a%2Fb/'));
        self::assertSame(
            'https://example.test/shop/account/purchase-history?fcp_page=2&fcp_search=a%26b',
            $urls->url('/purchase-history', ['fcp_page' => 2, 'fcp_search' => 'a&b', 'absent' => null]),
        );
    }

    public function testSiteRootAndTrailingSlashesRemainUsable(): void
    {
        $urls = new PortalUrls('https://example.test/');
        self::assertSame('', $urls->relativePath('/?ignored=yes'));
        self::assertSame('order/abc', $urls->relativePath('/order/abc/'));
        self::assertSame('https://example.test/', $urls->url());
        self::assertSame('https://example.test/order/abc', $urls->url('/order/abc/'));
        self::assertSame('https://example.test/?search=a%20b', $urls->url('', ['search' => 'a b']));
    }

    public function testMalformedPathsDoNotMatch(): void
    {
        self::assertNull((new PortalUrls('https://example.test/account'))->relativePath('http://[bad:port'));
        self::assertNull((new PortalUrls('http://[bad:port'))->relativePath('/account'));
    }
}
