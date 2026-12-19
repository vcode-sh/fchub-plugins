<?php

declare(strict_types=1);

namespace CartShift\Core;

defined('ABSPATH') || exit();

/**
 * Feature toggles.
 *
 * Everything named here is on. Anything not named here is off unless the
 * `cartshift_feature_flags` option or the `cartshift/feature_flags` filter turns it on,
 * which is how experimental work gets switched on without shipping a constant that
 * advertises a feature nobody wrote.
 */
final class FeatureFlags
{
    // Free features — always enabled.
    public const string SUBSCRIPTIONS = 'subscriptions';
    public const string BACKGROUND_PROCESSING = 'background_processing';
    public const string WP_CLI = 'wp_cli';

    // Core module keys — always enabled.
    public const string INFRASTRUCTURE = 'infrastructure';
    public const string ADMIN = 'admin';
    public const string MIGRATION = 'migration';

    private const array FREE_FEATURES = [
        self::INFRASTRUCTURE,
        self::ADMIN,
        self::MIGRATION,
        self::SUBSCRIPTIONS,
        self::BACKGROUND_PROCESSING,
        self::WP_CLI,
    ];

    /** @param array<string, bool> $flags */
    public function __construct(
        private readonly array $flags = [],
    ) {}

    public static function fromWordPress(): self
    {
        $stored = [];

        if (! self::isFrontendRequest() || self::hasAutoloadedOption('cartshift_feature_flags')) {
            $stored = get_option('cartshift_feature_flags', []);

            if (! is_array($stored)) {
                $stored = [];
            }
        }

        /** @var array<string, bool> $filtered */
        $filtered = apply_filters('cartshift/feature_flags', $stored);

        if (! is_array($filtered)) {
            $filtered = [];
        }

        $normalised = [];
        foreach ($filtered as $key => $value) {
            $normalised[(string) $key] = (bool) $value;
        }

        return new self($normalised);
    }

    /**
     * Detect public frontend requests so an absent non-autoloaded option never
     * incurs an uncached wp_options query on visitor pageviews.
     */
    private static function isFrontendRequest(): bool
    {
        if (! function_exists('is_admin') || is_admin()) {
            return false;
        }

        if ((defined('WP_CLI') && WP_CLI) || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }

        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return false;
        }

        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return false;
        }

        return true;
    }

    private static function hasAutoloadedOption(string $option): bool
    {
        if (! function_exists('wp_load_alloptions')) {
            return false;
        }

        $allOptions = wp_load_alloptions();

        return is_array($allOptions) && array_key_exists($option, $allOptions);
    }

    public static function isAlwaysEnabled(string $flag): bool
    {
        return in_array($flag, self::FREE_FEATURES, true);
    }

    public function isEnabled(string $flag): bool
    {
        if (self::isAlwaysEnabled($flag)) {
            return true;
        }

        return $this->flags[$flag] ?? false;
    }

    /** @return array<string, bool> */
    public function all(): array
    {
        return $this->flags;
    }
}
