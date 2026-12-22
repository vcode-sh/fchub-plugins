<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Controllers;

use FChubPaymentPlans\Http\Responses\RestResponseFactory;
use FChubPaymentPlans\Settings\PluginSettingsRepository;

final class SettingsController
{
    private RestResponseFactory $responses;

    public function __construct(
        private PluginSettingsRepository $settings,
        ?RestResponseFactory $responses = null,
    ) {
        $this->responses = $responses ?? new RestResponseFactory();
    }

    /** @return array{data: array<string, mixed>} */
    public function show(): array
    {
        return $this->responses->success($this->settings->all());
    }

    /** @return array{data: array<string, mixed>} */
    public function update(\WP_REST_Request $request): array
    {
        $payload = $request->get_json_params();
        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : $payload;

        return $this->responses->success(
            $this->settings->save($settings),
        );
    }
}
