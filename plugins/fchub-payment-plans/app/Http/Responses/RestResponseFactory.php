<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Responses;

use FChubPaymentPlans\Support\Constants;

final class RestResponseFactory
{
    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function success(array $payload): array
    {
        return [
            'data' => $payload,
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    public function validationFailed(array $fields): \WP_Error
    {
        return new \WP_Error(
            'fchub_payment_plans_validation_failed',
            __('The payment plan settings could not be saved. The form is being difficult, naturally.', Constants::TEXT_DOMAIN),
            [
                'status' => 422,
                'fields' => $fields,
            ],
        );
    }

    public function storageUnavailable(): \WP_Error
    {
        return new \WP_Error(
            'fchub_payment_plans_storage_unavailable',
            __('Payment plan storage is not available yet.', Constants::TEXT_DOMAIN),
            [
                'status' => 500,
            ],
        );
    }

    public function notFound(): \WP_Error
    {
        return new \WP_Error(
            'fchub_payment_plans_schedule_not_found',
            __('Payment plan schedule was not found.', Constants::TEXT_DOMAIN),
            ['status' => 404],
        );
    }

    public function invalidAction(string $message): \WP_Error
    {
        return new \WP_Error(
            'fchub_payment_plans_invalid_schedule_action',
            $message,
            ['status' => 409],
        );
    }
}
