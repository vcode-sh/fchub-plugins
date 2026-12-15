<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class SubscriptionSummary
{
    private function __construct(
        public string $uuid,
        public string $title,
        public string $status,
        public string $nextBillingDate,
        public string $paymentMethodTitle,
    ) {
    }

    public static function fromApi(Fields $f): self
    {
        return new self(
            $f->string('uuid'),
            $f->string('item_name'),
            Subscription::displayStatus($f),
            $f->optionalString('next_billing_date'),
            $f->optionalString('payment_method_title'),
        );
    }
}
