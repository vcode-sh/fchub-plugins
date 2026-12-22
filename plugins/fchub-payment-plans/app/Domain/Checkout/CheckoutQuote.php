<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

use FChubPaymentPlans\Domain\Config\CollectionMode;
use FChubPaymentPlans\Domain\DueDate\ResolvedDueDate;

final readonly class CheckoutQuote
{
    /**
     * @param list<string> $errors
     */
    public function __construct(
        private CartItemContext $item,
        private int $productTotalMinor,
        private int $depositAmountMinor,
        private int $balanceAmountMinor,
        private string $currency,
        private CollectionMode $collectionMode,
        private CheckoutProjectionMode $projectionMode,
        private ResolvedDueDate $dueDate,
        private int $trialDays,
        private string $paymentMethod,
        private bool $gatewaySupportsSubscriptions,
        private CheckoutTextSnapshot $disclosure,
        private CheckoutTextSnapshot $consent,
        private int $consentVersion,
        private string $capturedAtGmt,
        /** @var array<string, mixed> */
        private array $productProfile,
        private array $errors = [],
        private int $taxAmountMinor = 0,
        private int $shippingAmountMinor = 0,
        private int $feeAmountMinor = 0,
    ) {
    }

    public function item(): CartItemContext
    {
        return $this->item;
    }

    public function productTotalMinor(): int
    {
        return $this->productTotalMinor;
    }

    public function depositAmountMinor(): int
    {
        return $this->depositAmountMinor;
    }

    public function balanceAmountMinor(): int
    {
        return $this->balanceAmountMinor;
    }

    public function projectionMode(): CheckoutProjectionMode
    {
        return $this->projectionMode;
    }

    public function collectionMode(): CollectionMode
    {
        return $this->collectionMode;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function paymentMethod(): string
    {
        return $this->paymentMethod;
    }

    public function gatewaySupportsSubscriptions(): bool
    {
        return $this->gatewaySupportsSubscriptions;
    }

    public function dueDate(): ResolvedDueDate
    {
        return $this->dueDate;
    }

    public function disclosure(): CheckoutTextSnapshot
    {
        return $this->disclosure;
    }

    public function consent(): CheckoutTextSnapshot
    {
        return $this->consent;
    }

    public function consentVersion(): int
    {
        return $this->consentVersion;
    }

    public function capturedAtGmt(): string
    {
        return $this->capturedAtGmt;
    }

    public function blocked(): bool
    {
        return $this->projectionMode === CheckoutProjectionMode::Blocked || $this->errors !== [];
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    public function trialDays(): int
    {
        return $this->trialDays;
    }

    public function disclosureText(): string
    {
        return $this->disclosure->text();
    }

    public function consentText(): string
    {
        return $this->consent->text();
    }

    /**
     * @param list<string> $errors
     */
    public function withBlockedErrors(array $errors): self
    {
        return new self(
            $this->item,
            $this->productTotalMinor,
            $this->depositAmountMinor,
            $this->balanceAmountMinor,
            $this->currency,
            $this->collectionMode,
            CheckoutProjectionMode::Blocked,
            $this->dueDate,
            $this->trialDays,
            $this->paymentMethod,
            $this->gatewaySupportsSubscriptions,
            $this->disclosure,
            $this->consent,
            $this->consentVersion,
            $this->capturedAtGmt,
            $this->productProfile,
            $errors,
            $this->taxAmountMinor,
            $this->shippingAmountMinor,
            $this->feeAmountMinor,
        );
    }

    public function withOrderCharges(int $taxAmountMinor, int $shippingAmountMinor, int $feeAmountMinor): self
    {
        return new self(
            $this->item,
            $this->productTotalMinor,
            $this->depositAmountMinor,
            $this->balanceAmountMinor,
            $this->currency,
            $this->collectionMode,
            $this->projectionMode,
            $this->dueDate,
            $this->trialDays,
            $this->paymentMethod,
            $this->gatewaySupportsSubscriptions,
            $this->disclosure,
            $this->consent,
            $this->consentVersion,
            $this->capturedAtGmt,
            $this->productProfile,
            $this->errors,
            max(0, $taxAmountMinor),
            max(0, $shippingAmountMinor),
            max(0, $feeAmountMinor),
        );
    }

    public function fingerprint(): string
    {
        return hash('sha256', wp_json_encode([
            $this->item->productId(),
            $this->item->variationId(),
            $this->item->quantity(),
            $this->productTotalMinor,
            $this->depositAmountMinor,
            $this->balanceAmountMinor,
            $this->projectionMode->value,
            $this->dueDate->dueAtGmt()->format('Y-m-d H:i:s'),
            $this->paymentMethod,
            $this->consentVersion,
        ]) ?: '');
    }

    /**
     * @return array<string, mixed>
     */
    public function toCheckoutData(): array
    {
        $data = [
            'version' => 1,
            'fingerprint' => $this->fingerprint(),
            'product_id' => $this->item->productId(),
            'variation_id' => $this->item->variationId(),
            'original_quantity' => $this->item->quantity(),
            'currency' => $this->currency,
            'product_total' => $this->productTotalMinor,
            'deposit_amount' => $this->depositAmountMinor,
            'balance_amount' => $this->balanceAmountMinor,
            'tax_amount' => $this->taxAmountMinor,
            'shipping_amount' => $this->shippingAmountMinor,
            'fee_amount' => $this->feeAmountMinor,
            'collection_mode' => $this->collectionMode->value,
            'projection_mode' => $this->projectionMode->value,
            'payment_method' => $this->paymentMethod,
            'gateway_supports_subscriptions' => $this->gatewaySupportsSubscriptions,
            'trial_days' => $this->trialDays,
            'product_profile' => $this->productProfile,
            'due_at_gmt' => $this->dueDate->dueAtGmt()->format('Y-m-d H:i:s'),
            'due_at_local' => $this->dueDate->dueAtLocal(),
            'due_timezone' => $this->dueDate->timezone(),
            'late_purchase' => [
                'late' => $this->dueDate->latePurchaseDecision()->late(),
                'policy' => $this->dueDate->latePurchaseDecision()->policy()->value,
                'action' => $this->dueDate->latePurchaseDecision()->action()->value,
            ],
            'disclosure' => $this->disclosure->toArray(),
            'consent' => $this->consent->toArray() + [
                'version' => $this->consentVersion,
                'captured_at_gmt' => $this->capturedAtGmt,
            ],
            'errors' => $this->errors,
        ];

        foreach (['plan_label', 'reminder_days_before', 'overdue_days_after', 'retry_days_after_failure'] as $profileKey) {
            if (array_key_exists($profileKey, $this->productProfile)) {
                $data[$profileKey] = $this->productProfile[$profileKey];
            }
        }

        return $data;
    }
}
