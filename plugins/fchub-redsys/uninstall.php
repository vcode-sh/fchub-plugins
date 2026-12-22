<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

$fchubRedsysCleanupSite = static function (): void {
    global $wpdb;

    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('fchub_redsys/subscription_renewal');
        as_unschedule_all_actions('', [], 'fchub-redsys-subscription-renewals');
    }

    if (isset($wpdb) && is_object($wpdb) && isset($wpdb->options)) {
        $prefixes = [
            'fchub_redsys_',
            '_transient_fchub_redsys_',
            '_transient_timeout_fchub_redsys_',
        ];

        foreach ($prefixes as $prefix) {
            $like = $wpdb->esc_like($prefix) . '%';
            $seen = [];

            while (true) {
                $optionNames = $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 500",
                        $like
                    )
                );

                if (!is_array($optionNames) || $optionNames === []) {
                    break;
                }

                $progressed = false;

                foreach ($optionNames as $optionName) {
                    if (!is_string($optionName) || $optionName === '' || isset($seen[$optionName])) {
                        continue;
                    }

                    $seen[$optionName] = true;

                    if (function_exists('delete_option')) {
                        delete_option($optionName);
                    } else {
                        $wpdb->delete($wpdb->options, ['option_name' => $optionName], ['%s']);
                    }

                    $progressed = true;
                }

                if (!$progressed) {
                    break;
                }
            }
        }
    }

    if (class_exists(\FluentCart\App\Models\Meta::class)) {
        \FluentCart\App\Models\Meta::query()
            ->where('meta_key', 'fluent_cart_payment_settings_redsys')
            ->where('object_type', 'option')
            ->delete();
    } elseif (isset($wpdb) && is_object($wpdb) && isset($wpdb->prefix)) {
        $metaTable = $wpdb->prefix . 'fct_meta';
        $existingTable = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($metaTable))
        );

        if ($existingTable === $metaTable) {
            $wpdb->delete(
                $metaTable,
                [
                    'meta_key' => 'fluent_cart_payment_settings_redsys',
                    'object_type' => 'option',
                ],
                ['%s', '%s']
            );
        }
    }
};

if (
    function_exists('is_multisite')
    && is_multisite()
    && function_exists('get_sites')
    && function_exists('switch_to_blog')
    && function_exists('restore_current_blog')
) {
    $fchubRedsysSiteIds = get_sites([
        'fields' => 'ids',
        'number' => 0,
    ]);

    if (is_array($fchubRedsysSiteIds)) {
        foreach ($fchubRedsysSiteIds as $fchubRedsysSiteId) {
            switch_to_blog((int) $fchubRedsysSiteId);

            try {
                $fchubRedsysCleanupSite();
            } finally {
                restore_current_blog();
            }
        }
    }
} else {
    $fchubRedsysCleanupSite();
}
