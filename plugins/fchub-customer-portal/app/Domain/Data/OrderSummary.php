<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/** A row in the orders list and the dashboard's recent orders. */
final readonly class OrderSummary
{
    /** @param list<string> $productTitles */
    private function __construct(
        public string $uuid,
        public string $invoiceNo,
        public string $createdAt,
        public string $status,
        public Money $total,
        public array $productTitles,
        public int $renewalsCount,
    ) {
    }

    public static function fromApi(Fields $f): self
    {
        return new self(
            $f->string('uuid'),
            $f->optionalString('invoice_no'),
            $f->string('created_at'),
            $f->string('status'),
            new Money($f->int('total_amount'), $f->string('currency')),
            array_map(static fn (Fields $item): string => $item->string('post_title'), $f->list('order_items')),
            $f->int('renewals_count'),
        );
    }
}
