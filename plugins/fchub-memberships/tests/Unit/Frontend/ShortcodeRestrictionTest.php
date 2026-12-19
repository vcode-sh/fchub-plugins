<?php

declare(strict_types=1);

namespace FChubMemberships\Tests\Unit\Frontend;

use FChubMemberships\Frontend\Shortcodes;
use FChubMemberships\Tests\Unit\PluginTestCase;

/**
 * `[fchub_restrict]` is the front door: whatever it returns is what a visitor
 * reads. The restricted body must never appear in the output for someone who
 * has not earned it.
 */
final class ShortcodeRestrictionTest extends PluginTestCase
{
    private const SECRET = 'The paid lesson body.';

    public function test_a_logged_out_visitor_is_never_served_the_restricted_body(): void
    {
        $GLOBALS['_fchub_test_current_user_id'] = 0;

        $output = Shortcodes::renderRestrict([], self::SECRET);

        self::assertStringNotContainsString(self::SECRET, $output);
        self::assertStringContainsString('fchub-membership-restricted', $output);
        self::assertStringContainsString('members only', $output);
    }

    public function test_a_logged_out_visitor_is_offered_a_login_link_when_asked(): void
    {
        $GLOBALS['_fchub_test_current_user_id'] = 0;

        $withLink = Shortcodes::renderRestrict(['show_login' => 'yes'], self::SECRET);
        $withoutLink = Shortcodes::renderRestrict(['show_login' => 'no'], self::SECRET);

        self::assertStringContainsString('fchub-login-link', $withLink);
        self::assertStringNotContainsString('fchub-login-link', $withoutLink);
        self::assertStringNotContainsString(self::SECRET, $withoutLink);
    }

    public function test_a_custom_message_replaces_the_default_without_leaking_the_body(): void
    {
        $GLOBALS['_fchub_test_current_user_id'] = 0;

        $output = Shortcodes::renderRestrict(['message' => 'Subscribers only, sorry.'], self::SECRET);

        self::assertStringContainsString('Subscribers only, sorry.', $output);
        self::assertStringNotContainsString(self::SECRET, $output);
    }

    public function test_plan_shortcode_on_public_post_grants_member_and_parent_plan_member(): void
    {
        $GLOBALS['_fchub_test_current_post'] = (object) [
            'ID' => 777,
            'post_type' => 'post',
            'post_title' => 'Public Post',
        ];
        $GLOBALS['_fchub_test_user_can'][21]['manage_options'] = false;
        $GLOBALS['_fchub_test_user_can'][22]['manage_options'] = false;
        $GLOBALS['_fchub_test_user_can'][23]['manage_options'] = false;

        $plansBySlug = [
            'gold' => [
                'id' => 5,
                'title' => 'Gold',
                'slug' => 'gold',
                'description' => '',
                'status' => 'active',
                'level' => 1,
                'duration_type' => 'lifetime',
                'duration_days' => null,
                'trial_days' => 0,
                'grace_period_days' => 0,
                'includes_plan_ids' => '[]',
                'restriction_message' => null,
                'redirect_url' => null,
                'settings' => '{}',
                'meta' => '{}',
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ],
            'platinum' => [
                'id' => 6,
                'title' => 'Platinum',
                'slug' => 'platinum',
                'description' => '',
                'status' => 'active',
                'level' => 2,
                'duration_type' => 'lifetime',
                'duration_days' => null,
                'trial_days' => 0,
                'grace_period_days' => 0,
                'includes_plan_ids' => '[5]',
                'restriction_message' => null,
                'redirect_url' => null,
                'settings' => '{}',
                'meta' => '{}',
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ],
        ];
        $plansById = [5 => $plansBySlug['gold'], 6 => $plansBySlug['platinum']];

        $GLOBALS['_fchub_test_wpdb_overrides']['get_row'] = static function (string $query) use ($plansBySlug, $plansById): ?array {
            if (preg_match("/slug = '([^']+)'/", $query, $m)) {
                return $plansBySlug[$m[1]] ?? null;
            }
            if (preg_match('/WHERE id = (\d+)/', $query, $m)) {
                return $plansById[(int) $m[1]] ?? null;
            }
            return null;
        };
        $GLOBALS['_fchub_test_wpdb_overrides']['get_results'] = static function (string $query) use ($plansBySlug): array {
            if (str_contains($query, 'wp_fchub_membership_plans')) {
                return array_values($plansBySlug);
            }
            if (str_contains($query, 'wp_fchub_membership_grants')) {
                // User 21 has Gold (plan 5) on unrelated resource post:10
                if (str_contains($query, 'user_id = 21') && str_contains($query, 'plan_id = 5')) {
                    return [[
                        'id' => 101,
                        'user_id' => 21,
                        'plan_id' => 5,
                        'provider' => 'wordpress_core',
                        'resource_type' => 'post',
                        'resource_id' => '10',
                        'source_type' => 'manual',
                        'source_id' => 0,
                        'feed_id' => null,
                        'grant_key' => 'k-21',
                        'status' => 'active',
                        'starts_at' => null,
                        'expires_at' => null,
                        'drip_available_at' => null,
                        'trial_ends_at' => null,
                        'source_ids' => '[]',
                        'meta' => '{}',
                        'created_at' => '2026-01-01 00:00:00',
                        'updated_at' => '2026-01-01 00:00:00',
                    ]];
                }
                // User 22 has Platinum (plan 6) which includes Gold (plan 5)
                if (str_contains($query, 'user_id = 22') && str_contains($query, 'plan_id = 6')) {
                    return [[
                        'id' => 102,
                        'user_id' => 22,
                        'plan_id' => 6,
                        'provider' => 'wordpress_core',
                        'resource_type' => 'post',
                        'resource_id' => '10',
                        'source_type' => 'manual',
                        'source_id' => 0,
                        'feed_id' => null,
                        'grant_key' => 'k-22',
                        'status' => 'active',
                        'starts_at' => null,
                        'expires_at' => null,
                        'drip_available_at' => null,
                        'trial_ends_at' => null,
                        'source_ids' => '[]',
                        'meta' => '{}',
                        'created_at' => '2026-01-01 00:00:00',
                        'updated_at' => '2026-01-01 00:00:00',
                    ]];
                }
            }
            return [];
        };

        $GLOBALS['_fchub_test_current_user_id'] = 21;
        self::assertSame(self::SECRET, Shortcodes::renderRestrict(['plan' => 'gold'], self::SECRET));

        $GLOBALS['_fchub_test_current_user_id'] = 22;
        self::assertSame(self::SECRET, Shortcodes::renderRestrict(['plan' => 'gold'], self::SECRET));

        $GLOBALS['_fchub_test_current_user_id'] = 23;
        $denied = Shortcodes::renderRestrict(['plan' => 'gold'], self::SECRET);
        self::assertStringNotContainsString(self::SECRET, $denied);
    }
}
