<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

use DateTimeImmutable;
use FChubPaymentPlans\Domain\Config\CollectionMode;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Domain\DueDate\LatePurchaseAction;

final readonly class QuoteCalculator
{
    private const MAX_NATIVE_TRIAL_DAYS = 365;

    public function __construct(
        private DueDateResolver $dueDateResolver,
        private MerchantTextResolver $textResolver,
    ) {
    }

    public function quote(
        CartItemContext $item,
        PlanConfig $config,
        DateTimeImmutable $purchaseAt,
        string $siteTimezone,
        string $locale,
        string $paymentMethod,
        bool $gatewaySupportsSubscriptions,
        string $currency = 'EUR',
    ): CheckoutQuote {
        $dueDate = $this->dueDateResolver->resolve($config, $purchaseAt, $siteTimezone);
        $productTotal = $item->lineTotalMinor();
        $deposit = $this->depositAmount($config, $productTotal, $item->quantity());
        $balance = $this->balanceAmount($config, $productTotal, $deposit, $item->quantity());
        $trialDays = $this->trialDays($purchaseAt, $dueDate->dueAtGmt());
        $errors = $this->amountErrors($productTotal, $deposit, $balance);
        $lateAction = $dueDate->latePurchaseDecision()->action();
        $mode = $this->projectionMode($config, $lateAction, $gatewaySupportsSubscriptions, $trialDays, $errors);
        $errors = [...$errors, ...$this->projectionErrors($config, $lateAction, $gatewaySupportsSubscriptions, $trialDays, $mode)];

        if ($mode === CheckoutProjectionMode::FullPayment) {
            $deposit = $productTotal;
            $balance = 0;
            $trialDays = 0;
        }

        $disclosure = CheckoutTextSnapshot::fromSelection(
            $this->textResolver->resolve($config, 'checkout_disclosure', $locale),
        );
        $consent = CheckoutTextSnapshot::fromSelection(
            $this->textResolver->resolve($config, 'consent_text', $locale),
        );

        return new CheckoutQuote(
            $item,
            $productTotal,
            $deposit,
            $balance,
            $currency,
            $config->collectionMode(),
            $mode,
            $dueDate,
            $trialDays,
            $paymentMethod,
            $gatewaySupportsSubscriptions,
            $disclosure,
            $consent,
            $config->int('consent_version'),
            $purchaseAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $this->productProfileSnapshot($config, $dueDate, $locale),
            $errors,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function productProfileSnapshot(
        PlanConfig $config,
        \FChubPaymentPlans\Domain\DueDate\ResolvedDueDate $dueDate,
        string $locale,
    ): array {
        $rule = $dueDate->rule();
        $rawConfig = $config->toArray();
        $planLabel = $this->textResolver->resolve($config, 'label', $locale)->text();

        return [
            'plan_kind' => $config->productKind()->value,
            'plan_label' => $planLabel !== '' ? $planLabel : $config->string('label'),
            'due_rule_type' => $rule->type()->value,
            'due_rule_value' => $rule->valueForSnapshot(),
            'late_purchase_policy' => $config->latePurchasePolicy()->value,
            'capacity_policy' => $config->capacityPolicy()->value,
            'allow_early_payment' => $config->bool('allow_early_payment'),
            'send_balance_link_immediately' => $config->bool('send_balance_link_immediately'),
            'payment_link_ttl_days' => $config->int('payment_link_ttl_days'),
            'reminder_days_before' => $this->positiveIntList($rawConfig['reminder_days_before'] ?? null),
            'overdue_days_after' => $this->positiveIntList($rawConfig['overdue_days_after'] ?? null),
            'retry_days_after_failure' => $this->positiveIntList($rawConfig['retry_days_after_failure'] ?? null),
            'event' => $config->eventSchedule()->toArray(),
        ];
    }

    /**
     * @return list<int>
     */
    private function positiveIntList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $days = [];
        foreach ($values as $day) {
            if (is_numeric($day) && (int) $day > 0) {
                $days[] = (int) $day;
            }
        }

        return array_values(array_unique($days));
    }

    private function depositAmount(PlanConfig $config, int $productTotal, int $quantity): int
    {
        if ($config->string('deposit_type') === 'percent') {
            return intdiv($productTotal * $config->int('deposit_percent'), 100);
        }

        return $config->int('deposit_amount') * $quantity;
    }

    private function balanceAmount(PlanConfig $config, int $productTotal, int $deposit, int $quantity): int
    {
        if ($config->string('balance_type') === 'fixed') {
            return $config->int('balance_amount') * $quantity;
        }

        return $productTotal - $deposit;
    }

    private function trialDays(DateTimeImmutable $purchaseAt, DateTimeImmutable $dueAtGmt): int
    {
        $seconds = $dueAtGmt->getTimestamp() - $purchaseAt->setTimezone(new \DateTimeZone('UTC'))->getTimestamp();

        return $seconds > 0 ? (int) ceil($seconds / DAY_IN_SECONDS) : 0;
    }

    /**
     * @return list<string>
     */
    private function amountErrors(int $productTotal, int $deposit, int $balance): array
    {
        $errors = [];

        if ($productTotal <= 0) {
            $errors[] = 'invalid_product_total';
        }

        if ($deposit <= 0) {
            $errors[] = 'invalid_deposit_amount';
        }

        if ($balance < 0 || $deposit + $balance > $productTotal) {
            $errors[] = 'plan_amounts_exceed_total';
        }

        if ($balance <= 0) {
            $errors[] = 'invalid_balance_amount';
        }

        return $errors;
    }

    /**
     * @param list<string> $errors
     */
    private function projectionMode(
        PlanConfig $config,
        LatePurchaseAction $lateAction,
        bool $gatewaySupportsSubscriptions,
        int $trialDays,
        array $errors,
    ): CheckoutProjectionMode {
        if ($errors !== []) {
            return CheckoutProjectionMode::Blocked;
        }

        if ($lateAction === LatePurchaseAction::PayFullNow) {
            return CheckoutProjectionMode::FullPayment;
        }

        if ($lateAction === LatePurchaseAction::BlockCheckout) {
            return CheckoutProjectionMode::Blocked;
        }

        if ($lateAction === LatePurchaseAction::CreateImmediateBalanceLink) {
            return CheckoutProjectionMode::ImmediateManualPaymentLink;
        }

        if ($config->collectionMode() === CollectionMode::ManualOnly) {
            return CheckoutProjectionMode::ManualPaymentLink;
        }

        $nativeAutoPossible = $gatewaySupportsSubscriptions && $trialDays > 0 && $trialDays <= self::MAX_NATIVE_TRIAL_DAYS;

        if ($nativeAutoPossible) {
            return CheckoutProjectionMode::NativeSubscription;
        }

        if ($config->collectionMode() === CollectionMode::RequireAuto) {
            return CheckoutProjectionMode::Blocked;
        }

        return CheckoutProjectionMode::ManualPaymentLink;
    }

    /**
     * @return list<string>
     */
    private function projectionErrors(
        PlanConfig $config,
        LatePurchaseAction $lateAction,
        bool $gatewaySupportsSubscriptions,
        int $trialDays,
        CheckoutProjectionMode $mode,
    ): array {
        if ($mode !== CheckoutProjectionMode::Blocked) {
            return [];
        }

        if ($lateAction === LatePurchaseAction::BlockCheckout) {
            return ['late_purchase_blocked'];
        }

        if ($config->collectionMode() === CollectionMode::RequireAuto && ! $gatewaySupportsSubscriptions) {
            return ['automatic_collection_unsupported_gateway'];
        }

        if ($config->collectionMode() === CollectionMode::RequireAuto && ($trialDays <= 0 || $trialDays > self::MAX_NATIVE_TRIAL_DAYS)) {
            return ['automatic_collection_due_date_out_of_range'];
        }

        return ['checkout_blocked'];
    }
}
