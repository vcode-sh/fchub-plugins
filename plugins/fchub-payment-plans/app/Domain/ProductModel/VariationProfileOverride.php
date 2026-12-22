<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\ProductModel;

use FChubPaymentPlans\Domain\Config\CollectionMode;

final readonly class VariationProfileOverride
{
    public function __construct(
        private int $variationId,
        private bool $enabled,
        private ?ProductKind $kind,
        private ?EventSchedule $eventSchedule,
        private ?DueDateRule $dueDateRule,
        private ?LatePurchasePolicy $latePurchasePolicy,
        private ?CapacityPolicy $capacityPolicy,
        private ?CollectionMode $collectionMode,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(int $variationId, array $data): self
    {
        return new self(
            $variationId,
            self::boolValue($data['enabled'] ?? true),
            isset($data['plan_kind']) ? ProductKind::fromSlug(self::stringValue($data['plan_kind'])) : null,
            isset($data['event']) && is_array($data['event']) ? EventSchedule::fromArray($data['event']) : null,
            isset($data['due_rule_type']) ? DueDateRule::fromArray($data) : null,
            isset($data['late_purchase_policy']) ? LatePurchasePolicy::fromSlug(self::stringValue($data['late_purchase_policy'])) : null,
            isset($data['capacity_policy']) ? CapacityPolicy::fromSlug(self::stringValue($data['capacity_policy'])) : null,
            isset($data['collection_mode']) ? CollectionMode::fromSlug(self::stringValue($data['collection_mode'])) : null,
        );
    }

    public function variationId(): int
    {
        return $this->variationId;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function kind(): ?ProductKind
    {
        return $this->kind;
    }

    public function eventSchedule(): ?EventSchedule
    {
        return $this->eventSchedule;
    }

    public function dueDateRule(): ?DueDateRule
    {
        return $this->dueDateRule;
    }

    public function latePurchasePolicy(): ?LatePurchasePolicy
    {
        return $this->latePurchasePolicy;
    }

    public function capacityPolicy(): ?CapacityPolicy
    {
        return $this->capacityPolicy;
    }

    public function collectionMode(): ?CollectionMode
    {
        return $this->collectionMode;
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array($value, [1, '1', 'yes', 'true', 'on'], true);
    }
}
