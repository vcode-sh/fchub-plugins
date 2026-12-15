<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/** One order as the order detail view shows it. */
final readonly class Order
{
    /**
     * @param list<OrderLine> $lines
     * @param list<Transaction> $transactions
     * @param array<string, string> $sectionParts add-on HTML keyed by FluentCart's slot names
     */
    private function __construct(
        public string $uuid,
        public string $invoiceNo,
        public string $createdAt,
        public string $status,
        public string $paymentStatus,
        public string $fulfillmentType,
        public array $lines,
        public Money $subtotal,
        public Money $discount,
        public Money $shipping,
        public Money $tax,
        public Money $total,
        public Money $refunded,
        public string $paymentMethod,
        public string $billingAddressText,
        public string $shippingAddressText,
        public array $transactions,
        public array $sectionParts,
    ) {
    }

    /** @param array<string, string> $sectionParts */
    public static function fromApi(Fields $f, array $sectionParts): self
    {
        $currency = $f->string('currency');
        $money = static fn (int $minor): Money => new Money($minor, $currency);
        $lines = [];
        foreach ($f->list('order_items') as $line) {
            // Signup fees are described on their subscription parent's meta lines.
            if ($line->optionalString('payment_type') !== 'signup_fee') {
                $lines[] = OrderLine::fromApi($line, $currency);
            }
        }

        return new self(
            $f->string('uuid'),
            $f->optionalString('invoice_no'),
            $f->string('created_at'),
            $f->string('status'),
            $f->string('payment_status'),
            $f->optionalString('fulfillment_type'),
            $lines,
            $money($f->int('subtotal')),
            $money($f->int('coupon_discount_total') + $f->int('manual_discount_total')),
            $money($f->int('shipping_total')),
            $money($f->int('tax_total')),
            $money($f->int('total_amount')),
            $money($f->int('total_refund')),
            $f->optionalString('payment_method'),
            $f->optionalString('billing_address_text'),
            $f->optionalString('shipping_address_text'),
            array_map(static fn (Fields $t): Transaction => Transaction::fromApi($t, $currency), $f->list('transactions')),
            $sectionParts,
        );
    }
}
