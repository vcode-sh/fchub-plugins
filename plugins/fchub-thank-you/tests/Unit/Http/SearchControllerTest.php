<?php

declare(strict_types=1);

namespace FchubThankYou\Tests\Unit\Http;

use FchubThankYou\Http\Controllers\SearchController;
use PHPUnit\Framework\TestCase;

final class SearchControllerTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['fchub_ty_post_types'] = [
            'page'       => 'page',
            'post'       => 'post',
            'attachment' => 'attachment',
            'course'     => 'course',
        ];
        \WP_Query::$lastArgs = [];
        \WP_Query::$nextPosts = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['fchub_ty_post_types']);
        \WP_Query::$lastArgs = [];
        \WP_Query::$nextPosts = [];
    }

    public function testRejectsPrivateAndAttachmentPostTypes(): void
    {
        $controller = new SearchController();

        foreach (['revision', 'attachment', 'nonexistent'] as $invalidType) {
            $request = new \WP_REST_Request();
            $request->set_param('post_type', $invalidType);

            $response = $controller->search($request);

            self::assertSame(400, $response->get_status());
            self::assertSame([], \WP_Query::$lastArgs);
        }
    }

    public function testValidPublicPostTypeSetsOptimizedWpQueryFlags(): void
    {
        $post = new \WP_Post();
        $post->ID = 7;
        $post->post_type = 'course';
        \WP_Query::$nextPosts = [$post];

        $request = new \WP_REST_Request();
        $request->set_param('post_type', 'course');
        $request->set_param('s', 'Welcome');

        $response = (new SearchController())->search($request);

        self::assertSame(200, $response->get_status());
        self::assertTrue(\WP_Query::$lastArgs['no_found_rows']);
        self::assertFalse(\WP_Query::$lastArgs['update_post_meta_cache']);
        self::assertFalse(\WP_Query::$lastArgs['update_post_term_cache']);
        self::assertSame('course', \WP_Query::$lastArgs['post_type']);
        self::assertSame('Welcome', \WP_Query::$lastArgs['s']);
        self::assertCount(1, $response->get_data());
    }
}
