<?php

declare(strict_types=1);

namespace FChubWishlist\Support;

defined('ABSPATH') || exit;

final class Hooks
{
    /** @var array<int, array<string, mixed>> */
    private static array $settingsCache = [];

    private static bool $invalidationHooked = false;

    /**
     * Clear the per-request settings memoization cache.
     */
    public static function resetCache(): void
    {
        self::$settingsCache = [];
    }

    /**
     * Get a setting value with fallback to defaults.
     */
    public static function getSetting(string $key, mixed $default = null): mixed
    {
        $settings = self::getSettings();

        if (array_key_exists($key, $settings)) {
            return $settings[$key];
        }

        return $default ?? (Constants::DEFAULT_SETTINGS[$key] ?? null);
    }

    /**
     * Get all settings merged with defaults (memoised per blog per request).
     *
     * @return array<string, mixed>
     */
    public static function getSettings(): array
    {
        self::registerInvalidationHooks();
        $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;

        if (!isset(self::$settingsCache[$blogId])) {
            $settings = get_option(Constants::OPTION_SETTINGS, []);
            self::$settingsCache[$blogId] = array_merge(
                Constants::DEFAULT_SETTINGS,
                is_array($settings) ? $settings : []
            );
        }

        return self::$settingsCache[$blogId];
    }

    private static function registerInvalidationHooks(): void
    {
        if (self::$invalidationHooked) {
            return;
        }

        self::$invalidationHooked = true;
        $option = Constants::OPTION_SETTINGS;
        add_action("update_option_{$option}", [self::class, 'resetCache']);
        add_action("add_option_{$option}", [self::class, 'resetCache']);
        add_action("delete_option_{$option}", [self::class, 'resetCache']);
    }

    /**
     * Check whether the wishlist feature is globally enabled.
     */
    public static function isEnabled(): bool
    {
        return self::getSetting('enabled', 'yes') === 'yes';
    }

    /**
     * Check whether guest wishlist functionality is enabled.
     */
    public static function isGuestEnabled(): bool
    {
        return self::getSetting('guest_wishlist_enabled', 'yes') === 'yes';
    }

    /**
     * Get the current user's FluentCart customer ID if available.
     */
    public static function getCustomerId(int $userId): ?int
    {
        if (!function_exists('fluent_cart_api')) {
            return null;
        }

        try {
            $customer = fluent_cart_api()->getCustomerByUserId($userId);
            return $customer ? (int) $customer->id : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
