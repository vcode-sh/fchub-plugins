<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

final class CartProjection
{
    /**
     * @param list<array<string, mixed>> $cartData
     * @return list<array<string, mixed>>
     */
    public function project(array $cartData, CartPlanItem $planItem, CheckoutQuote $quote): array
    {
        $projected = $cartData;
        $item = $projected[$planItem->cartIndex()] ?? null;

        if (! is_array($item)) {
            return $projected;
        }

        $projected[$planItem->cartIndex()] = match ($quote->projectionMode()) {
            CheckoutProjectionMode::FullPayment => $this->withAmount($item, $quote->productTotalMinor(), $quote),
            CheckoutProjectionMode::NativeSubscription => $this->asNativeSubscription($item, $quote),
            CheckoutProjectionMode::ManualPaymentLink,
            CheckoutProjectionMode::ImmediateManualPaymentLink => $this->withAmount($item, $quote->depositAmountMinor(), $quote),
            CheckoutProjectionMode::Blocked => $item,
        };

        return $projected;
    }

    /**
     * @var list<string>
     */
    private const SUBSCRIPTION_OTHER_INFO_KEYS = [
        'trial_days',
        'repeat_interval',
        'times',
        'manage_setup_fee',
        'signup_fee_name',
        'signup_fee',
        'billing_summary',
    ];

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function withAmount(array $item, int $amount, CheckoutQuote $quote): array
    {
        $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];
        $originalPaymentType = $this->originalPaymentType($item, $otherInfo);

        foreach (self::SUBSCRIPTION_OTHER_INFO_KEYS as $key) {
            unset($otherInfo[$key]);
        }

        $otherInfo['payment_type'] = $originalPaymentType;
        $item['payment_type'] = $originalPaymentType;
        $item['other_info'] = $otherInfo;

        $quantity = max(1, (int) ($item['quantity'] ?? 1));

        if ($quantity > 1 && $amount % $quantity === 0) {
            $item['unit_price'] = intdiv($amount, $quantity);
            $item['subtotal'] = $amount;
            $item['line_total'] = $amount;

            return $this->mark($item, $quote);
        }

        $item['quantity'] = 1;
        $item['unit_price'] = $amount;
        $item['subtotal'] = $amount;
        $item['line_total'] = $amount;

        return $this->mark($item, $quote);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function asNativeSubscription(array $item, CheckoutQuote $quote): array
    {
        $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];
        $originalPaymentType = $this->originalPaymentType($item, $otherInfo);
        $quantity = max(1, (int) ($item['quantity'] ?? 1));
        $balanceTotal = $quote->balanceAmountMinor();
        $depositTotal = $quote->depositAmountMinor();

        if ($quantity > 1 && $balanceTotal % $quantity === 0 && $depositTotal % $quantity === 0) {
            $projectedQuantity = $quantity;
            $unitBalance = intdiv($balanceTotal, $quantity);
            $unitSignupFee = intdiv($depositTotal, $quantity);
        } else {
            $projectedQuantity = 1;
            $unitBalance = $balanceTotal;
            $unitSignupFee = $depositTotal;
        }

        $item['quantity'] = $projectedQuantity;
        $item['payment_type'] = 'subscription';
        $item['unit_price'] = $unitBalance;
        $item['subtotal'] = $balanceTotal;
        $item['line_total'] = $balanceTotal;
        $item['other_info'] = array_replace($otherInfo, [
            'payment_type' => 'subscription',
            'trial_days' => $quote->trialDays(),
            'repeat_interval' => 'monthly',
            'times' => 1,
            'manage_setup_fee' => 'yes',
            'signup_fee_name' => __('Deposit', 'fchub-payment-plans'),
            'signup_fee' => $unitSignupFee,
            'fchub_payment_plan_original_payment_type' => $originalPaymentType,
            'fchub_payment_plan' => $quote->toCheckoutData(),
        ]);

        return $this->mark($item, $quote);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function mark(array $item, CheckoutQuote $quote): array
    {
        $otherInfo = is_array($item['other_info'] ?? null) ? $item['other_info'] : [];
        $originalPaymentType = $this->originalPaymentType($item, $otherInfo);

        $item['other_info'] = array_replace($otherInfo, [
            'is_price_locked' => 'yes',
            'fchub_payment_plan' => $quote->toCheckoutData(),
            'fchub_payment_plan_original_payment_type' => $originalPaymentType,
            'fchub_payment_plan_projected_quantity' => max(1, (int) ($item['quantity'] ?? 1)),
            'fchub_payment_plan_projected' => 'yes',
        ]);

        return $item;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $otherInfo
     */
    private function originalPaymentType(array $item, array $otherInfo): string
    {
        $originalPaymentType = $this->stringValue($otherInfo['fchub_payment_plan_original_payment_type'] ?? null);
        if ($originalPaymentType !== '') {
            return $originalPaymentType;
        }

        $fallback = $this->stringValue($otherInfo['payment_type'] ?? ($item['payment_type'] ?? 'onetime'));

        return $fallback !== '' ? $fallback : 'onetime';
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
