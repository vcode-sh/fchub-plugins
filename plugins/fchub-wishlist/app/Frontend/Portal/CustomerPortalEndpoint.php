<?php

declare(strict_types=1);

namespace FChubWishlist\Frontend\Portal;

use FChubWishlist\Frontend\Assets\ScriptData;
use FChubWishlist\Frontend\Shortcode\WishlistShortcode;
use FChubWishlist\Domain\WishlistService;
use FChubWishlist\Storage\WishlistItemRepository;
use FChubWishlist\Support\Hooks;

defined('ABSPATH') || exit;

final class CustomerPortalEndpoint
{
    private const ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none">'
        . '<path d="M10 17.05L8.95 16.1C4.95 12.47 2.5 10.24 2.5 7.5C2.5 5.26 4.26 3.5 6.5 3.5'
        . 'C7.74 3.5 8.93 4.07 10 5.04C11.07 4.07 12.26 3.5 13.5 3.5C15.74 3.5 17.5 5.26 17.5 7.5'
        . 'C17.5 10.24 15.05 12.47 11.05 16.1L10 17.05ZM13.5 5C12.58 5 11.56 5.57 10.75 6.46L10 7.29'
        . 'L9.25 6.46C8.44 5.57 7.42 5 6.5 5C5.12 5 4 6.12 4 7.5C4 9.53 6.22 11.53 9.63 14.81'
        . 'L10 15.15L10.37 14.81C13.78 11.53 16 9.53 16 7.5C16 6.12 14.88 5 13.5 5Z" fill="currentColor"/></svg>';

    public static function register(): void
    {
        if (!function_exists('fluent_cart_api') || !Hooks::isEnabled()) {
            return;
        }

        fluent_cart_api()->addCustomerDashboardEndpoint('wishlist', [
            'title'           => __('My Wishlist', 'fchub-wishlist'),
            'icon_svg'        => self::ICON_SVG,
            'render_callback' => [self::class, 'render'],
        ]);
    }

    public static function render(): void
    {
        if (!Hooks::isEnabled()) {
            return;
        }

        wp_enqueue_style(
            'fchub-wishlist',
            FCHUB_WISHLIST_URL . 'assets/css/wishlist.css',
            [],
            FCHUB_WISHLIST_VERSION
        );

        wp_enqueue_script(
            'fchub-wishlist',
            FCHUB_WISHLIST_URL . 'assets/js/wishlist.js',
            [],
            FCHUB_WISHLIST_VERSION,
            true
        );

        wp_localize_script('fchub-wishlist', 'fchubWishlistVars', ScriptData::build());

        $service = WishlistService::make();
        $wishlist = $service->findWishlist();

        $page = max(1, absint(filter_input(INPUT_GET, 'wishlist_page', FILTER_VALIDATE_INT) ?: 1));
        $perPage = min(100, max(1, (int) apply_filters('fchub_wishlist/portal_items_per_page', 20)));

        $items = [];
        $pagination = [
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => 0,
            'total_pages' => 0,
        ];

        if ($wishlist) {
            $itemRepo = new WishlistItemRepository();
            $result = $itemRepo->getItemsWithProductDataPaginated((int) $wishlist['id'], $page, $perPage);
            $items = $result['items'];
            $pagination['total'] = (int) $result['total'];
            $pagination['total_pages'] = (int) ceil(((int) $result['total']) / $perPage);
            WishlistShortcode::primeItemPostCaches($items);
        }

        include FCHUB_WISHLIST_PATH . 'views/customer-portal.php';
    }
}
