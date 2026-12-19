<?php

declare(strict_types=1);

namespace FChubMemberships\Tests\Unit\Domain;

use FChubMemberships\Domain\CommentProtection;
use FChubMemberships\Domain\MenuProtection;
use FChubMemberships\Domain\SpecialPageProtection;
use FChubMemberships\Storage\ProtectionRuleRepository;
use FChubMemberships\Tests\Unit\PluginTestCase;

final class MenuAndCommentProtectionTest extends PluginTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ProtectionRuleRepository::clearCache();
    }

    public function test_menu_protection_hides_children_and_avoids_per_item_queries(): void
    {
        $GLOBALS['_fchub_test_is_admin'] = false;
        $GLOBALS['_fchub_test_current_user_id'] = 0;

        $protectionQueries = 0;
        $GLOBALS['_fchub_test_wpdb_overrides']['get_var'] = static function (string $query): int {
            return str_contains($query, 'SELECT EXISTS') ? 1 : 0;
        };
        $GLOBALS['_fchub_test_wpdb_overrides']['get_results'] = static function (string $query) use (&$protectionQueries): array {
            if (str_contains($query, 'wp_fchub_membership_protection_rules')) {
                $protectionQueries++;
                return [[
                    'id' => 1,
                    'resource_type' => 'menu_item',
                    'resource_id' => '10',
                    'plan_ids' => '[]',
                    'protection_mode' => 'explicit',
                    'restriction_message' => null,
                    'redirect_url' => null,
                    'show_teaser' => 'no',
                    'meta' => wp_json_encode(['visibility' => 'logged_in']),
                    'created_at' => '2026-01-01 00:00:00',
                    'updated_at' => '2026-01-01 00:00:00',
                ]];
            }
            return [];
        };

        $items = [
            (object) ['ID' => 10, 'menu_item_parent' => 0, 'title' => 'Members Area', 'url' => '/members', 'classes' => []],
            (object) ['ID' => 11, 'menu_item_parent' => 10, 'title' => 'Submenu Child', 'url' => '/members/sub', 'classes' => []],
            (object) ['ID' => 12, 'menu_item_parent' => 11, 'title' => 'Grandchild', 'url' => '/members/sub/deep', 'classes' => []],
            (object) ['ID' => 20, 'menu_item_parent' => 0, 'title' => 'Public Link', 'url' => '/public', 'classes' => []],
        ];

        $menuProtection = new MenuProtection();
        $filtered = $menuProtection->filterMenuObjects($items, (object) []);

        self::assertSame([20], array_map(static fn(object $i): int => (int) $i->ID, array_values($filtered)));
        self::assertSame(1, $protectionQueries, 'MenuProtection must batch-load menu_item rules once instead of querying per item.');
    }

    public function test_comment_protection_batches_comment_rules_across_archive_posts(): void
    {
        $GLOBALS['_fchub_test_current_user_id'] = 0;
        $GLOBALS['_fchub_test_options']['fchub_memberships_settings'] = ['inherit_comment_protection' => 'no'];

        $protectionQueries = 0;
        $GLOBALS['_fchub_test_wpdb_overrides']['get_var'] = static function (string $query): int {
            return str_contains($query, 'SELECT EXISTS') ? 1 : 0;
        };
        $GLOBALS['_fchub_test_wpdb_overrides']['get_results'] = static function (string $query) use (&$protectionQueries): array {
            if (str_contains($query, 'wp_fchub_membership_protection_rules')) {
                $protectionQueries++;
                return [[
                    'id' => 2,
                    'resource_type' => 'comment',
                    'resource_id' => '101',
                    'plan_ids' => '[]',
                    'protection_mode' => 'explicit',
                    'restriction_message' => null,
                    'redirect_url' => null,
                    'show_teaser' => 'no',
                    'meta' => wp_json_encode(['comment_mode' => 'hide_all']),
                    'created_at' => '2026-01-01 00:00:00',
                    'updated_at' => '2026-01-01 00:00:00',
                ]];
            }
            return [];
        };

        $commentProtection = new CommentProtection();
        self::assertFalse($commentProtection->filterCommentsOpen(true, 101));
        self::assertTrue($commentProtection->filterCommentsOpen(true, 102));
        self::assertTrue($commentProtection->filterCommentsOpen(true, 103));
        self::assertSame(0, $commentProtection->filterCommentsNumber(5, 101));
        self::assertSame(5, $commentProtection->filterCommentsNumber(5, 102));
        self::assertSame(1, $protectionQueries, 'CommentProtection must batch-load comment rules once across all posts.');
    }

    public function test_special_page_protection_resolves_blog_alias_with_single_batch_query(): void
    {
        $protectionQueries = 0;
        $GLOBALS['_fchub_test_wpdb_overrides']['get_var'] = static function (string $query): int {
            return str_contains($query, 'SELECT EXISTS') ? 1 : 0;
        };
        $GLOBALS['_fchub_test_wpdb_overrides']['get_results'] = static function (string $query) use (&$protectionQueries): array {
            if (str_contains($query, 'wp_fchub_membership_protection_rules')) {
                $protectionQueries++;
                return [[
                    'id' => 3,
                    'resource_type' => 'special_page',
                    'resource_id' => 'blog',
                    'plan_ids' => '[5]',
                    'protection_mode' => 'explicit',
                    'restriction_message' => null,
                    'redirect_url' => '/pricing',
                    'show_teaser' => 'no',
                    'meta' => wp_json_encode(['action' => 'redirect']),
                    'created_at' => '2026-01-01 00:00:00',
                    'updated_at' => '2026-01-01 00:00:00',
                ]];
            }
            return [];
        };

        $special = new SpecialPageProtection();
        $rule = $special->getSpecialPageRule('blog_page');

        self::assertNotNull($rule);
        self::assertSame('blog', $rule['resource_id']);
        self::assertSame(1, $protectionQueries);
    }
}
