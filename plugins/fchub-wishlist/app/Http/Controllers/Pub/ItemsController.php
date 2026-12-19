<?php

declare(strict_types=1);

namespace FChubWishlist\Http\Controllers\Pub;

use FChubWishlist\Domain\WishlistService;
use FChubWishlist\Http\Requests\ItemRequest;

defined('ABSPATH') || exit;

final class ItemsController
{
    public static function add(\WP_REST_Request $request): \WP_REST_Response
    {
        $prepared = self::prepareItemRequest($request, true);
        if ($prepared instanceof \WP_REST_Response) {
            return $prepared;
        }

        [$wishlist, $productId, $variantId] = $prepared;
        $result = WishlistService::make()->addItem($wishlist['id'], $productId, $variantId);

        if (!empty($result['error'])) {
            return new \WP_REST_Response(['success' => false, 'message' => $result['error']], 422);
        }

        return new \WP_REST_Response([
            'success' => true,
            'data'    => [
                'item'  => ItemResponseMapper::sanitize($result['item'] ?? null),
                'count' => (int) ($result['count'] ?? 0),
            ],
        ]);
    }

    public static function remove(\WP_REST_Request $request): \WP_REST_Response
    {
        $prepared = self::prepareItemRequest($request, false);
        if ($prepared instanceof \WP_REST_Response) {
            return $prepared;
        }

        [$wishlist, $productId, $variantId] = $prepared;
        $service = WishlistService::make();
        $removed = $service->removeItem($wishlist['id'], $productId, $variantId);

        return new \WP_REST_Response([
            'success' => true,
            'data'    => [
                'removed' => $removed,
                'count'   => $removed
                    ? $service->getItemCount($wishlist['id'])
                    : (int) ($wishlist['item_count'] ?? 0),
            ],
        ]);
    }

    public static function toggle(\WP_REST_Request $request): \WP_REST_Response
    {
        $prepared = self::prepareItemRequest($request, true);
        if ($prepared instanceof \WP_REST_Response) {
            return $prepared;
        }

        [$wishlist, $productId, $variantId] = $prepared;
        $result = WishlistService::make()->toggleItem($wishlist['id'], $productId, $variantId);

        if (!empty($result['error'])) {
            return new \WP_REST_Response(['success' => false, 'message' => $result['error']], 422);
        }

        return new \WP_REST_Response([
            'success' => true,
            'data'    => [
                'action'     => $result['action'],
                'item'       => ItemResponseMapper::sanitize($result['item'] ?? null),
                'variant_id' => (int) ($result['variant_id'] ?? $result['item']['variant_id'] ?? $variantId),
                'count'      => (int) ($result['count'] ?? 0),
            ],
        ]);
    }

    public static function clearAll(\WP_REST_Request $request): \WP_REST_Response
    {
        if ($blocked = self::guard(false)) {
            return $blocked;
        }

        $wishlist = WishlistMutationGuard::resolveExistingWishlist();
        if (!$wishlist) {
            return new \WP_REST_Response(['success' => false, 'message' => __('Wishlist not found.', 'fchub-wishlist')], 404);
        }

        $removed = WishlistService::make()->clearWishlist($wishlist['id']);

        return new \WP_REST_Response([
            'success' => true,
            'data'    => [
                'removed' => $removed,
                'count'   => 0,
            ],
        ]);
    }

    /**
     * @return \WP_REST_Response|array{0: array<string, mixed>, 1: int, 2: int}
     */
    private static function prepareItemRequest(\WP_REST_Request $request, bool $mayCreate): \WP_REST_Response|array
    {
        if ($blocked = self::guard($mayCreate)) {
            return $blocked;
        }

        $validation = ItemRequest::validate($request);
        if (is_wp_error($validation)) {
            return new \WP_REST_Response(['success' => false, 'message' => $validation->get_error_message()], 400);
        }

        $wishlist = $mayCreate
            ? WishlistMutationGuard::resolveWishlist()
            : WishlistMutationGuard::resolveExistingWishlist();

        if (!$wishlist) {
            return new \WP_REST_Response(['success' => false, 'message' => __('Wishlist not found.', 'fchub-wishlist')], 404);
        }

        return [$wishlist, ItemRequest::getProductId($request), ItemRequest::getVariantId($request)];
    }

    private static function guard(bool $mayCreate = true): ?\WP_REST_Response
    {
        return WishlistMutationGuard::assertAllowed(
            __('Guest wishlists are disabled. Please sign in to manage your wishlist.', 'fchub-wishlist'),
            $mayCreate
        );
    }
}
