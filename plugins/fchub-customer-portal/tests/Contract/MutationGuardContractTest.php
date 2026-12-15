<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MutationGuardContractTest extends TestCase
{
    public function testEveryTransportAndSchedulerGuardFailsBeforeDelegationAndRestoresHooks(): void
    {
        global $wp_filter, $wp_current_filter, $wp_filters, $wpdb;
        $hooks = array_keys($wp_filter);
        $currentFilters = $wp_current_filter;
        $filterCounts = $wp_filters;
        $mailWasActive = doing_filter('pre_wp_mail');
        $guard = new MutationGuard();
        $caught = [];
        try {
            foreach (['pre_wp_mail', 'pre_http_request', 'pre_schedule_event', 'pre_schedule_single_event',
                'pre_as_enqueue_async_action', 'pre_as_schedule_single_action',
                'pre_as_schedule_recurring_action', 'pre_as_schedule_cron_action'] as $hook) {
                try {
                    apply_filters($hook, null);
                } catch (RuntimeException $error) {
                    $caught[] = $hook;
                }
            }
            try {
                apply_filters('query', "UPDATE {$wpdb->prefix}options SET option_value = 'blocked'");
            } catch (RuntimeException $error) {
                $caught[] = 'queue/options SQL';
            }
        } finally {
            $guard->restore();
        }
        self::assertCount(9, $caught);
        self::assertSame($caught, $guard->blocked);
        self::assertSame($hooks, array_keys($wp_filter));
        self::assertSame($currentFilters, $wp_current_filter);
        self::assertSame($filterCounts, $wp_filters);
        self::assertSame($mailWasActive, doing_filter('pre_wp_mail'));
    }

    public function testRestorationPreservesAnAlreadyActiveParentFilter(): void
    {
        $callback = static function ($value) {
            $stack = $GLOBALS['wp_current_filter'];
            $counts = $GLOBALS['wp_filters'];
            $guard = new MutationGuard();
            try {
                try {
                    apply_filters('pre_wp_mail', null);
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('pre_wp_mail', $error->getMessage());
                }
            } finally {
                $guard->restore();
            }
            self::assertSame($stack, $GLOBALS['wp_current_filter']);
            self::assertSame($counts, $GLOBALS['wp_filters']);
            self::assertSame('fchub_cp_guard_parent', current_filter());
            self::assertFalse(doing_filter('pre_wp_mail'));
            return $value;
        };
        $filterCounts = $GLOBALS['wp_filters'];
        add_filter('fchub_cp_guard_parent', $callback);
        try {
            apply_filters('fchub_cp_guard_parent', null);
        } finally {
            remove_filter('fchub_cp_guard_parent', $callback);
            $GLOBALS['wp_filters'] = $filterCounts;
        }
    }
}
