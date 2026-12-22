<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

use FChubPaymentPlans\Domain\Config\PlanConfig;

final readonly class CartPlanItem
{
    public function __construct(
        private int $cartIndex,
        private CartItemContext $item,
        private PlanConfig $config,
    ) {
    }

    public function cartIndex(): int
    {
        return $this->cartIndex;
    }

    public function item(): CartItemContext
    {
        return $this->item;
    }

    public function config(): PlanConfig
    {
        return $this->config;
    }
}
