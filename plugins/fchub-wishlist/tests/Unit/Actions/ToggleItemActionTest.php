<?php

declare(strict_types=1);

namespace FChubWishlist\Tests\Unit\Actions;

use FChubWishlist\Domain\Actions\AddItemAction;
use FChubWishlist\Domain\Actions\RemoveItemAction;
use FChubWishlist\Domain\Actions\ToggleItemAction;
use FChubWishlist\Domain\Context\VariantResolver;
use FChubWishlist\Storage\WishlistItemRepository;
use FChubWishlist\Storage\WishlistRepository;
use FChubWishlist\Tests\Support\MockBuilder;
use FChubWishlist\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ToggleItemActionTest extends TestCase
{
    #[Test]
    public function testToggleAddsWhenNotPresent(): void
    {
        $wishlist = MockBuilder::wishlist(['id' => 1, 'item_count' => 2]);

        $addItem = $this->createStub(AddItemAction::class);
        $addItem->method('execute')
            ->willReturn([
                'success' => true,
                'item'    => MockBuilder::wishlistItem(),
                'count'   => 3,
                'error'   => '',
            ]);

        $removeItem = $this->createStub(RemoveItemAction::class);
        $wishlists = $this->createStub(WishlistRepository::class);

        $action = new ToggleItemAction($addItem, $removeItem, $wishlists);
        $result = $action->execute($wishlist, 100, 200);

        $this->assertSame('added', $result['action']);
        $this->assertSame(3, $result['count']);
        $this->assertNotNull($result['item']);
        $this->assertSame('', $result['error']);
    }

    #[Test]
    public function testToggleRemovesWhenPresent(): void
    {
        $wishlist = MockBuilder::wishlist(['id' => 1, 'item_count' => 3]);

        $addItem = $this->createStub(AddItemAction::class);
        $addItem->method('execute')
            ->willReturn([
                'success' => false,
                'item'    => null,
                'count'   => 3,
                'error'   => AddItemAction::ERROR_DUPLICATE,
            ]);

        $removeItem = $this->createStub(RemoveItemAction::class);
        $removeItem->method('execute')
            ->willReturn(true);
        $wishlists = $this->createStub(WishlistRepository::class);
        $wishlists->method('getItemCount')->willReturn(2);

        $action = new ToggleItemAction($addItem, $removeItem, $wishlists);
        $result = $action->execute($wishlist, 100, 200);

        $this->assertSame('removed', $result['action']);
        $this->assertSame(2, $result['count']);
        $this->assertNull($result['item']);
        $this->assertSame('', $result['error']);
    }

    #[Test]
    public function testToggleAddFailureReturnsError(): void
    {
        $wishlist = MockBuilder::wishlist(['id' => 1, 'item_count' => 100]);

        $addItem = $this->createStub(AddItemAction::class);
        $addItem->method('execute')
            ->willReturn([
                'success' => false,
                'item'    => null,
                'count'   => 100,
                'error'   => 'Wishlist is full.',
            ]);

        $removeItem = $this->createStub(RemoveItemAction::class);
        $wishlists = $this->createStub(WishlistRepository::class);

        $action = new ToggleItemAction($addItem, $removeItem, $wishlists);
        $result = $action->execute($wishlist, 100, 200);

        $this->assertSame('failed', $result['action']);
        $this->assertSame(100, $result['count']);
        $this->assertSame('Wishlist is full.', $result['error']);
    }

    #[Test]
    public function testToggleRemoveFailureStillReturnsRemovedAction(): void
    {
        $wishlist = MockBuilder::wishlist(['id' => 1, 'item_count' => 3]);

        $addItem = $this->createStub(AddItemAction::class);
        $addItem->method('execute')
            ->willReturn([
                'success' => false,
                'item'    => null,
                'count'   => 3,
                'error'   => AddItemAction::ERROR_DUPLICATE,
            ]);

        // Remove returns false (item not found internally)
        $removeItem = $this->createStub(RemoveItemAction::class);
        $removeItem->method('execute')
            ->willReturn(false);
        $wishlists = $this->createStub(WishlistRepository::class);
        $wishlists->method('getItemCount')->willReturn(3);

        $action = new ToggleItemAction($addItem, $removeItem, $wishlists);
        $result = $action->execute($wishlist, 100, 200);

        $this->assertSame('failed', $result['action']);
        $this->assertSame(3, $result['count']);
        $this->assertSame('Could not remove wishlist item.', $result['error']);
    }

    #[Test]
    public function testToggleResolvesDefaultVariantWhenVariantIdIsZero(): void
    {
        $wishlist = MockBuilder::wishlist(['id' => 1, 'item_count' => 1]);

        $resolver = $this->createMock(VariantResolver::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->with(100, 0)
            ->willReturn(200);

        $addItem = $this->createMock(AddItemAction::class);
        $addItem->expects($this->once())
            ->method('execute')
            ->with($wishlist, 100, 200)
            ->willReturn([
                'success' => false,
                'item'    => null,
                'count'   => 1,
                'error'   => AddItemAction::ERROR_DUPLICATE,
            ]);

        $removeItem = $this->createMock(RemoveItemAction::class);
        $removeItem->expects($this->once())
            ->method('execute')
            ->with($wishlist, 100, 200)
            ->willReturn(true);

        $wishlists = $this->createStub(WishlistRepository::class);
        $wishlists->method('getItemCount')->willReturn(0);

        $action = new ToggleItemAction($addItem, $removeItem, $wishlists, $resolver);
        $result = $action->execute($wishlist, 100, 0);

        $this->assertSame('removed', $result['action']);
        $this->assertSame(0, $result['count']);
    }

    #[Test]
    public function testRemoveItemResolvesDefaultVariantWhenVariantIdIsZero(): void
    {
        $wishlist = MockBuilder::wishlist(['id' => 1, 'user_id' => 42, 'item_count' => 1]);

        $resolver = $this->createMock(VariantResolver::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->with(100, 0)
            ->willReturn(200);

        $items = $this->createMock(WishlistItemRepository::class);
        $items->expects($this->once())
            ->method('findByProductAndVariant')
            ->with(1, 100, 200)
            ->willReturn(['id' => 55, 'wishlist_id' => 1, 'product_id' => 100, 'variant_id' => 200]);
        $items->expects($this->once())
            ->method('delete')
            ->with(55)
            ->willReturn(true);

        $wishlists = $this->createMock(WishlistRepository::class);
        $wishlists->expects($this->once())->method('decrementItemCount')->with(1);

        $action = new RemoveItemAction($items, $wishlists, $resolver);

        $this->assertTrue($action->execute($wishlist, 100, 0));
    }

    #[Test]
    public function testToggleRemovesExistingDeactivatedItemWithoutCallingAddItem(): void
    {
        $wishlist = MockBuilder::wishlist(['id' => 1, 'item_count' => 1]);

        $addItem = $this->createMock(AddItemAction::class);
        $addItem->expects($this->never())->method('execute');

        $removeItem = $this->createMock(RemoveItemAction::class);
        $removeItem->expects($this->once())
            ->method('execute')
            ->with($wishlist, 100, 200)
            ->willReturn(true);

        $items = $this->createMock(WishlistItemRepository::class);
        $items->expects($this->once())
            ->method('findByProductAndVariant')
            ->with(1, 100, 200)
            ->willReturn(['id' => 10, 'wishlist_id' => 1, 'product_id' => 100, 'variant_id' => 200]);

        $wishlists = $this->createStub(WishlistRepository::class);
        $wishlists->method('getItemCount')->willReturn(0);

        $action = new ToggleItemAction($addItem, $removeItem, $wishlists, null, $items);
        $result = $action->execute($wishlist, 100, 200);

        $this->assertSame('removed', $result['action']);
        $this->assertSame(200, $result['variant_id']);
        $this->assertSame(0, $result['count']);
    }

    #[Test]
    public function testToggleRemovesLegacyVariantZeroRowBeforeAdding(): void
    {
        $wishlist = MockBuilder::wishlist(['id' => 1, 'item_count' => 1]);

        $resolver = $this->createMock(VariantResolver::class);
        $resolver->expects($this->once())->method('resolve')->with(100, 0)->willReturn(200);

        $addItem = $this->createMock(AddItemAction::class);
        $addItem->expects($this->never())->method('execute');

        $items = $this->createMock(WishlistItemRepository::class);
        $items->expects($this->exactly(2))
            ->method('findByProductAndVariant')
            ->willReturnCallback(static fn(int $wid, int $pid, int $vid): ?array => $vid === 0
                ? ['id' => 12, 'wishlist_id' => 1, 'product_id' => 100, 'variant_id' => 0]
                : null);

        $removeItem = $this->createMock(RemoveItemAction::class);
        $removeItem->expects($this->once())
            ->method('execute')
            ->with($wishlist, 100, 0)
            ->willReturn(true);

        $wishlists = $this->createStub(WishlistRepository::class);
        $wishlists->method('getItemCount')->willReturn(0);

        $action = new ToggleItemAction($addItem, $removeItem, $wishlists, $resolver, $items);
        $result = $action->execute($wishlist, 100, 0);

        $this->assertSame('removed', $result['action']);
        $this->assertSame(0, $result['variant_id']);
    }
}
