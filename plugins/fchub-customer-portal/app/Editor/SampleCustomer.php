<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Editor;

use FChubCustomerPortal\FluentCart\RestResult;
use FChubCustomerPortal\FluentCart\RestTransport;

defined('ABSPATH') || exit;

/** Fictional customer-profile responses, hydrated by the same PortalApi as live data. */
final readonly class SampleCustomer implements RestTransport
{
    public function get(string $route, array $query): RestResult
    {
        $rows = match ($route) {
            'orders' => [[
                'uuid' => 'sample-order-1', 'invoice_no' => 'INV-SAMPLE-001',
                'created_at' => '2026-10-01 10:00:00', 'status' => 'completed',
                'total_amount' => 4900, 'currency' => 'GBP', 'renewals_count' => 0,
                'order_items' => [['post_title' => 'Sample course']],
            ]],
            'subscriptions' => [[
                'uuid' => 'sample-subscription-1', 'item_name' => 'Sample membership',
                'status' => 'active', 'overridden_status' => '',
                'next_billing_date' => '2026-12-01 00:00:00', 'payment_method_title' => 'Card',
            ]],
            'downloads' => [[
                'title' => 'Getting started.pdf', 'file_size' => '2 MB',
                'download_url' => 'https://example.test/sample-download',
            ]],
            default => null,
        };
        if ($rows === null) {
            return new RestResult(404, ['message' => 'No sample data is available for this route.']);
        }
        $page = max(1, (int) ($query['page'] ?? 1));
        return new RestResult(200, [$route => [
            'data' => $page === 1 ? $rows : [], 'total' => count($rows),
            'per_page' => 10, 'current_page' => $page, 'last_page' => 1,
        ]]);
    }
}
