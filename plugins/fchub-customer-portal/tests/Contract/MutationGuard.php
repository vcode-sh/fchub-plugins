<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use RuntimeException;

/** Isolates installed lifecycle integrations and fails before external work can escape. */
final class MutationGuard
{
    private array $hooks;
    private array $actions;
    private array $filterGlobals;
    private mixed $cache;
    private int $userId;
    public array $events = [];
    public array $blocked = [];

    public function __construct()
    {
        global $wp_filter, $wp_actions, $wp_object_cache;
        if (wp_using_ext_object_cache()) {
            throw new RuntimeException('Mutation contracts require the process-local object cache.');
        }
        $this->hooks = array_map(static fn ($hook) => clone $hook, $wp_filter);
        $this->actions = $wp_actions;
        foreach (['wp_current_filter', 'wp_filters'] as $name) {
            $this->filterGlobals[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
        }
        $this->cache = clone $wp_object_cache;
        $this->userId = get_current_user_id();
        foreach (['fluent_cart/subscription_canceled', 'fluent_cart/subscription_paused',
            'fluent_cart/subscription_resumed', 'profile_update'] as $hook) {
            remove_all_actions($hook);
            add_action($hook, function ($data) use ($hook): void {
                $this->events[$hook][] = $data;
            });
        }
        foreach (['pre_wp_mail', 'pre_http_request', 'pre_schedule_event', 'pre_schedule_single_event',
            'pre_as_enqueue_async_action', 'pre_as_schedule_single_action',
            'pre_as_schedule_recurring_action', 'pre_as_schedule_cron_action'] as $hook) {
            add_filter($hook, function () use ($hook): never {
                $this->blocked[] = $hook;
                throw new RuntimeException('Mutation contract blocked side effect: ' . $hook);
            }, PHP_INT_MIN);
        }
        add_filter('query', function (string $sql): string {
            global $wpdb;
            if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql)
                && preg_match('/' . preg_quote($wpdb->prefix, '/') . '(options|actionscheduler_\w+|fct_queues)\b/i', $sql)) {
                $this->blocked[] = 'queue/options SQL';
                throw new RuntimeException('Mutation contract blocked queue/options write.');
            }
            return $sql;
        }, PHP_INT_MIN);
    }

    public function restore(): void
    {
        global $wp_filter, $wp_actions, $wp_object_cache;
        wp_set_current_user($this->userId);
        \FluentCart\Api\Resource\CustomerResource::resetCurrentCustomerRuntimeCache();
        $wp_filter = $this->hooks;
        $wp_actions = $this->actions;
        foreach ($this->filterGlobals as $name => [$exists, $value]) {
            if ($exists) {
                $GLOBALS[$name] = $value;
            } else {
                unset($GLOBALS[$name]);
            }
        }
        $wp_object_cache = $this->cache;
    }
}
