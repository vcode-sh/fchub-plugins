<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Controllers;

use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityMatrix;
use FChubPaymentPlans\Domain\Schedule\ScheduleDiagnostics;
use FChubPaymentPlans\Http\Responses\RestResponseFactory;
use FChubPaymentPlans\Storage\ScheduleRepository;

final readonly class DiagnosticsController
{
    public function __construct(
        private ScheduleRepository $schedules,
        private ScheduleDiagnostics $diagnostics,
        private GatewayCapabilityMatrix $gatewayMatrix,
        private RestResponseFactory $responses = new RestResponseFactory(),
    ) {
    }

    /**
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    public function show(\WP_REST_Request $request): array|\WP_Error
    {
        $uuid = sanitize_text_field((string) $request->get_param('uuid'));
        $schedule = $uuid !== '' ? $this->schedules->findByUuid($uuid) : null;
        if (! is_array($schedule)) {
            return $this->responses->notFound();
        }

        return $this->responses->success([
            'schedule_uuid' => $uuid,
            'diagnostics' => $this->diagnostics->forSchedule($schedule),
        ]);
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function gatewayMatrix(\WP_REST_Request $request): array
    {
        $collectionMode = sanitize_key((string) ($request->get_param('collection_mode') ?? 'prefer_auto'));

        return $this->responses->success([
            'gateways' => $this->gatewayMatrix->rows($collectionMode !== '' ? $collectionMode : 'prefer_auto'),
        ]);
    }
}
