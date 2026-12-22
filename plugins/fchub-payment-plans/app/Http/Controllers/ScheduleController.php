<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Controllers;

use FChubPaymentPlans\Domain\Schedule\ScheduleRecoveryService;
use FChubPaymentPlans\Http\Responses\RestResponseFactory;
use FChubPaymentPlans\Storage\ScheduleReportingQuery;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Redactor;

final readonly class ScheduleController
{
    private ScheduleReportingQuery $reporting;

    public function __construct(
        private ScheduleRepository $schedules,
        private ScheduleRecoveryService $recovery,
        private RestResponseFactory $responses = new RestResponseFactory(),
        private Redactor $redactor = new Redactor(),
        ?ScheduleReportingQuery $reporting = null,
    ) {
        $this->reporting = $reporting ?? $schedules->reporting();
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function index(\WP_REST_Request $request): array
    {
        $status = sanitize_key((string) ($request->get_param('status') ?? 'all'));
        $search = sanitize_text_field((string) ($request->get_param('search') ?? ''));
        $page = max(1, absint($request->get_param('page') ?: 1));
        $perPageParam = $request->get_param('per_page') ?? $request->get_param('limit');
        $perPage = max(1, min(100, absint($perPageParam ?: 25)));

        $paginated = $this->reporting->queryPaginated([
            'status' => $status !== '' ? $status : 'all',
            'search' => $search,
            'page' => $page,
            'per_page' => $perPage,
        ]);
        $schedules = $paginated['items'];

        if ($schedules !== [] && function_exists('_prime_post_caches')) {
            $productIds = array_values(array_unique(array_filter(
                array_map(
                    static fn (array $schedule): int => isset($schedule['product_id']) && is_numeric($schedule['product_id'])
                        ? (int) $schedule['product_id']
                        : 0,
                    $schedules,
                ),
                static fn (int $productId): bool => $productId > 0,
            )));

            if ($productIds !== []) {
                sort($productIds);
                _prime_post_caches($productIds, false, false);
            }
        }

        $customers = $this->customersForSchedules($schedules);

        return $this->responses->success([
            'schedules' => array_map(fn (array $schedule): array => $this->present($schedule, $customers), $schedules),
            'pagination' => [
                'page' => $paginated['page'],
                'per_page' => $paginated['per_page'],
                'total' => $paginated['total'],
                'total_pages' => $paginated['total_pages'],
            ],
            'counts' => $this->reporting->statusCounts(),
            'summary' => [
                'outstanding_by_currency' => $this->reporting->outstandingByCurrency(),
            ],
        ]);
    }

    /**
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    public function show(\WP_REST_Request $request): array|\WP_Error
    {
        $schedule = $this->schedule($request);

        return is_array($schedule)
            ? $this->responses->success(['schedule' => $this->present($schedule, $this->customersForSchedules([$schedule]))])
            : $this->responses->notFound();
    }

    /**
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    public function retry(\WP_REST_Request $request): array|\WP_Error
    {
        return $this->mutation($request, fn (string $uuid): ?array => $this->recovery->retry($uuid, $this->now(), get_current_user_id()));
    }

    /**
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    public function cancel(\WP_REST_Request $request): array|\WP_Error
    {
        return $this->mutation($request, fn (string $uuid): ?array => $this->recovery->cancel($uuid, $this->now(), get_current_user_id()));
    }

    /**
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    public function markPaid(\WP_REST_Request $request): array|\WP_Error
    {
        return $this->mutation($request, fn (string $uuid): ?array => $this->recovery->markPaid($uuid, $this->now(), get_current_user_id()));
    }

    /**
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    public function reschedule(\WP_REST_Request $request): array|\WP_Error
    {
        $uuid = $this->uuid($request);
        $existing = $uuid !== '' ? $this->schedules->findByUuid($uuid) : null;
        $payload = $request->get_json_params();
        $resolved = $this->resolveRescheduleDates($payload, $existing);

        return $this->mutation(
            $request,
            fn (string $targetUuid): ?array => $this->recovery->reschedule(
                $targetUuid,
                $resolved['due_at_gmt'],
                $resolved['due_at_local'],
                $resolved['due_timezone'],
                get_current_user_id(),
            ),
        );
    }

    /**
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    public function paymentLink(\WP_REST_Request $request): array|\WP_Error
    {
        try {
            $result = $this->recovery->paymentLink($this->uuid($request), $this->now(), get_current_user_id());
        } catch (\DomainException $exception) {
            return $this->responses->invalidAction($exception->getMessage());
        } catch (\InvalidArgumentException) {
            return $this->responses->invalidAction(__('Payment link cannot be created for this schedule.', 'fchub-payment-plans'));
        }

        if ($result === null) {
            return $this->responses->notFound();
        }

        return $this->responses->success([
            'schedule' => $this->present($result['schedule'], $this->customersForSchedules([$result['schedule']])),
            'payment_link' => $result['payment_link'],
        ]);
    }

    /**
     * @param callable(string): ?array<string, mixed> $callback
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    private function mutation(\WP_REST_Request $request, callable $callback): array|\WP_Error
    {
        try {
            $schedule = $callback($this->uuid($request));
        } catch (\DomainException $exception) {
            return $this->responses->invalidAction($exception->getMessage());
        }

        return is_array($schedule)
            ? $this->responses->success(['schedule' => $this->present($schedule, $this->customersForSchedules([$schedule]))])
            : $this->responses->invalidAction(__('Schedule is terminal, invalid, or missing.', 'fchub-payment-plans'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function schedule(\WP_REST_Request $request): ?array
    {
        return $this->schedules->findByUuid($this->uuid($request));
    }

    private function uuid(\WP_REST_Request $request): string
    {
        return sanitize_text_field((string) $request->get_param('uuid'));
    }

    /**
     * @param list<array<string, mixed>> $schedules
     * @return array<int, array{email: string, name: string}>
     */
    private function customersForSchedules(array $schedules): array
    {
        $customerIds = array_values(array_unique(array_filter(
            array_map(
                static fn (array $schedule): int => isset($schedule['customer_id']) && is_numeric($schedule['customer_id'])
                    ? (int) $schedule['customer_id']
                    : 0,
                $schedules,
            ),
            static fn (int $customerId): bool => $customerId > 0,
        )));

        return $customerIds !== [] ? $this->reporting->customersByIds($customerIds) : [];
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<int, array{email: string, name: string}> $customers
     * @return array<string, mixed>
     */
    private function present(array $schedule, array $customers = []): array
    {
        $schedule['config'] = $this->redactor->value($schedule['config'] ?? []);
        $schedule['lock_token'] = ! empty($schedule['lock_token']) ? '[redacted]' : null;

        if (empty($schedule['plan_label']) && is_array($schedule['config'])) {
            $snapshot = is_array($schedule['config']['checkout_snapshot'] ?? null)
                ? $schedule['config']['checkout_snapshot']
                : [];
            $snapshotProfile = is_array($snapshot['product_profile'] ?? null)
                ? $snapshot['product_profile']
                : [];
            $profile = is_array($schedule['config']['product_profile'] ?? null)
                ? $schedule['config']['product_profile']
                : [];
            $label = $profile['plan_label']
                ?? $schedule['config']['plan_label']
                ?? $snapshot['plan_label']
                ?? $snapshotProfile['plan_label']
                ?? '';
            if (is_scalar($label) && trim((string) $label) !== '') {
                $schedule['plan_label'] = trim((string) $label);
            }
        }

        $productId = isset($schedule['product_id']) && is_numeric($schedule['product_id'])
            ? (int) $schedule['product_id']
            : 0;
        if ($productId > 0 && empty($schedule['product_title']) && function_exists('get_the_title')) {
            $title = trim(html_entity_decode((string) get_the_title($productId), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($title !== '') {
                $schedule['product_title'] = $title;
            }
        }

        $customerId = isset($schedule['customer_id']) && is_numeric($schedule['customer_id'])
            ? (int) $schedule['customer_id']
            : 0;
        if ($customerId > 0 && isset($customers[$customerId])) {
            if (empty($schedule['customer_email']) && $customers[$customerId]['email'] !== '') {
                $schedule['customer_email'] = $customers[$customerId]['email'];
            }
            if (empty($schedule['customer_name']) && $customers[$customerId]['name'] !== '') {
                $schedule['customer_name'] = $customers[$customerId]['name'];
            }
        }

        return $schedule;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $existing
     * @return array{due_at_gmt: string, due_at_local: string, due_timezone: string}
     */
    private function resolveRescheduleDates(array $payload, ?array $existing): array
    {
        $dueDate = is_scalar($payload['due_date'] ?? null) ? sanitize_text_field((string) $payload['due_date']) : '';
        $dueAtLocal = is_scalar($payload['due_at_local'] ?? null) ? sanitize_text_field((string) $payload['due_at_local']) : '';
        $dueAtGmt = is_scalar($payload['due_at_gmt'] ?? null) ? sanitize_text_field((string) $payload['due_at_gmt']) : '';
        $requestedTz = is_scalar($payload['due_timezone'] ?? null) ? sanitize_text_field((string) $payload['due_timezone']) : '';
        $existingTz = is_array($existing) && is_scalar($existing['due_timezone'] ?? null) ? trim((string) $existing['due_timezone']) : '';
        $siteTz = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
        $timezoneName = $requestedTz !== '' ? $requestedTz : ($existingTz !== '' ? $existingTz : ($siteTz !== '' ? $siteTz : 'UTC'));

        try {
            $timezone = new \DateTimeZone($timezoneName);
        } catch (\Throwable) {
            $timezone = new \DateTimeZone('UTC');
        }

        $utc = new \DateTimeZone('UTC');
        $defaultTime = $this->existingTimeOfDay($existing);

        if ($dueDate !== '' && preg_match('/^(\d{4}-\d{2}-\d{2})$/', $dueDate, $matches) === 1) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $matches[1] . ' ' . $defaultTime, $timezone);
            if ($parsed instanceof \DateTimeImmutable && $parsed->format('Y-m-d') === $matches[1]) {
                return [
                    'due_at_gmt' => $parsed->setTimezone($utc)->format('Y-m-d H:i:s'),
                    'due_at_local' => $parsed->format('Y-m-d H:i:s'),
                    'due_timezone' => $timezone->getName(),
                ];
            }
        }

        $needsLocalConversion = $dueAtLocal !== ''
            && ($dueAtGmt === '' || ($dueAtGmt === $dueAtLocal && $timezone->getName() !== 'UTC'));

        if ($needsLocalConversion) {
            $parsed = $this->parseLocalDateTime($dueAtLocal, $defaultTime, $timezone);
            if ($parsed instanceof \DateTimeImmutable) {
                return [
                    'due_at_gmt' => $parsed->setTimezone($utc)->format('Y-m-d H:i:s'),
                    'due_at_local' => $parsed->format('Y-m-d H:i:s'),
                    'due_timezone' => $timezone->getName(),
                ];
            }
        }

        if ($dueAtGmt !== '' && $dueAtLocal === '') {
            $parsedGmt = $this->parseLocalDateTime($dueAtGmt, $defaultTime, $utc);
            if ($parsedGmt instanceof \DateTimeImmutable) {
                return [
                    'due_at_gmt' => $parsedGmt->format('Y-m-d H:i:s'),
                    'due_at_local' => $parsedGmt->setTimezone($timezone)->format('Y-m-d H:i:s'),
                    'due_timezone' => $timezone->getName(),
                ];
            }
        }

        return [
            'due_at_gmt' => $dueAtGmt,
            'due_at_local' => $dueAtLocal,
            'due_timezone' => $timezone->getName(),
        ];
    }

    /**
     * @param array<string, mixed>|null $existing
     */
    private function existingTimeOfDay(?array $existing): string
    {
        $existingLocal = is_array($existing) && is_scalar($existing['due_at_local'] ?? null)
            ? trim((string) $existing['due_at_local'])
            : '';

        if (preg_match('/\b(\d{2}:\d{2}:\d{2})$/', $existingLocal, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/\b(\d{2}:\d{2})$/', $existingLocal, $matches) === 1) {
            return $matches[1] . ':00';
        }

        return '09:00:00';
    }

    private function parseLocalDateTime(string $value, string $defaultTime, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        $normalized = str_replace('T', ' ', trim($value));

        if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', $normalized, $matches) === 1) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $matches[1] . ' ' . $defaultTime, $timezone);

            return $parsed instanceof \DateTimeImmutable && $parsed->format('Y-m-d') === $matches[1] ? $parsed : null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})$/', $normalized, $matches) === 1) {
            $normalized = $matches[1] . ' ' . $matches[2] . ':00';
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/', $normalized, $matches) === 1) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized, $timezone);

            return $parsed instanceof \DateTimeImmutable && $parsed->format('Y-m-d H:i:s') === $normalized ? $parsed : null;
        }

        return null;
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
