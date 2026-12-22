<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Permissions;

use FChubPaymentPlans\Support\Constants;

final class AdminRestPermission
{
    public function __invoke(\WP_REST_Request $request): bool|\WP_Error
    {
        if (! current_user_can('manage_options')) {
            return new \WP_Error(
                'fchub_payment_plans_forbidden',
                __('You do not have permission to manage payment plans.', Constants::TEXT_DOMAIN),
                ['status' => is_user_logged_in() ? 403 : 401],
            );
        }

        if (! $this->hasValidNonce($request)) {
            return new \WP_Error(
                'fchub_payment_plans_rest_nonce_required',
                __('A valid admin REST nonce is required.', Constants::TEXT_DOMAIN),
                ['status' => 403],
            );
        }

        return true;
    }

    private function hasValidNonce(\WP_REST_Request $request): bool
    {
        $nonce = $request->get_header('X-WP-Nonce');

        if ($nonce === '') {
            return false;
        }

        return wp_verify_nonce($nonce, 'wp_rest') !== false;
    }
}
