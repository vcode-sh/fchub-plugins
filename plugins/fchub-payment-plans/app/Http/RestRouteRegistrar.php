<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http;

use FChubPaymentPlans\Http\Controllers\DiagnosticsController;
use FChubPaymentPlans\Http\Controllers\ProductPagePreviewController;
use FChubPaymentPlans\Http\Controllers\ProductPlanController;
use FChubPaymentPlans\Http\Controllers\ScheduleController;
use FChubPaymentPlans\Http\Controllers\ShopCardChoiceController;
use FChubPaymentPlans\Http\Controllers\SettingsController;
use FChubPaymentPlans\Http\Permissions\AdminRestPermission;
use FChubPaymentPlans\Support\Constants;

final class RestRouteRegistrar
{
    private AdminRestPermission $permission;

    public function __construct(
        private ProductPlanController $productPlans,
        private ?ScheduleController $schedules = null,
        private ?DiagnosticsController $diagnostics = null,
        private ?SettingsController $settings = null,
        private ?ProductPagePreviewController $productPreview = null,
        private ?ShopCardChoiceController $shopCardChoice = null,
        ?AdminRestPermission $permission = null,
    ) {
        $this->permission = $permission ?? new AdminRestPermission();
    }

    public function register(): void
    {
        register_rest_route(Constants::REST_NAMESPACE, '/products/(?P<product_id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this->productPlans, 'show'],
                'permission_callback' => $this->permission,
                'args' => $this->productArgs(),
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this->productPlans, 'update'],
                'permission_callback' => $this->permission,
                'args' => $this->productArgs(),
                'schema' => [$this->productPlans, 'schema'],
            ],
        ]);

        if ($this->schedules instanceof ScheduleController) {
            $this->registerScheduleRoutes();
        }

        if ($this->diagnostics instanceof DiagnosticsController) {
            register_rest_route(Constants::REST_NAMESPACE, '/diagnostics/gateways', [[
                'methods' => 'GET',
                'callback' => [$this->diagnostics, 'gatewayMatrix'],
                'permission_callback' => $this->permission,
                'args' => [
                    'collection_mode' => [
                        'description' => __('Collection mode to preview against each FluentCart gateway.', Constants::TEXT_DOMAIN),
                        'type' => 'string',
                        'required' => false,
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]]);
        }

        if ($this->settings instanceof SettingsController) {
            register_rest_route(Constants::REST_NAMESPACE, '/settings', [
                [
                    'methods' => 'GET',
                    'callback' => [$this->settings, 'show'],
                    'permission_callback' => $this->permission,
                ],
                [
                    'methods' => 'PUT',
                    'callback' => [$this->settings, 'update'],
                    'permission_callback' => $this->permission,
                ],
            ]);
        }

        if ($this->productPreview instanceof ProductPagePreviewController) {
            register_rest_route(Constants::REST_NAMESPACE, '/product-preview/(?P<product_id>\d+)', [[
                'methods' => 'GET',
                'callback' => [$this->productPreview, 'show'],
                'permission_callback' => static fn (): bool => true,
                'args' => [
                    'product_id' => [
                        'description' => __('FluentCart product ID.', Constants::TEXT_DOMAIN),
                        'type' => 'integer',
                        'required' => true,
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn (mixed $value): bool => absint($value) > 0,
                    ],
                    'variation_id' => [
                        'description' => __('FluentCart variation ID.', Constants::TEXT_DOMAIN),
                        'type' => 'integer',
                        'required' => false,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]]);
        }

        if ($this->shopCardChoice instanceof ShopCardChoiceController) {
            register_rest_route(Constants::REST_NAMESPACE, '/shop-card-choice/(?P<variation_id>\d+)', [[
                'methods' => 'GET',
                'callback' => [$this->shopCardChoice, 'show'],
                'permission_callback' => static fn (): bool => true,
                'args' => [
                    'variation_id' => [
                        'description' => __('FluentCart variation ID.', Constants::TEXT_DOMAIN),
                        'type' => 'integer',
                        'required' => true,
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn (mixed $value): bool => absint($value) > 0,
                    ],
                ],
            ]]);
        }
    }

    private function registerScheduleRoutes(): void
    {
        register_rest_route(Constants::REST_NAMESPACE, '/schedules', [[
            'methods' => 'GET',
            'callback' => [$this->schedules, 'index'],
            'permission_callback' => $this->permission,
        ]]);

        register_rest_route(Constants::REST_NAMESPACE, '/schedules/(?P<uuid>[A-Za-z0-9_-]+)', [[
            'methods' => 'GET',
            'callback' => [$this->schedules, 'show'],
            'permission_callback' => $this->permission,
            'args' => $this->scheduleArgs(),
        ]]);

        foreach ($this->scheduleMutations() as $route => $method) {
            register_rest_route(Constants::REST_NAMESPACE, '/schedules/(?P<uuid>[A-Za-z0-9_-]+)/' . $route, [[
                'methods' => 'POST',
                'callback' => [$this->schedules, $method],
                'permission_callback' => $this->permission,
                'args' => $this->scheduleArgs(),
            ]]);
        }

        if ($this->diagnostics instanceof DiagnosticsController) {
            register_rest_route(Constants::REST_NAMESPACE, '/schedules/(?P<uuid>[A-Za-z0-9_-]+)/diagnostics', [[
                'methods' => 'GET',
                'callback' => [$this->diagnostics, 'show'],
                'permission_callback' => $this->permission,
                'args' => $this->scheduleArgs(),
            ]]);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function productArgs(): array
    {
        return [
            'product_id' => [
                'description' => __('FluentCart product ID.', Constants::TEXT_DOMAIN),
                'type' => 'integer',
                'required' => true,
                'sanitize_callback' => 'absint',
                'validate_callback' => static fn (mixed $value): bool => absint($value) > 0,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function scheduleArgs(): array
    {
        return [
            'uuid' => [
                'description' => __('Payment plan schedule UUID.', Constants::TEXT_DOMAIN),
                'type' => 'string',
                'required' => true,
                'sanitize_callback' => 'sanitize_text_field',
                'validate_callback' => static fn (mixed $value): bool => is_scalar($value) && trim((string) $value) !== '',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function scheduleMutations(): array
    {
        return [
            'retry' => 'retry',
            'reschedule' => 'reschedule',
            'cancel' => 'cancel',
            'mark-paid' => 'markPaid',
            'payment-link' => 'paymentLink',
        ];
    }
}
