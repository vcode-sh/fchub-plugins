<?php

declare(strict_types=1);

namespace FChubWishlist\Domain\Actions;

use FChubWishlist\Domain\Context\VariantResolver;
use FChubWishlist\Storage\WishlistItemRepository;
use FChubWishlist\Storage\WishlistRepository;

defined('ABSPATH') || exit;

class ToggleItemAction
{
    private AddItemAction $addItem;
    private RemoveItemAction $removeItem;
    private WishlistRepository $wishlists;
    private VariantResolver $variantResolver;
    private ?WishlistItemRepository $items;

    public function __construct(
        AddItemAction $addItem,
        RemoveItemAction $removeItem,
        WishlistRepository $wishlists,
        ?VariantResolver $variantResolver = null,
        ?WishlistItemRepository $items = null,
    ) {
        $this->addItem = $addItem;
        $this->removeItem = $removeItem;
        $this->wishlists = $wishlists;
        $this->variantResolver = $variantResolver ?? new VariantResolver();
        $this->items = $items;
    }

    /**
     * Toggle an item in the wishlist: remove if present, add if absent.
     *
     * Checks existence before calling AddItemAction so users can always remove
     * deactivated/unpublished products or legacy variant_id = 0 rows.
     *
     * @return array{action: string, item: array|null, variant_id: int, count: int, error: string}
     */
    public function execute(array $wishlist, int $productId, int $variantId): array
    {
        $wishlistId = (int) $wishlist['id'];
        $resolvedVariantId = $variantId > 0
            ? $variantId
            : $this->variantResolver->resolve($productId, $variantId);

        $existing = $this->findExistingItem($wishlistId, $productId, $variantId, $resolvedVariantId);
        if ($existing !== null) {
            return $this->removeExisting($wishlist, $productId, (int) $existing['variant_id']);
        }

        $result = $this->addItem->execute($wishlist, $productId, $resolvedVariantId);

        if ($result['success']) {
            return [
                'action'     => 'added',
                'item'       => $result['item'],
                'variant_id' => (int) ($result['item']['variant_id'] ?? $resolvedVariantId),
                'count'      => $result['count'],
                'error'      => '',
            ];
        }

        if ($result['error'] === AddItemAction::ERROR_DUPLICATE) {
            return $this->removeExisting($wishlist, $productId, $resolvedVariantId);
        }

        return [
            'action'     => 'failed',
            'item'       => null,
            'variant_id' => $resolvedVariantId,
            'count'      => $result['count'],
            'error'      => $result['error'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findExistingItem(int $wishlistId, int $productId, int $rawVariantId, int $resolvedVariantId): ?array
    {
        if ($this->items === null) {
            return null;
        }

        $item = $this->items->findByProductAndVariant($wishlistId, $productId, $resolvedVariantId);
        if ($item === null && $rawVariantId === 0 && $resolvedVariantId !== 0) {
            $item = $this->items->findByProductAndVariant($wishlistId, $productId, 0);
        }

        return $item;
    }

    /**
     * @return array{action: string, item: array|null, variant_id: int, count: int, error: string}
     */
    private function removeExisting(array $wishlist, int $productId, int $targetVariantId): array
    {
        $removed = $this->removeItem->execute($wishlist, $productId, $targetVariantId);
        $newCount = $this->wishlists->getItemCount((int) $wishlist['id']);

        return [
            'action'     => $removed ? 'removed' : 'failed',
            'item'       => null,
            'variant_id' => $targetVariantId,
            'count'      => $newCount,
            'error'      => $removed ? '' : 'Could not remove wishlist item.',
        ];
    }
}
