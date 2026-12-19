<?php

declare(strict_types=1);

namespace FChubWishlist\Http\Controllers\Pub;

use FChubWishlist\Domain\GuestSession;
use FChubWishlist\Storage\Queries\WishlistItemsQuery;
use FChubWishlist\Support\Hooks;

defined('ABSPATH') || exit;

final class StatusController
{
    public static function items(\WP_REST_Request $request): \WP_REST_Response
    {
        $page = max(1, absint($request->get_param('page') ?? 1));
        $perPage = min(100, max(1, absint($request->get_param('per_page') ?? 20)));

        if (!Hooks::isEnabled() || (!get_current_user_id() && !Hooks::isGuestEnabled())) {
            return self::emptyItemsResponse($page, $perPage);
        }

        $wishlist = WishlistMutationGuard::resolveExistingWishlist();
        if (!$wishlist || (int) ($wishlist['item_count'] ?? 0) === 0) {
            return self::emptyItemsResponse($page, $perPage);
        }

        $queryArgs = apply_filters('fchub_wishlist/items_query', [
            'wishlist_id' => (int) $wishlist['id'],
            'page'        => $page,
            'per_page'    => $perPage,
        ]);
        if (is_array($queryArgs)) {
            $page = max(1, absint($queryArgs['page'] ?? $page));
            $perPage = min(100, max(1, absint($queryArgs['per_page'] ?? $perPage)));
        }

        $query = new WishlistItemsQuery();
        $userId = get_current_user_id();

        if ($userId > 0) {
            $result = $query->getItemsForUser($userId, $page, $perPage);
        } else {
            $hash = GuestSession::getHash();
            if ($hash === '') {
                return self::emptyItemsResponse($page, $perPage);
            }
            $result = $query->getItemsForGuest($hash, $page, $perPage);
        }

        $enriched = array_map(static function (array $item): array {
            $item = apply_filters('fchub_wishlist/enriched_item', $item);
            unset($item['id'], $item['wishlist_id']);
            return $item;
        }, $result['items']);

        return self::noStoreResponse([
            'success' => true,
            'data'    => [
                'items'    => $enriched,
                'total'    => $result['total'],
                'page'     => $page,
                'per_page' => $perPage,
            ],
        ]);
    }

    public static function status(\WP_REST_Request $request): \WP_REST_Response
    {
        if (!Hooks::isEnabled() || (!get_current_user_id() && !Hooks::isGuestEnabled())) {
            return self::emptyStatusResponse();
        }

        $wishlist = WishlistMutationGuard::resolveExistingWishlist();
        if (!$wishlist) {
            return self::emptyStatusResponse();
        }

        $pairs = (new WishlistItemsQuery())->getProductIdsInWishlist((int) $wishlist['id']);

        return self::noStoreResponse([
            'success' => true,
            'data'    => [
                'items' => $pairs,
                'count' => count($pairs),
            ],
        ]);
    }

    private static function emptyItemsResponse(int $page = 1, int $perPage = 20): \WP_REST_Response
    {
        return self::noStoreResponse([
            'success' => true,
            'data'    => ['items' => [], 'total' => 0, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    private static function emptyStatusResponse(): \WP_REST_Response
    {
        return self::noStoreResponse([
            'success' => true,
            'data'    => ['items' => [], 'count' => 0],
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function noStoreResponse(array $payload): \WP_REST_Response
    {
        $response = new \WP_REST_Response($payload);
        $response->header('Cache-Control', 'no-store, private');

        return $response;
    }
}
