<?php

declare(strict_types=1);

// Installed only into the disposable site's MU directory, before either real plugin activates.
$portalManifest = json_decode(file_get_contents('/portal-harness/public.json'), true, 512, JSON_THROW_ON_ERROR);
if (DB_NAME !== $portalManifest['databaseName'] || $table_prefix !== $portalManifest['tablePrefix']
    || WP_HOME !== $portalManifest['origin'] || !str_starts_with(DB_NAME, 'portal_')) {
    throw new RuntimeException('Disposable runtime identity mismatch.');
}
function portal_evidence(string $kind, array $data = []): void
{
    $phase = trim(file_get_contents('/portal-harness/phase'));
    file_put_contents('/portal-effects/effects.jsonl', json_encode(['phase' => $phase, 'kind' => $kind] + $data) . "\n", FILE_APPEND | LOCK_EX);
}
foreach (['pre_wp_mail', 'pre_http_request', 'pre_schedule_event', 'pre_as_enqueue_async_action',
    'pre_as_schedule_single_action', 'pre_as_schedule_recurring_action', 'pre_as_schedule_cron_action'] as $hook) {
    add_filter($hook, static function ($value, ...$arguments) use ($hook) {
        $event = $arguments[0] ?? null;
        $name = is_object($event) ? ($event->hook ?? '') : '';
        $adminSchedules = ['wp_scheduled_delete' => 'wp-admin/admin.php',
            'delete_expired_transients' => 'wp-admin/admin.php',
            'wp_scheduled_auto_draft_delete' => 'wp-admin/includes/post.php'];
        if ($hook === 'pre_schedule_event' && isset($adminSchedules[$name])
            && array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8), static fn ($frame) =>
                ($frame['file'] ?? '') === ABSPATH . $adminSchedules[$name]
                && ($frame['function'] ?? '') === 'wp_schedule_event')) {
            portal_evidence('background-suppression', ['hook' => $name]);
            return false;
        }
        if ($hook === 'pre_schedule_event' && $name === 'wp_site_health_scheduled_check'
            && array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8), static fn ($frame) =>
                ($frame['class'] ?? '') === 'WP_Site_Health' && ($frame['function'] ?? '') === 'maybe_create_scheduled_event')) {
            portal_evidence('background-suppression', ['hook' => $name]);
            return false;
        }
        portal_evidence('attempt', ['hook' => $hook, 'schedule' => $name]);
        if (trim(file_get_contents('/portal-harness/phase')) !== 'setup') {
            throw new RuntimeException('Unexpected browser phase side effect: ' . $hook);
        }
        if ($hook === 'pre_http_request') {
            return new WP_Error('portal_network_disabled', 'Disposable runtime blocks network requests.');
        }
        return str_starts_with($hook, 'pre_as_') ? 0 : false;
    }, PHP_INT_MIN, 6);
}

// Preserve store/schema initialisation; remove only verified scheduler startup callbacks.
function portal_remove_background(): void
{
    global $wp_filter;
    $callbacks = [
        'ActionScheduler_QueueRunner' => ['init', 'maybe_dispatch_async_request', 'run'],
        'ActionScheduler_RecurringActionScheduler' => ['init', 'schedule_recurring_scheduler_hook'],
        'Action_Scheduler\\Migration\\Controller' => ['maybe_hook_migration', 'schedule_migration'],
    ];
    foreach (['init', 'shutdown', 'wp_loaded', 'action_scheduler_init', 'action_scheduler_run_queue'] as $hook) {
        foreach (($wp_filter[$hook]->callbacks ?? []) as $priority => $entries) {
            foreach ($entries as $entry) {
                $callback = $entry['function'];
                if (is_array($callback) && is_object($callback[0])
                    && in_array($callback[1], $callbacks[get_class($callback[0])] ?? [], true)) {
                    remove_action($hook, $callback, $priority);
                }
            }
        }
    }
    remove_action('init', 'wp_schedule_update_checks');
    remove_action('init', 'wp_schedule_delete_old_privacy_export_files');
    remove_action('init', 'wp_schedule_personal_data_cleanup_requests');
    foreach (['wp_schedule_update_user_counts', '_wp_check_for_scheduled_split_terms',
        '_wp_check_for_scheduled_update_comment_type'] as $callback) remove_action('admin_init', $callback);
    remove_action('wp_version_check', 'wp_version_check');
    remove_action('wp_update_plugins', 'wp_update_plugins');
    remove_action('wp_update_themes', 'wp_update_themes');
    remove_action('admin_init', '_maybe_update_core');
    remove_action('admin_init', '_maybe_update_plugins');
    remove_action('admin_init', '_maybe_update_themes');
}
add_action('plugins_loaded', 'portal_remove_background', PHP_INT_MAX);
add_action('init', 'portal_remove_background', PHP_INT_MIN);
add_action('activated_plugin', 'portal_remove_background', PHP_INT_MAX);
add_filter('automatic_updater_disabled', '__return_true');
add_filter('pre_option_show_avatars', '__return_false');
add_filter('get_avatar_url', static fn () => WP_HOME . '/portal-avatar.svg');
add_filter('should_load_remote_block_patterns', '__return_false');

add_action('rest_api_init', static function (): void {
    foreach (['fluent_cart/subscription_canceled', 'fluent_cart/subscription_paused', 'fluent_cart/subscription_resumed'] as $hook) {
        remove_all_actions($hook);
        add_action($hook, static function ($data) use ($hook): void {
            $subscription = $data['subscription'] ?? null;
            portal_evidence('event', ['hook' => $hook, 'subscriptionId' => $subscription?->id,
                'subscriptionUuid' => $subscription?->uuid]);
        });
    }
}, PHP_INT_MAX);

add_filter('query', static function (string $sql): string {
    global $wpdb;
    if (trim(file_get_contents('/portal-harness/phase')) !== 'setup'
        && preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql)
        && (preg_match('/' . preg_quote($wpdb->prefix, '/') . '(actionscheduler_\w+|fct_scheduled_actions)\b/i', $sql)
            || (str_contains($sql, $wpdb->options) && preg_match('/[\'"]cron[\'"]/', $sql)))) {
        portal_evidence('attempt', ['hook' => 'queue-or-cron-sql']);
        throw new RuntimeException('Unexpected scheduler persistence.');
    }
    return $sql;
}, PHP_INT_MIN);

function portal_runtime_hooks(): array
{
    global $wp_filter;
    $result = ['schedulerCallbacks' => 0, 'profileIdentityHooks' => 0];
    foreach (['init', 'shutdown', 'wp_loaded', 'action_scheduler_run_queue'] as $hook) {
        foreach (($wp_filter[$hook]->callbacks ?? []) as $entries) {
            foreach ($entries as $entry) {
                $callback = $entry['function'];
                if (is_array($callback) && is_object($callback[0]) && get_class($callback[0]) === 'ActionScheduler_QueueRunner'
                    && in_array($callback[1], ['init', 'run', 'maybe_dispatch_async_request'], true)) $result['schedulerCallbacks']++;
            }
        }
    }
    foreach (['profile_update', 'wp_pre_insert_user_data'] as $hook) {
        foreach (($wp_filter[$hook]->callbacks ?? []) as $entries) {
            foreach ($entries as $entry) {
                $callback = $entry['function'];
                if (is_array($callback) && is_object($callback[0])
                    && get_class($callback[0]) === 'FluentCart\\App\\Hooks\\Handlers\\UserHandler') $result['profileIdentityHooks']++;
            }
        }
    }
    return $result;
}
