<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

final readonly class CartPlanDetection
{
    /**
     * @param list<CartPlanItem> $items
     * @param list<string> $errors
     */
    public function __construct(
        private array $items,
        private array $errors = [],
        private int $totalCartItems = 0,
    ) {
    }

    public function totalCartItems(): int
    {
        return $this->totalCartItems;
    }

    public function hasPlan(): bool
    {
        return $this->items !== [];
    }

    public function valid(): bool
    {
        return $this->errors === [] && count($this->items) <= 1;
    }

    public function single(): ?CartPlanItem
    {
        return count($this->items) === 1 ? $this->items[0] : null;
    }

    /**
     * @return list<CartPlanItem>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        if (count($this->items) > 1 && ! in_array('multiple_payment_plan_products', $this->errors, true)) {
            return [...$this->errors, 'multiple_payment_plan_products'];
        }

        return $this->errors;
    }
}
