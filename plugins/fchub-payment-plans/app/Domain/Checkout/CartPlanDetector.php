<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

use FChubPaymentPlans\Domain\Config\CollectionMode;
use FChubPaymentPlans\Domain\Config\PlanConfig;

final readonly class CartPlanDetector
{
    public function __construct(private ProductPlanResolver $resolver)
    {
    }

    /**
     * @param list<array<string, mixed>> $cartData
     */
    public function detect(array $cartData): CartPlanDetection
    {
        $items = [];
        $errors = [];
        $totalCartItems = 0;

        foreach ($cartData as $index => $cartItem) {
            $item = CartItemContext::fromArray($cartItem);

            if ($item === null) {
                continue;
            }

            if (! in_array($item->paymentType(), ['fee', 'signup_fee'], true)) {
                ++$totalCartItems;
            }

            $config = $this->resolver->resolve($item);

            if ($config === null) {
                continue;
            }

            if ($item->paymentType() === 'subscription') {
                $errors[] = 'native_subscription_product_not_supported';
            } elseif ($this->fixedDepositCoversFullItemPrice($item, $config)) {
                // Cheap variations where deposit >= variation price fall back to full payment
                // instead of deadlocking checkout with a 403 validation error.
                continue;
            }

            $items[] = new CartPlanItem($index, $item, $config);
        }

        if (count($items) === 1 && $totalCartItems > 1) {
            $planConfig = $items[0]->config();
            if ($planConfig->bool('block_order_bumps') || $planConfig->collectionMode() !== CollectionMode::ManualOnly) {
                $errors[] = 'mixed_cart_not_allowed';
            }
        }

        return new CartPlanDetection($items, array_values(array_unique($errors)), $totalCartItems);
    }

    private function fixedDepositCoversFullItemPrice(CartItemContext $item, PlanConfig $config): bool
    {
        if ($config->string('deposit_type') !== 'fixed') {
            return false;
        }

        $depositTotal = $config->int('deposit_amount') * $item->quantity();

        return $depositTotal > 0 && $item->lineTotalMinor() > 0 && $depositTotal >= $item->lineTotalMinor();
    }
}
