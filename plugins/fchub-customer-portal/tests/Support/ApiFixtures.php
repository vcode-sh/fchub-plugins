<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Support;

/** Response bodies shaped exactly like FluentCart 2.3.1's customer-profile API. */
final class ApiFixtures
{
    /** @return array<string, mixed> */
    public static function licenseRow(): array
    {
        return [
            'license_key' => 'cp-license', 'title' => 'Portal fixture', 'subtitle' => null,
            'status' => 'active', 'expiration_date' => null, 'activation_count' => '2', 'limit' => '0',
        ];
    }

    /** @return array<string, mixed> */
    public static function orderRow(string $uuid = 'ord-1'): array
    {
        return [
            'created_at' => '2026-10-01 10:00:00', 'invoice_no' => 'INV-1', 'total_amount' => 4900,
            'currency' => 'PLN', 'uuid' => $uuid, 'type' => 'payment', 'status' => 'completed',
            'renewals_count' => '0',
            'order_items' => [['id' => 1, 'post_title' => 'Course', 'title' => 'Lifetime', 'quantity' => '1', 'payment_type' => 'onetime']],
        ];
    }

    /** @return array<string, mixed> */
    public static function index(): array
    {
        return [
            'message' => 'Success',
            'dashboard_data' => ['orders' => [self::orderRow()]],
            'sections_parts' => ['before_orders_table' => '<p>before</p>', 'after_orders_table' => ''],
        ];
    }

    /** @return array<string, mixed> */
    public static function orders(int $total = 1): array
    {
        return ['orders' => [
            'current_page' => 1, 'data' => $total > 0 ? [self::orderRow()] : [], 'per_page' => 10,
            'last_page' => 1, 'total' => $total, 'from' => 1, 'to' => $total,
        ]];
    }

    /** @return array<string, mixed> */
    public static function transaction(): array
    {
        return [
            'uuid' => 'txn-1', 'invoice_no' => 'INV-1', 'created_at' => '2026-10-01 10:00:00', 'total' => '4900',
            'currency' => 'PLN', 'status' => 'succeeded', 'payment_method_title' => 'Card',
            'card_brand' => null, 'card_last_4' => null, 'receipt_download_url' => 'https://example.test/receipt',
        ];
    }

    /** @return array<string, mixed> */
    public static function order(): array
    {
        return [
            'order' => [
                'uuid' => 'ord-1', 'invoice_no' => 'INV-1', 'created_at' => '2026-10-01 10:00:00', 'currency' => 'PLN',
                'status' => 'completed', 'payment_status' => 'paid', 'fulfillment_type' => 'digital', 'shipping_status' => '',
                'subtotal' => 5000, 'coupon_discount_total' => 100, 'manual_discount_total' => 0, 'shipping_total' => 0,
                'tax_total' => 0, 'total_amount' => 4900, 'total_paid' => '4900', 'total_refund' => '0',
                'payment_method' => 'stripe', 'billing_address_text' => 'Jane Doe, Poznań', 'shipping_address_text' => '',
                'order_items' => [[
                    'post_title' => 'Course', 'variation_display_title' => 'Lifetime', 'quantity' => '1',
                    'unit_price' => 5000, 'line_total' => 4900, 'image' => '', 'url' => 'https://example.test/course', 'meta_lines' => [],
                ]],
                'transactions' => [self::transaction()],
            ],
            'section_parts' => ['before_summary' => '', 'end_of_order' => '<div>addon</div>'],
        ];
    }

    /** @return array<string, mixed> */
    public static function subscriptions(): array
    {
        return ['message' => 'Success', 'subscriptions' => [
            'data' => [[
                'uuid' => 'sub-1', 'item_name' => 'Pro plan', 'status' => 'active', 'overridden_status' => '',
                'next_billing_date' => '2026-12-01 00:00:00', 'payment_method_title' => 'Card',
            ]],
            'total' => 1, 'per_page' => 10, 'current_page' => 1, 'last_page' => 1,
        ]];
    }

    /** @return array<string, mixed> */
    public static function subscription(string $overridden = ''): array
    {
        return [
            'message' => 'Success',
            'subscription' => [
                'uuid' => 'sub-1', 'title' => 'Pro plan', 'subtitle' => 'Monthly', 'status' => 'active',
                'overridden_status' => $overridden, 'next_billing_date' => '2026-12-01 00:00:00',
                'recurring_amount' => '1900', 'currency' => 'PLN', 'bill_times' => '0', 'bill_count' => '3',
                'payment_method_title' => 'Card', 'billing_info' => ['brand' => 'visa', 'last_four' => null],
                'order' => ['uuid' => 'ord-1'], 'can_upgrade' => true, 'can_switch_payment_method' => false,
                'can_update_payment_method' => true, 'can_pause' => false, 'can_resume' => false, 'can_early_pay' => false,
                'transactions' => [self::transaction()],
            ],
            'section_parts' => ['end_of_subscription' => ''],
        ];
    }

    /** @return array<string, mixed> */
    public static function downloads(int $total = 1): array
    {
        return ['message' => 'Success', 'downloads' => [
            'data' => $total > 0 ? [['file_size' => '2 MB', 'title' => 'Ebook.pdf', 'download_url' => 'https://example.test/dl']] : [],
            'total' => $total, 'per_page' => 10, 'current_page' => 1, 'last_page' => $total > 0 ? 1 : 0,
        ]];
    }

    /** @return array<string, mixed> */
    public static function address(string $type = 'billing', string $primary = '1'): array
    {
        return [
            'id' => 7, 'customer_id' => '3', 'is_primary' => $primary, 'type' => $type, 'status' => 'active',
            'label' => 'Home', 'name' => 'Jane Doe', 'address_1' => 'Street 1', 'address_2' => '', 'city' => 'Poznań',
            'state' => '', 'phone' => null, 'email' => 'jane@example.test', 'postcode' => '60-001', 'country' => 'PL',
            'company_name' => '', 'vat_number' => '',
            'formatted_address' => ['full_address' => 'Street 1, 60-001 Poznań, Poland'],
        ];
    }

    /** @return array<string, mixed> */
    public static function profile(): array
    {
        return ['message' => 'Success', 'data' => [
            'email' => 'jane@example.test', 'first_name' => 'Jane', 'last_name' => 'Doe',
            'billing_address' => [self::address()], 'shipping_address' => [self::address('shipping', '0')],
        ]];
    }
}
