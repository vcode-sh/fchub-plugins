<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\DueDate;

use FChubPaymentPlans\Domain\ProductModel\LatePurchasePolicy;

final readonly class LatePurchaseDecision
{
    public function __construct(
        private bool $late,
        private LatePurchasePolicy $policy,
        private LatePurchaseAction $action,
    ) {
    }

    public static function forPolicy(bool $late, LatePurchasePolicy $policy): self
    {
        if (! $late) {
            return new self(false, $policy, LatePurchaseAction::ContinuePlan);
        }

        return new self(true, $policy, match ($policy) {
            LatePurchasePolicy::PayFullNow => LatePurchaseAction::PayFullNow,
            LatePurchasePolicy::BlockCheckout => LatePurchaseAction::BlockCheckout,
            LatePurchasePolicy::DepositWithImmediateBalanceLink => LatePurchaseAction::CreateImmediateBalanceLink,
        });
    }

    public function late(): bool
    {
        return $this->late;
    }

    public function policy(): LatePurchasePolicy
    {
        return $this->policy;
    }

    public function action(): LatePurchaseAction
    {
        return $this->action;
    }
}
