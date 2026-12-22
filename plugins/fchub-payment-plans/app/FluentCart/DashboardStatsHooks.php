<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Storage\ScheduleReportingQuery;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;

/**
 * Adds a Pending Balances KPI tile to the FluentCart admin dashboard and surfaces
 * an actionable admin notice when payment plan schedules require attention.
 */
final readonly class DashboardStatsHooks
{
    private ScheduleReportingQuery $reporting;

    public function __construct(
        ScheduleRepository $schedules,
        ?ScheduleReportingQuery $reporting = null,
    ) {
        $this->reporting = $reporting ?? $schedules->reporting();
    }

    public function register(): void
    {
        add_filter('fluent_cart/dashboard_stats', [$this, 'appendPendingBalancesStat'], 20, 1);
        add_filter('fluent_cart/admin_notices', [$this, 'appendAttentionNotice'], 20, 1);
    }

    /**
     * @param list<array<string, mixed>> $stats
     * @return list<array<string, mixed>>
     */
    public function appendPendingBalancesStat(array $stats): array
    {
        $outstanding = $this->reporting->outstandingByCurrency();
        $counts = $this->reporting->statusCounts();

        if ($outstanding === [] && (int) ($counts['all'] ?? 0) === 0) {
            return $stats;
        }

        $baseCurrency = $this->baseCurrency();
        if ($outstanding !== []) {
            $currency = isset($outstanding[$baseCurrency])
                ? $baseCurrency
                : (string) array_key_first($outstanding);
            $minorTotal = (int) ($outstanding[$currency] ?? 0);
        } else {
            $currency = $baseCurrency;
            $minorTotal = 0;
        }

        // FluentCart dashboard tiles with has_currency=true run CurrencyFormatter.scaled(),
        // which expects major units (same as RevenueReportService net_sales).
        $majorAmount = round($minorTotal / 100, 2);

        $stats[] = [
            'title' => __('Pending Balances', Constants::TEXT_DOMAIN),
            'current_count' => $majorAmount,
            'icon' => 'Currency',
            'url' => $this->schedulesAdminUrl('active'),
            'has_currency' => true,
            'currency' => $currency,
        ];

        return $stats;
    }

    /**
     * @param list<array<string, mixed>> $notices
     * @return list<array<string, mixed>>
     */
    public function appendAttentionNotice(array $notices): array
    {
        $counts = $this->reporting->statusCounts();
        $attention = (int) ($counts['attention'] ?? 0);

        if ($attention <= 0) {
            return $notices;
        }

        $message = $attention === 1
            ? __('1 payment plan schedule needs attention (overdue, failed, or awaiting manual payment).', Constants::TEXT_DOMAIN)
            : sprintf(
                /* translators: %d: number of schedules needing attention. */
                __('%d payment plan schedules need attention (overdue, failed, or awaiting manual payment).', Constants::TEXT_DOMAIN),
                $attention,
            );

        $notices[] = [
            'id' => 'fchub_payment_plans_attention',
            'type' => 'warning',
            'html' => '<p style="margin:0;">'
                . esc_html($message)
                . ' <a href="' . esc_url($this->schedulesAdminUrl('attention')) . '" style="font-weight:600;text-decoration:underline;">'
                . esc_html__('Review schedules', Constants::TEXT_DOMAIN)
                . '</a></p>',
        ];

        return $notices;
    }

    private function schedulesAdminUrl(string $status): string
    {
        if (class_exists('\\FluentCart\\App\\Hooks\\Handlers\\ModuleImportMap')) {
            return admin_url('admin.php?page=fluent-cart#/payment-plans/schedules?status=' . rawurlencode($status));
        }

        return admin_url('admin.php?page=' . Constants::PLUGIN_SLUG . '#/schedules?status=' . rawurlencode($status));
    }

    private function baseCurrency(): string
    {
        $class = '\\FluentCart\\App\\Modules\\MultiCurrency\\Services\\BaseCurrency';
        if (class_exists($class) && is_callable([$class, 'get'])) {
            try {
                $currency = $class::get();
                if (is_string($currency) && trim($currency) !== '') {
                    return strtoupper(trim($currency));
                }
            } catch (\Throwable) {
                // Fall back to EUR below.
            }
        }

        return 'EUR';
    }
}
