<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class Subscription
{
    /**
     * @param list<Transaction> $transactions
     * @param array<string, string> $sectionParts
     */
    private function __construct(
        public string $uuid,
        public string $title,
        public string $subtitle,
        public string $status,
        public string $nextBillingDate,
        public Money $recurring,
        public int $billTimes,
        public int $billCount,
        public string $paymentMethodTitle,
        public string $cardBrand,
        public string $cardLastFour,
        public string $orderUuid,
        public SubscriptionActions $actions,
        public array $transactions,
        public array $sectionParts,
    ) {
    }

    /** @param array<string, string> $sectionParts */
    public static function fromApi(Fields $f, array $sectionParts): self
    {
        $currency = $f->string('currency');
        $billing = $f->fields('billing_info');

        return new self(
            $f->string('uuid'),
            $f->string('title'),
            $f->optionalString('subtitle'),
            self::displayStatus($f),
            $f->optionalString('next_billing_date'),
            new Money($f->int('recurring_amount'), $currency),
            $f->int('bill_times'),
            $f->int('bill_count'),
            $f->optionalString('payment_method_title'),
            $billing->optionalString('brand'),
            $billing->optionalString('last_four'),
            $f->fields('order')->string('uuid'),
            new SubscriptionActions(
                $f->bool('can_upgrade'),
                $f->bool('can_switch_payment_method'),
                $f->bool('can_update_payment_method'),
                $f->bool('can_pause'),
                $f->bool('can_resume'),
                $f->bool('can_early_pay'),
                // Stock ViewSubscription.isCancelable uses raw status, never overridden_status.
                !($f->int('bill_times') > 1 || $f->string('status') === 'canceled'),
            ),
            array_map(static fn (Fields $t): Transaction => Transaction::fromApi($t, $currency), $f->list('transactions')),
            $sectionParts,
        );
    }

    /** FluentCart's own rule (Start.js `subscriptionStatus`): a non-empty override wins. */
    public static function displayStatus(Fields $f): string
    {
        return $f->optionalString('overridden_status') ?: $f->string('status');
    }
}
