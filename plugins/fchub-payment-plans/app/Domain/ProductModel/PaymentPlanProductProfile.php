<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\ProductModel;

use FChubPaymentPlans\Domain\Config\CollectionMode;
use FChubPaymentPlans\Domain\Config\PlanConfig;

final readonly class PaymentPlanProductProfile
{
    /**
     * @param array<int, VariationProfileOverride> $variationOverrides
     */
    public function __construct(
        private bool $enabled,
        private ProductKind $kind,
        private EventSchedule $eventSchedule,
        private DueDateRule $dueDateRule,
        private LatePurchasePolicy $latePurchasePolicy,
        private CapacityPolicy $capacityPolicy,
        private CollectionMode $collectionMode,
        private array $variationOverrides = [],
    ) {
    }

    public static function fromPlanConfig(PlanConfig $config): self
    {
        $overrides = [];

        foreach ($config->variationOverrides() as $variationId => $override) {
            $overrides[$variationId] = VariationProfileOverride::fromArray($variationId, $override);
        }

        return new self(
            $config->enabled(),
            $config->productKind(),
            $config->eventSchedule(),
            $config->dueDateRule(),
            $config->latePurchasePolicy(),
            $config->capacityPolicy(),
            $config->collectionMode(),
            $overrides,
        );
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function kind(): ProductKind
    {
        return $this->kind;
    }

    public function eventSchedule(): EventSchedule
    {
        return $this->eventSchedule;
    }

    public function dueDateRule(): DueDateRule
    {
        return $this->dueDateRule;
    }

    public function latePurchasePolicy(): LatePurchasePolicy
    {
        return $this->latePurchasePolicy;
    }

    public function capacityPolicy(): CapacityPolicy
    {
        return $this->capacityPolicy;
    }

    public function collectionMode(): CollectionMode
    {
        return $this->collectionMode;
    }

    public function variationOverride(int $variationId): ?VariationProfileOverride
    {
        return $this->variationOverrides[$variationId] ?? null;
    }

    /**
     * @return array<int, VariationProfileOverride>
     */
    public function variationOverrides(): array
    {
        return $this->variationOverrides;
    }
}
