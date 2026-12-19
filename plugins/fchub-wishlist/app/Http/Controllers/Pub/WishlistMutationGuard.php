<?php

declare(strict_types=1);

namespace FChubWishlist\Http\Controllers\Pub;

use FChubWishlist\Domain\Context\WishlistContextResolver;
use FChubWishlist\Domain\GuestSession;
use FChubWishlist\Storage\WishlistRepository;
use FChubWishlist\Support\Hooks;

defined('ABSPATH') || exit;

final class WishlistMutationGuard
{
    private const GUEST_CREATE_WINDOW_SECONDS = 300;
    private const GUEST_CREATE_MAX_ATTEMPTS = 30;
    private const GUEST_CREATE_RATE_LIMIT_KEY = 'fchub_wishlist_guest_create_';

    private static ?string $lookedUpHash = null;
    /** @var array<string, mixed>|null */
    private static ?array $lookedUpWishlist = null;

    public static function resetCache(): void
    {
        self::$lookedUpHash = null;
        self::$lookedUpWishlist = null;
    }

    public static function assertAllowed(string $guestMessage, bool $mayCreate = true): ?\WP_REST_Response
    {
        if (!Hooks::isEnabled()) {
            return new \WP_REST_Response(['success' => false, 'message' => __('Wishlist is currently disabled.', 'fchub-wishlist')], 403);
        }

        if (!get_current_user_id() && !Hooks::isGuestEnabled()) {
            return new \WP_REST_Response(['success' => false, 'message' => $guestMessage], 403);
        }

        if ($mayCreate && !get_current_user_id() && Hooks::isGuestEnabled()) {
            $hash = GuestSession::getHash();
            if (($hash === '' || self::findGuestByHash($hash) === null) && !self::canCreateGuestWishlist()) {
                return new \WP_REST_Response([
                    'success' => false,
                    'message' => __('Too many wishlist creation attempts. Please wait a few minutes and try again.', 'fchub-wishlist'),
                ], 429);
            }
        }

        return null;
    }

    public static function resolveExistingWishlist(): ?array
    {
        return Hooks::isEnabled() ? WishlistContextResolver::make()->findCurrent() : null;
    }

    public static function resolveWishlist(): ?array
    {
        if (!Hooks::isEnabled()) {
            return null;
        }

        $resolver = WishlistContextResolver::make();
        if ($userId = get_current_user_id()) {
            return $resolver->getOrCreateForUser($userId);
        }

        if (!Hooks::isGuestEnabled()) {
            return null;
        }

        $hash = GuestSession::getHash();
        if ($hash !== '' && ($existing = self::findGuestByHash($hash))) {
            return $existing;
        }

        if (!self::canCreateGuestWishlist()) {
            return null;
        }

        // Always mint a fresh random hash when no existing wishlist matches
        // to prevent cookie fixation and strict-MySQL length/charset failures.
        $freshHash = GuestSession::generateHash();
        GuestSession::setHash($freshHash);
        $wishlist = $resolver->getOrCreateForGuest($freshHash);
        if ($wishlist) {
            self::registerGuestWishlistCreation();
            self::$lookedUpHash = $freshHash;
            self::$lookedUpWishlist = $wishlist;
        }

        return $wishlist;
    }

    /** @return array<string, mixed>|null */
    private static function findGuestByHash(string $hash): ?array
    {
        if (self::$lookedUpHash !== $hash) {
            self::$lookedUpHash = $hash;
            self::$lookedUpWishlist = (new WishlistRepository())->findBySessionHash($hash);
        }

        return self::$lookedUpWishlist;
    }

    private static function canCreateGuestWishlist(): bool
    {
        $state = get_transient(self::buildRateLimitKey());
        if (!is_array($state) || ((int) ($state['expires_at'] ?? 0) > 0 && time() >= (int) $state['expires_at'])) {
            return true;
        }

        $max = max(1, (int) apply_filters('fchub_wishlist/guest_create_rate_limit', self::GUEST_CREATE_MAX_ATTEMPTS));
        return (int) ($state['count'] ?? 0) < $max;
    }

    private static function registerGuestWishlistCreation(): void
    {
        $key = self::buildRateLimitKey();
        $now = time();
        $state = get_transient($key);
        $expiresAt = is_array($state) ? (int) ($state['expires_at'] ?? 0) : 0;
        $expired = !is_array($state) || ($expiresAt > 0 && $now >= $expiresAt);

        $count = $expired ? 0 : (int) ($state['count'] ?? 0);
        $expiresAt = ($expired || $expiresAt <= $now) ? ($now + self::GUEST_CREATE_WINDOW_SECONDS) : $expiresAt;

        set_transient($key, ['count' => $count + 1, 'expires_at' => $expiresAt], max(1, $expiresAt - $now));
    }

    private static function buildRateLimitKey(): string
    {
        $remoteAddr = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ip = (string) apply_filters('fchub_wishlist/client_ip', $remoteAddr);

        return self::GUEST_CREATE_RATE_LIMIT_KEY . md5($ip);
    }
}
