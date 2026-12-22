<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;

final readonly class ProductPlanResolver
{
    public function __construct(private ProductPlanConfigRepository $repository)
    {
    }

    public function resolve(CartItemContext $item, bool $honourPurchaseChoice = true): ?PlanConfig
    {
        $config = $this->repository->load($item->productId());

        if ($config === []) {
            return null;
        }

        $config = $this->applyVariationOverride($config, $item->variationId());
        $planConfig = PlanConfig::fromArray($config);

        if ($honourPurchaseChoice && $item->paymentPlanPurchaseMode() === \FChubPaymentPlans\Support\PurchaseMode::FULL_PAYMENT) {
            return null;
        }

        return $planConfig->enabled() ? $planConfig : null;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function applyVariationOverride(array $config, int $variationId): array
    {
        $overrides = $config['variation_overrides'] ?? [];

        if (! is_array($overrides)) {
            return $config;
        }

        $override = $overrides[(string) $variationId] ?? $overrides[$variationId] ?? null;

        if (! is_array($override)) {
            return $config;
        }

        return array_replace_recursive($config, $override);
    }
}
