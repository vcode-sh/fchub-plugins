<?php

declare(strict_types=1);

namespace FChubWishlist\Frontend\Hooks;

use FChubWishlist\Support\Hooks;

defined('ABSPATH') || exit;

final class CounterBadgeHook
{
    public static function register(): void
    {
        if (!Hooks::isEnabled() || Hooks::getSetting('counter_badge_enabled', 'yes') !== 'yes') {
            return;
        }

        add_action('wp_footer', [self::class, 'render'], 10);
    }

    public static function render(): void
    {
        if (!Hooks::isEnabled()) {
            return;
        }

        include FCHUB_WISHLIST_PATH . 'views/counter-badge.php';
    }
}
