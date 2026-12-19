<?php

declare(strict_types=1);

namespace FChubWishlist\Domain\Actions;

use FChubWishlist\Storage\WishlistItemRepository;

defined('ABSPATH') || exit;

class AddAllToCartAction
{
    private WishlistItemRepository $items;

    public function __construct(WishlistItemRepository $items)
    {
        $this->items = $items;
    }

    /**
     * Validate all wishlist items for cart addition using the joined product
     * and variant status fields (zero per-item follow-up queries).
     *
     * @return array{items: array<int, array{variant_id: int, product_id: int, product_title: string}>,
     *               failed: array<int, array{product_id: int, variant_id: int, reason: string}>}
     */
    public function execute(int $wishlistId): array
    {
        $wishlistItems = $this->items->getItemsWithProductData($wishlistId);

        $validItems = [];
        $failed = [];

        foreach ($wishlistItems as $item) {
            $productId = (int) $item['product_id'];
            $variantId = (int) $item['variant_id'];
            $productStatus = (string) ($item['product_status'] ?? '');
            $productType = (string) ($item['product_type'] ?? '');
            $isPublishedProduct = $productStatus === 'publish'
                && ($productType === '' || $productType === 'fluent-products');

            if (!$isPublishedProduct) {
                $failed[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'reason'     => 'Product no longer available.',
                ];
                continue;
            }

            if ($variantId > 0 && ($item['variant_status'] ?? '') !== 'active') {
                $failed[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'reason'     => 'Variant is no longer available for purchase.',
                ];
                continue;
            }

            $validItems[] = [
                'variant_id'    => $variantId,
                'product_id'    => $productId,
                'product_title' => $item['product_title'] ?? '',
            ];
        }

        return [
            'items'  => $validItems,
            'failed' => $failed,
        ];
    }
}
