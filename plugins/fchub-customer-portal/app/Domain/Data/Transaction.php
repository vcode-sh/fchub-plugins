<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class Transaction
{
    private function __construct(
        public string $uuid,
        public string $invoiceNo,
        public string $createdAt,
        public Money $total,
        public string $status,
        public string $paymentMethodTitle,
        public string $receiptUrl,
    ) {
    }

    public static function fromApi(Fields $f, string $fallbackCurrency): self
    {
        return new self(
            $f->string('uuid'),
            $f->optionalString('invoice_no'),
            $f->string('created_at'),
            new Money($f->int('total'), $f->optionalString('currency') ?: $fallbackCurrency),
            $f->string('status'),
            $f->optionalString('payment_method_title'),
            $f->optionalString('receipt_download_url'),
        );
    }
}
