<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Controllers;

use FChubPaymentPlans\Domain\Config\PlanConfigValidator;
use FChubPaymentPlans\Http\Requests\ProductPlanConfigRequest;
use FChubPaymentPlans\Http\Responses\RestResponseFactory;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;

/**
 * Handles REST read and update requests for per-product payment-plan configurations.
 */
final readonly class ProductPlanController
{
    public function __construct(
        private ProductPlanConfigRepository $repository,
        private PlanConfigValidator $validator,
        private ProductPlanConfigRequest $configRequest = new ProductPlanConfigRequest(),
        private RestResponseFactory $responses = new RestResponseFactory(),
    ) {
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function show(\WP_REST_Request $request): array
    {
        $productId = $this->productId($request);
        $stored = $this->repository->getForProduct($productId);
        $config = $stored === []
            ? $this->configRequest->defaultConfig()
            : $this->configRequest->normalize($stored)['config'];

        return $this->responses->success([
            'product_id' => $productId,
            'product' => $this->productSummary($productId),
            'config' => $config,
            'schema' => $this->configRequest->schema(),
        ]);
    }

    /**
     * @return array{data: array<string, mixed>}|\WP_Error
     */
    public function update(\WP_REST_Request $request): array|\WP_Error
    {
        $productId = $this->productId($request);
        $normalised = $this->configRequest->normalize($this->payload($request));
        $productTotalMinor = $this->productTotalMinor($productId);
        $fields = array_merge(
            $this->validatorFields($normalised['config'], $productTotalMinor),
            $normalised['fields'],
        );

        if ($fields !== []) {
            return $this->responses->validationFailed($fields);
        }

        $saved = $this->repository->saveForProduct($productId, $normalised['config']);

        return $saved === null
            ? $this->responses->storageUnavailable()
            : $this->responses->success([
                'product_id' => $productId,
                'product' => $this->productSummary($productId),
                'config' => $saved,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return $this->configRequest->schema();
    }

    private function productId(\WP_REST_Request $request): int
    {
        return max(1, absint($request->get_param('product_id')));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(\WP_REST_Request $request): array
    {
        $payload = $request->get_json_params();
        $config = $payload['config'] ?? $payload;

        return is_array($config) ? $config : [];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string>
     */
    private function validatorFields(array $config, ?int $productTotalMinor): array
    {
        $result = $this->validator->validate($config, $productTotalMinor);
        if ($result->valid()) {
            return [];
        }

        $errors = [];
        foreach ($result->errors() as $error) {
            $errors[$this->restFieldPath($error->path())] = $error->message();
        }

        return $errors;
    }

    /**
     * @return array{
     *     id:int,
     *     price:int|null,
     *     min_price:int|null,
     *     max_price:int|null,
     *     price_label:string,
     *     currency:string,
     *     variation_type:string,
     *     variations:list<array{id:int,title:string,price:int,payment_type:string}>
     * }
     */
    private function productSummary(int $productId): array
    {
        $summary = $this->repository->productSummary($productId);

        return [
            'id' => $productId,
            'price' => $summary['price'],
            'min_price' => $summary['min_price'],
            'max_price' => $summary['max_price'],
            'price_label' => $summary['price_label'],
            'currency' => strtoupper($summary['currency']),
            'variation_type' => $summary['variation_type'],
            'variations' => $this->normalizeVariations($this->repository->activeVariationsForProduct($productId)),
        ];
    }

    /**
     * @param list<array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}> $rows
     * @return list<array{id:int,title:string,price:int,payment_type:string}>
     */
    private function normalizeVariations(array $rows): array
    {
        $normalized = [];

        foreach ($rows as $row) {
            if ($row['id'] <= 0) {
                continue;
            }

            $normalized[] = [
                'id' => $row['id'],
                'title' => trim($row['variation_title']),
                'price' => max(0, $row['item_price']),
                'payment_type' => $row['payment_type'] !== '' ? sanitize_key($row['payment_type']) : 'onetime',
            ];
        }

        return $normalized;
    }

    private function productTotalMinor(int $productId): ?int
    {
        // Variable products may have cheaper variations that fall back to full payment;
        // validate fixed deposits against max_price so any eligible variation can use the plan.
        $summary = $this->repository->productSummary($productId);
        $minPrice = $summary['min_price'] ?? $summary['price'];
        $maxPrice = $summary['max_price'];
        $variationType = trim($summary['variation_type']);
        $isVariable = ($variationType !== '' && $variationType !== 'simple')
            || ($maxPrice !== null && $minPrice !== null && $maxPrice > $minPrice);

        if ($isVariable && $maxPrice !== null) {
            return $maxPrice;
        }

        return $minPrice ?? $this->repository->productPriceMinor($productId);
    }

    private function restFieldPath(string $path): string
    {
        return match (true) {
            in_array($path, ['due_date', 'due_time', 'days_before_event', 'relative_days'], true) => 'due_rule_value',
            str_starts_with($path, 'event.start') => 'event_start_at_local',
            str_starts_with($path, 'event.end') => 'event_end_at_local',
            $path === 'event.timezone' => 'event_timezone',
            $path === 'timezone' => 'due_timezone',
            $path === 'balance_type' => 'balance_mode',
            $path === 'balance_amount' => 'fixed_balance_amount',
            $path === 'label' || str_starts_with($path, 'texts.label') => 'plan_label',
            $path === 'consent_text' || str_starts_with($path, 'texts.consent_text') => 'customer_consent_text',
            str_starts_with($path, 'texts.checkout_disclosure') => 'checkout_disclosure',
            $path === 'reminder_days_before' => 'reminder_days',
            $path === 'overdue_days_after' => 'overdue_days',
            $path === 'retry_days_after_failure' => 'retry_days',
            default => $path,
        };
    }
}
