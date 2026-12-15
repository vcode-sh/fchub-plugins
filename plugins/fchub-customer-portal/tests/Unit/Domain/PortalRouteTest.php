<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Domain;

use FChubCustomerPortal\Domain\PortalRoute;
use FChubCustomerPortal\Domain\RouteContext;
use FChubCustomerPortal\Domain\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PortalRouteTest extends TestCase
{
    private static function context(
        bool $licenses = true,
        bool $reviews = true,
        bool $sections = false,
        array $custom = ['support'],
    ): RouteContext {
        return new RouteContext($licenses, $reviews, $sections, $custom);
    }

    /** @return iterable<string, array{string, array<string, string>, View, string}> */
    public static function builtInRoutes(): iterable
    {
        yield 'home' => ['', [], View::Home, ''];
        yield 'home with slashes' => ['/', [], View::Home, ''];
        yield 'orders' => ['purchase-history', [], View::Orders, ''];
        yield 'order' => ['order/abc-123', [], View::Order, 'abc-123'];
        yield 'subscriptions' => ['subscriptions', [], View::Subscriptions, ''];
        yield 'subscription' => ['subscription/sub-9', [], View::Subscription, 'sub-9'];
        yield 'subscription manage' => ['subscription/sub-9', ['fcp' => 'manage'], View::FluentCart, 'sub-9'];
        yield 'subscription unknown mode' => ['subscription/sub-9', ['fcp' => 'other'], View::Subscription, 'sub-9'];
        yield 'downloads' => ['downloads', [], View::Downloads, ''];
        yield 'licenses' => ['licenses', [], View::Licenses, ''];
        yield 'license detail' => ['licenses/KEY-1/view', [], View::FluentCart, 'KEY-1'];
        yield 'license key with underscore' => ['licenses/KEY_1/view', [], View::FluentCart, 'KEY_1'];
        yield 'reviews' => ['reviews', [], View::FluentCart, ''];
        yield 'profile' => ['profile', [], View::Profile, ''];
        yield 'custom endpoint' => ['support', [], View::Custom, 'support'];
        yield 'custom endpoint subpath' => ['support/ticket/4', [], View::Custom, 'support'];
        yield 'unknown' => ['nope', [], View::NotFound, ''];
        yield 'order without id' => ['order', [], View::NotFound, ''];
        yield 'order with bad id' => ['order/<script>', [], View::NotFound, ''];
        yield 'order with trailing newline' => ["order/abc-123\n", [], View::NotFound, ''];
        yield 'subscription with extra segment' => ['subscription/sub-9/extra', [], View::NotFound, ''];
    }

    #[DataProvider('builtInRoutes')]
    public function testResolvesEveryRoute(string $path, array $query, View $view, string $id): void
    {
        $route = PortalRoute::resolve($path, $query, self::context());

        self::assertSame($view, $route->view);
        self::assertSame($id, $route->id);
    }

    public function testProfileGoesToFluentCartWhenAddOnSectionsExist(): void
    {
        $route = PortalRoute::resolve('profile', [], self::context(sections: true));

        self::assertSame(View::FluentCart, $route->view);
    }

    public function testLicensesWithoutProAreNotFound(): void
    {
        self::assertSame(View::NotFound, PortalRoute::resolve('licenses', [], self::context(licenses: false))->view);
        self::assertSame(View::NotFound, PortalRoute::resolve('licenses/K/view', [], self::context(licenses: false))->view);
    }

    public function testReviewsDisabledAreNotFound(): void
    {
        self::assertSame(View::NotFound, PortalRoute::resolve('reviews', [], self::context(reviews: false))->view);
    }

    public function testCustomEndpointCannotShadowReservedPaths(): void
    {
        // FluentCart reserves these; a custom endpoint with the same slug never wins.
        $route = PortalRoute::resolve('downloads', [], self::context(custom: ['downloads']));

        self::assertSame(View::Downloads, $route->view);
    }

    public function testCustomEndpointWinsOverUnreservedBuiltIns(): void
    {
        // Mirrors FluentCart: only its reserved list is protected, so `reviews` can be taken.
        $route = PortalRoute::resolve('reviews', [], self::context(custom: ['reviews']));

        self::assertSame(View::Custom, $route->view);
        self::assertSame('reviews', $route->id);
    }

    public function testPageAndSearchAreReadFromPrefixedKeysAndClamped(): void
    {
        $route = PortalRoute::resolve('purchase-history', ['fcp_page' => '3', 'fcp_search' => '  inv-1  '], self::context());
        self::assertSame(3, $route->page);
        self::assertSame('inv-1', $route->search);

        self::assertSame(1, PortalRoute::resolve('purchase-history', ['fcp_page' => '-4'], self::context())->page);
        self::assertSame(1, PortalRoute::resolve('purchase-history', ['fcp_page' => 'abc'], self::context())->page);
        self::assertSame(1, PortalRoute::resolve('purchase-history', ['page' => '5'], self::context())->page);
    }

    public function testNonStringQueryValuesAreIgnored(): void
    {
        $route = PortalRoute::resolve('purchase-history', ['fcp_page' => ['2'], 'fcp_search' => ['x']], self::context());

        self::assertSame(1, $route->page);
        self::assertSame('', $route->search);
    }
}
