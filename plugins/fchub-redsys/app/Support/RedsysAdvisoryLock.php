<?php

declare(strict_types=1);

namespace FChubRedsys\Support;

/**
 * Atomic MySQL advisory lock (GET_LOCK / RELEASE_LOCK) with a token-verified
 * wp_options fallback when $wpdb is unavailable (e.g., isolated unit tests).
 */
final class RedsysAdvisoryLock
{
    /** @var array<string, string> Lock names held by this PHP process => owner token */
    private static array $heldLocks = [];

    public static function buildLockName(string $namespace, string $identity): string
    {
        $cleanNamespace = preg_replace('/[^a-z0-9_]/', '', strtolower($namespace));
        $cleanNamespace = substr($cleanNamespace ?? '', 0, 12);

        return 'fchub_rs_' . $cleanNamespace . '_' . substr(hash('sha256', $namespace . ':' . $identity), 0, 40);
    }

    public static function acquire(string $lockName, string $fallbackOptionName, int $ttl, int $waitSeconds = 0): ?string
    {
        $token = bin2hex(random_bytes(16));
        $wpdb = self::resolveWpdb();

        if ($wpdb !== null) {
            if (isset(self::$heldLocks[$lockName])) {
                return null;
            }

            $acquired = self::wpdbQueryVar($wpdb, 'SELECT GET_LOCK(%s, %d)', [$lockName, max(0, $waitSeconds)]);
            if ($acquired !== null && (int) $acquired === 1) {
                self::$heldLocks[$lockName] = $token;

                return $token;
            }

            return null;
        }

        return self::acquireViaOption($fallbackOptionName, $ttl, $token) ? $token : null;
    }

    public static function release(string $lockName, string $fallbackOptionName, string $token): void
    {
        $wpdb = self::resolveWpdb();

        if ($wpdb !== null) {
            if (!isset(self::$heldLocks[$lockName]) || !hash_equals(self::$heldLocks[$lockName], $token)) {
                return;
            }

            unset(self::$heldLocks[$lockName]);
            self::wpdbQueryVar($wpdb, 'SELECT RELEASE_LOCK(%s)', [$lockName]);

            return;
        }

        if (self::lockTokenMatches($fallbackOptionName, $token)) {
            delete_option($fallbackOptionName);
        }
    }

    public static function isLocked(string $lockName, string $fallbackOptionName): bool
    {
        $wpdb = self::resolveWpdb();

        if ($wpdb !== null) {
            if (isset(self::$heldLocks[$lockName])) {
                return true;
            }

            $free = self::wpdbQueryVar($wpdb, 'SELECT IS_FREE_LOCK(%s)', [$lockName]);

            return $free !== null && (int) $free === 0;
        }

        $existing = self::readLockOption($fallbackOptionName);
        if ($existing === null) {
            return false;
        }

        if (self::hasExpired($existing)) {
            self::deleteOptionIfStillMatches($fallbackOptionName, $existing);

            return false;
        }

        return true;
    }

    /**
     * Runs a callback under a short-lived advisory lock. Fails closed by returning
     * $onContention when the lock cannot be acquired.
     *
     * @template T
     * @template TFallback
     * @param callable(): T $callback
     * @param TFallback $onContention
     * @return T|TFallback
     */
    public static function withLock(
        string $lockName,
        string $fallbackOptionName,
        int $ttl,
        int $waitSeconds,
        callable $callback,
        mixed $onContention = null
    ): mixed {
        $token = self::acquire($lockName, $fallbackOptionName, $ttl, $waitSeconds);
        if ($token === null) {
            return $onContention;
        }

        try {
            return $callback();
        } finally {
            self::release($lockName, $fallbackOptionName, $token);
        }
    }

    public static function resetHeldLocks(): void
    {
        self::$heldLocks = [];
    }

    private static function acquireViaOption(string $optionName, int $ttl, string $token): bool
    {
        $existing = self::readLockOption($optionName);

        if ($existing !== null && !self::hasExpired($existing)) {
            return false;
        }

        if ($existing !== null) {
            self::deleteOptionIfStillMatches($optionName, $existing);
        }

        $now = time();
        $payload = [
            'acquired_at' => $now,
            'expires_at' => $now + $ttl,
            'token' => $token,
        ];

        return function_exists('add_option')
            && add_option($optionName, $payload, '', false)
            && self::lockTokenMatches($optionName, $token);
    }

    /**
     * @return array{acquired_at?: int, expires_at?: int, token?: string}|null
     */
    private static function readLockOption(string $optionName): ?array
    {
        $lock = get_option($optionName, null);

        return is_array($lock) ? $lock : null;
    }

    /**
     * @param array{acquired_at?: int, expires_at?: int, token?: string} $lock
     */
    private static function hasExpired(array $lock): bool
    {
        return (int) ($lock['expires_at'] ?? 0) <= time();
    }

    private static function lockTokenMatches(string $optionName, string $token): bool
    {
        $lock = self::readLockOption($optionName);

        return is_array($lock)
            && isset($lock['token'])
            && hash_equals((string) $lock['token'], $token);
    }

    /**
     * @param array{acquired_at?: int, expires_at?: int, token?: string} $expected
     */
    private static function deleteOptionIfStillMatches(string $optionName, array $expected): void
    {
        $current = self::readLockOption($optionName);

        if (
            $current === null
            || (int) ($current['acquired_at'] ?? 0) !== (int) ($expected['acquired_at'] ?? 0)
            || (int) ($current['expires_at'] ?? 0) !== (int) ($expected['expires_at'] ?? 0)
            || !hash_equals((string) ($expected['token'] ?? ''), (string) ($current['token'] ?? ''))
        ) {
            return;
        }

        delete_option($optionName);
    }

    /**
     * @param list<int|string> $params
     */
    private static function wpdbQueryVar(object $wpdb, string $query, array $params): mixed
    {
        if (!method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_var')) {
            return null;
        }

        $sql = $wpdb->prepare($query, ...$params);
        if (!is_string($sql)) {
            return null;
        }

        return $wpdb->get_var($sql);
    }

    private static function resolveWpdb(): ?object
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (
            is_object($wpdb)
            && method_exists($wpdb, 'prepare')
            && method_exists($wpdb, 'get_var')
        ) {
            return $wpdb;
        }

        return null;
    }
}
