<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\DueDate;

use DateTimeImmutable;
use FChubPaymentPlans\Domain\ProductModel\DueDateRule;

final readonly class ResolvedDueDate
{
    public function __construct(
        private DateTimeImmutable $dueAtGmt,
        private string $dueAtLocal,
        private string $timezone,
        private DueDateRule $rule,
        private LatePurchaseDecision $latePurchaseDecision,
    ) {
    }

    public function dueAtGmt(): DateTimeImmutable
    {
        return $this->dueAtGmt;
    }

    public function dueAtLocal(): string
    {
        return $this->dueAtLocal;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    public function rule(): DueDateRule
    {
        return $this->rule;
    }

    public function latePurchaseDecision(): LatePurchaseDecision
    {
        return $this->latePurchaseDecision;
    }
}
