<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use PHPUnit\Framework\TestCase;

/** Exercises WordPress's native nonce filter, without claiming browser cookie E2E. */
final class NativeNonceContractTest extends TestCase
{
    public function testNativeCookieFilterAcceptsValidNonceRejectsInvalidAndClearsMissingIdentity(): void
    {
        global $wp_rest_auth_cookie;
        $authExists = array_key_exists('wp_rest_auth_cookie', $GLOBALS);
        $auth = $wp_rest_auth_cookie ?? null;
        $server = $_SERVER;
        $request = $_REQUEST;
        $guard = new MutationGuard();
        $fixture = null;
        try {
            $fixture = new ContractFixture(managedTransaction: true);
            wp_set_current_user($fixture->userId);
            $wp_rest_auth_cookie = true;
            unset($_REQUEST['_wpnonce']);
            $_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce('wp_rest');
            self::assertTrue(rest_cookie_check_errors(null));
            self::assertSame($fixture->userId, get_current_user_id());
            $_SERVER['HTTP_X_WP_NONCE'] = 'invalid-synthetic-nonce';
            $error = rest_cookie_check_errors(null);
            self::assertInstanceOf(\WP_Error::class, $error);
            self::assertSame('rest_cookie_invalid_nonce', $error->get_error_code());
            self::assertSame(403, $error->get_error_data()['status']);
            unset($_SERVER['HTTP_X_WP_NONCE']);
            wp_set_current_user($fixture->userId);
            self::assertTrue(rest_cookie_check_errors(null));
            self::assertSame(0, get_current_user_id());
        } finally {
            try {
                $fixture?->cleanup();
            } finally {
                $_SERVER = $server;
                $_REQUEST = $request;
                if ($authExists) {
                    $wp_rest_auth_cookie = $auth;
                } else {
                    unset($GLOBALS['wp_rest_auth_cookie']);
                }
                $guard->restore();
            }
        }
    }
}
