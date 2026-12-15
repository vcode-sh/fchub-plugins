<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/** FluentCart's dashboard index: recent orders plus add-on HTML around them. */
final readonly class DashboardSummary
{
    /**
     * @param list<OrderSummary> $recentOrders
     * @param array<string, string> $sectionParts
     */
    private function __construct(public array $recentOrders, public array $sectionParts)
    {
    }

    public static function fromApi(Fields $f): self
    {
        return new self(
            array_map(OrderSummary::fromApi(...), $f->fields('dashboard_data')->list('orders')),
            $f->htmlParts('sections_parts'), // FluentCart's spelling, not section_parts
        );
    }
}
