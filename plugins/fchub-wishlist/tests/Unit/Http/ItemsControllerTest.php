<?php

declare(strict_types=1);

namespace FChubWishlist\Tests\Unit\Http;

use FChubWishlist\Http\Controllers\Pub\ItemsController;
use FChubWishlist\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ItemsControllerTest extends TestCase
{
    #[Test]
    public function testAddReturns403WhenWishlistDisabled(): void
    {
        $this->setOption('fchub_wishlist_settings', ['enabled' => 'no']);

        $request = new \WP_REST_Request('POST', '/items');
        $request->set_param('product_id', 100);

        $response = ItemsController::add($request);

        $this->assertSame(403, $response->get_status());
    }

    #[Test]
    public function testAddReturns403WhenGuestWishlistDisabled(): void
    {
        $this->setCurrentUserId(0);
        $this->setOption('fchub_wishlist_settings', ['guest_wishlist_enabled' => 'no']);

        $request = new \WP_REST_Request('POST', '/items');
        $request->set_param('product_id', 100);

        $response = ItemsController::add($request);

        $this->assertSame(403, $response->get_status());
    }

    #[Test]
    public function testAddReturns400ForMissingProductId(): void
    {
        $request = new \WP_REST_Request('POST', '/items');
        // No product_id set

        $response = ItemsController::add($request);

        $this->assertSame(400, $response->get_status());
        $data = $response->get_data();
        $this->assertFalse($data['success']);
    }

    #[Test]
    public function testAddReturns400ForZeroProductId(): void
    {
        $request = new \WP_REST_Request('POST', '/items');
        $request->set_param('product_id', 0);

        $response = ItemsController::add($request);

        $this->assertSame(400, $response->get_status());
    }

    #[Test]
    public function testToggleReturns400ForMissingProductId(): void
    {
        $request = new \WP_REST_Request('POST', '/items/toggle');
        // No product_id

        $response = ItemsController::toggle($request);

        $this->assertSame(400, $response->get_status());
    }

    #[Test]
    public function testRemoveReturns400ForMissingProductId(): void
    {
        $request = new \WP_REST_Request('DELETE', '/items');
        // No product_id

        $response = ItemsController::remove($request);

        $this->assertSame(400, $response->get_status());
    }

    #[Test]
    public function testClearAllReturns404WithoutCreatingWishlistWhenNoneExists(): void
    {
        $this->setCurrentUserId(0);
        unset($_COOKIE['fchub_wishlist_hash']);
        $GLOBALS['wpdb']->resetQueries();

        $response = ItemsController::clearAll(new \WP_REST_Request('DELETE', '/items/all'));

        $this->assertSame(404, $response->get_status());
        $this->assertStringNotContainsString('INSERT INTO', implode(' ', $GLOBALS['wpdb']->queries));
    }

    #[Test]
    public function testRemoveReturns404WithoutCreatingWishlistWhenNoneExists(): void
    {
        $this->setCurrentUserId(0);
        unset($_COOKIE['fchub_wishlist_hash']);
        $GLOBALS['wpdb']->resetQueries();

        $request = new \WP_REST_Request('DELETE', '/items');
        $request->set_param('product_id', 100);
        $response = ItemsController::remove($request);

        $this->assertSame(404, $response->get_status());
        $this->assertStringNotContainsString('INSERT INTO', implode(' ', $GLOBALS['wpdb']->queries));
    }

    #[Test]
    public function testGuestRateLimitCannotBeBypassedByUserAgentOrForgedSessionCookie(): void
    {
        $this->setCurrentUserId(0);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        $_SERVER['HTTP_USER_AGENT'] = 'Bot/1.0';

        // Exhaust the per-IP creation limit (fixed window).
        $key = 'fchub_wishlist_guest_create_' . md5('203.0.113.50');
        set_transient($key, ['count' => 30, 'expires_at' => time() + 120], 120);

        // Rotate User-Agent AND forge a non-existent session_hash cookie.
        $_SERVER['HTTP_USER_AGENT'] = 'RotatedAgent/2.0';
        $_COOKIE['fchub_wishlist_hash'] = 'forged-unknown-hash';
        $this->setWpdbMockRow(null);

        $request = new \WP_REST_Request('POST', '/items');
        $request->set_param('product_id', 100);
        $response = ItemsController::add($request);

        unset($_COOKIE['fchub_wishlist_hash'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT']);

        $this->assertSame(429, $response->get_status());
    }

    #[Test]
    public function testResolveWishlistReplacesForgedUnknownCookieHashWithFreshGeneratedHash(): void
    {
        $this->setCurrentUserId(0);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.55';
        $forgedHash = str_repeat('x', 96);
        $_COOKIE['fchub_wishlist_hash'] = $forgedHash;
        $this->setWpdbMockRow(null);

        \FChubWishlist\Http\Controllers\Pub\WishlistMutationGuard::resolveWishlist();

        $newCookieHash = $_COOKIE['fchub_wishlist_hash'] ?? '';
        unset($_COOKIE['fchub_wishlist_hash'], $_SERVER['REMOTE_ADDR']);

        $this->assertNotSame($forgedHash, $newCookieHash);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $newCookieHash);
    }
}
