<?php

declare(strict_types=1);

namespace FchubThankYou\Tests\Unit\Http;

use FchubThankYou\Http\Routes\ApiRoutes;
use FchubThankYou\Support\Constants;
use PHPUnit\Framework\TestCase;

final class ApiRoutesTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['fchub_ty_rest_routes'] = [];
        unset($GLOBALS['fchub_ty_cap_callback']);
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['fchub_ty_rest_routes'],
            $GLOBALS['fchub_ty_cap_callback'],
            $GLOBALS['fchub_ty_post_types_by_id'],
        );
    }

    public function testTargetIdSchemaAcceptsNullAndSanitizeCallbackPreservesNull(): void
    {
        (new ApiRoutes())->register();

        $productRoute = $GLOBALS['fchub_ty_rest_routes'][Constants::REST_NAMESPACE . '/product/(?P<id>\d+)'];
        $saveArgs = $productRoute[1]['args']['target_id'];

        self::assertSame(['integer', 'null'], $saveArgs['type']);
        self::assertNull(($saveArgs['sanitize_callback'])(null));
        self::assertNull(($saveArgs['sanitize_callback'])(''));
        self::assertSame(42, ($saveArgs['sanitize_callback'])('42'));
        self::assertSame(15, ($saveArgs['sanitize_callback'])(15));
    }

    public function testPermissionCallbacksEnforceProductPostTypeAndManagerCapabilities(): void
    {
        (new ApiRoutes())->register();

        $GLOBALS['fchub_ty_post_types_by_id'] = [
            99  => 'fluent-products',
            100 => 'fluent-products',
            200 => 'post',
            300 => false,
        ];

        $productRoute = $GLOBALS['fchub_ty_rest_routes'][Constants::REST_NAMESPACE . '/product/(?P<id>\d+)'];
        $searchRoute = $GLOBALS['fchub_ty_rest_routes'][Constants::REST_NAMESPACE . '/search'];
        $postTypesRoute = $GLOBALS['fchub_ty_rest_routes'][Constants::REST_NAMESPACE . '/post-types'];

        $makeRequest = static function (mixed $id): \WP_REST_Request {
            $req = new \WP_REST_Request();
            $req->set_param('id', $id);
            return $req;
        };

        // Author with edit_post but without edit_others_posts/manage_options is denied
        $GLOBALS['fchub_ty_cap_callback'] = static fn (string $cap, mixed ...$args): bool => $cap === 'edit_post' && ($args[0] ?? null) === 99;
        self::assertFalse(($productRoute[0]['permission_callback'])($makeRequest('99')));
        self::assertFalse(($productRoute[1]['permission_callback'])($makeRequest('99')));
        self::assertFalse(($searchRoute['permission_callback'])());
        self::assertFalse(($postTypesRoute['permission_callback'])());

        // Manager with edit_post on product 99 is allowed for product 99, denied for 100, non-product post 200, missing 300, and 0
        $GLOBALS['fchub_ty_cap_callback'] = static fn (string $cap, mixed ...$args): bool =>
            $cap === 'manage_options' || ($cap === 'edit_post' && in_array($args[0] ?? null, [99, 200], true));

        self::assertTrue(($productRoute[0]['permission_callback'])($makeRequest('99')));
        self::assertTrue(($productRoute[1]['permission_callback'])($makeRequest('99')));
        self::assertFalse(($productRoute[1]['permission_callback'])($makeRequest('100')));
        self::assertFalse(($productRoute[0]['permission_callback'])($makeRequest('200')));
        self::assertFalse(($productRoute[1]['permission_callback'])($makeRequest('300')));
        self::assertFalse(($productRoute[0]['permission_callback'])($makeRequest('0')));
        self::assertTrue(($searchRoute['permission_callback'])());
        self::assertTrue(($postTypesRoute['permission_callback'])());
    }
}
