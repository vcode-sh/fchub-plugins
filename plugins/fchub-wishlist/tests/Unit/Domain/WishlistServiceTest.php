<?php

declare(strict_types=1);

namespace FChubWishlist\Tests\Unit\Domain;

use FChubWishlist\Domain\WishlistService;
use FChubWishlist\Domain\Actions\AddItemAction;
use FChubWishlist\Domain\Actions\RemoveItemAction;
use FChubWishlist\Domain\Actions\ToggleItemAction;
use FChubWishlist\Domain\Actions\AddAllToCartAction;
use FChubWishlist\Domain\Context\WishlistContextResolver;
use FChubWishlist\Storage\WishlistItemRepository;
use FChubWishlist\Storage\WishlistRepository;
use FChubWishlist\Tests\Support\MockBuilder;
use FChubWishlist\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\Test;

class WishlistServiceTest extends TestCase
{
    private WishlistService $service;
    private WishlistRepository $wishlists;
    private WishlistItemRepository $items;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wishlists = $this->createStub(WishlistRepository::class);
        $this->items = $this->createStub(WishlistItemRepository::class);

        $addItem = $this->createStub(AddItemAction::class);
        $removeItem = $this->createStub(RemoveItemAction::class);
        $toggleItem = $this->createStub(ToggleItemAction::class);
        $addAllToCart = $this->createStub(AddAllToCartAction::class);
        $context = $this->createStub(WishlistContextResolver::class);

        $this->service = new WishlistService(
            $addItem,
            $removeItem,
            $toggleItem,
            $addAllToCart,
            $context,
            $this->wishlists,
            $this->items,
        );
    }

    /**
     * Rebuild service with mock repositories for tests that need expectations.
     */
    private function rebuildWithMocks(): void
    {
        $this->wishlists = $this->createMock(WishlistRepository::class);
        $this->items = $this->createMock(WishlistItemRepository::class);

        $this->service = new WishlistService(
            $this->createStub(AddItemAction::class),
            $this->createStub(RemoveItemAction::class),
            $this->createStub(ToggleItemAction::class),
            $this->createStub(AddAllToCartAction::class),
            $this->createStub(WishlistContextResolver::class),
            $this->wishlists,
            $this->items,
        );
    }

    #[Test]
    public function testGetItemsDelegatesToRepository(): void
    {
        $expected = [
            'items'    => [MockBuilder::wishlistItem()],
            'total'    => 1,
            'page'     => 1,
            'per_page' => 20,
        ];

        $this->items->method('findByWishlistIdPaginated')
            ->willReturn($expected);

        $result = $this->service->getItems(1, 1, 20);

        $this->assertSame($expected, $result);
    }

    #[Test]
    public function testIsInWishlistDelegatesToRepository(): void
    {
        $this->items->method('exists')
            ->willReturn(true);

        $this->assertTrue($this->service->isInWishlist(1, 100, 200));
    }

    #[Test]
    public function testIsInWishlistReturnsFalseWhenNotPresent(): void
    {
        $this->items->method('exists')
            ->willReturn(false);

        $this->assertFalse($this->service->isInWishlist(1, 100, 200));
    }

    #[Test]
    public function testGetItemCountReturnsCountFromWishlist(): void
    {
        $wishlist = MockBuilder::wishlist(['item_count' => 5]);

        $this->wishlists->method('find')
            ->willReturn($wishlist);

        $this->assertSame(5, $this->service->getItemCount(1));
    }

    #[Test]
    public function testGetItemCountReturnsZeroForMissingWishlist(): void
    {
        $this->wishlists->method('find')
            ->willReturn(null);

        $this->assertSame(0, $this->service->getItemCount(999));
    }

    #[Test]
    public function testClearWishlistReturnsZeroForMissingWishlist(): void
    {
        $this->wishlists->method('find')
            ->willReturn(null);

        $this->assertSame(0, $this->service->clearWishlist(999));
    }

    #[Test]
    public function testClearWishlistDeletesItemsAndRecalculates(): void
    {
        $this->rebuildWithMocks();

        $wishlist = MockBuilder::wishlist(['id' => 1, 'user_id' => 42, 'item_count' => 3]);

        $this->wishlists->expects($this->atLeastOnce())
            ->method('find')
            ->with(1)
            ->willReturn($wishlist);

        $this->items->expects($this->once())
            ->method('deleteByWishlistId')
            ->with(1)
            ->willReturn(3);

        $this->wishlists->expects($this->once())
            ->method('recalculateItemCount')
            ->with(1);

        $result = $this->service->clearWishlist(1);

        $this->assertSame(3, $result);
        $this->assertHookFired('fchub_wishlist/wishlist_cleared');
    }

    #[Test]
    public function testAddItemReturnsErrorForMissingWishlist(): void
    {
        $this->wishlists->method('find')
            ->willReturn(null);

        $result = $this->service->addItem(999, 100, 200);

        $this->assertFalse($result['success']);
        $this->assertSame('Wishlist not found.', $result['error']);
    }

    #[Test]
    public function testRemoveItemReturnsFalseForMissingWishlist(): void
    {
        $this->wishlists->method('find')
            ->willReturn(null);

        $this->assertFalse($this->service->removeItem(999, 100, 200));
    }

    #[Test]
    public function testToggleItemReturnsFailedForMissingWishlist(): void
    {
        $this->wishlists->method('find')
            ->willReturn(null);

        $result = $this->service->toggleItem(999, 100, 200);

        $this->assertSame('failed', $result['action']);
        $this->assertSame('Wishlist not found.', $result['error']);
    }

    #[Test]
    public function testGetMostWishlistedDelegatesToRepository(): void
    {
        $expected = [
            ['product_id' => 100, 'wishlist_count' => 10],
        ];

        $this->items->method('getMostWishlisted')
            ->willReturn($expected);

        $this->assertSame($expected, $this->service->getMostWishlisted(10));
    }

    #[Test]
    public function testScriptDataWithholdsNonceForGuestsAndEmitsForLoggedInUsers(): void
    {
        $this->setCurrentUserId(0);
        $guestData = \FChubWishlist\Frontend\Assets\ScriptData::build();
        $this->assertSame('', $guestData['nonce']);

        $this->setCurrentUserId(42);
        $userData = \FChubWishlist\Frontend\Assets\ScriptData::build();
        $this->assertNotSame('', $userData['nonce']);
    }

    #[Test]
    public function testAddAllToCartValidatesFromJoinedFieldsWithoutPerItemQueries(): void
    {
        $repo = $this->createStub(WishlistItemRepository::class);
        $repo->method('getItemsWithProductData')->willReturn([
            [
                'product_id'     => 10,
                'variant_id'     => 100,
                'product_title'  => 'Available Item',
                'product_status' => 'publish',
                'product_type'   => 'fluent-products',
                'variant_status' => 'active',
            ],
            [
                'product_id'     => 11,
                'variant_id'     => 101,
                'product_title'  => 'Draft Item',
                'product_status' => 'draft',
                'product_type'   => 'fluent-products',
                'variant_status' => 'active',
            ],
            [
                'product_id'     => 12,
                'variant_id'     => 102,
                'product_title'  => 'Inactive Variant Item',
                'product_status' => 'publish',
                'product_type'   => 'fluent-products',
                'variant_status' => 'inactive',
            ],
        ]);

        $GLOBALS['wpdb']->resetQueries();
        $result = (new AddAllToCartAction($repo))->execute(1);

        $this->assertSame([], $GLOBALS['wpdb']->queries);
        $this->assertCount(1, $result['items']);
        $this->assertSame(100, $result['items'][0]['variant_id']);
        $this->assertCount(2, $result['failed']);
    }

    #[Test]
    public function testDashboardWidgetPointsToSettingsWishlistRoute(): void
    {
        $this->setWpdbMockVar('5');
        $stats = \FChubWishlist\Integration\DashboardWidget::addStatCard([]);

        $this->assertCount(1, $stats);
        $this->assertStringEndsWith('admin.php?page=fluent-cart#/settings/wishlist', $stats[0]['url']);
    }

    #[Test]
    public function testHooksGetSettingsIsIsolatedPerMultisiteBlog(): void
    {
        $GLOBALS['wp_mock_current_blog_id'] = 1;
        $GLOBALS['wp_options']['fchub_wishlist_settings'] = ['enabled' => 'yes'];
        \FChubWishlist\Support\Hooks::resetCache();
        $this->assertTrue(\FChubWishlist\Support\Hooks::isEnabled());

        // Switch to blog 2 with a different option value without calling resetCache().
        $GLOBALS['wp_mock_current_blog_id'] = 2;
        $GLOBALS['wp_options']['fchub_wishlist_settings'] = ['enabled' => 'no'];
        $this->assertFalse(\FChubWishlist\Support\Hooks::isEnabled());
    }
}
