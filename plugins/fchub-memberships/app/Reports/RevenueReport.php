<?php

namespace FChubMemberships\Reports;

defined('ABSPATH') || exit;

use FChubMemberships\Storage\AdminMemberQuery;
use FChubMemberships\Storage\PlanRepository;

class RevenueReport
{
    private AdminMemberQuery $memberQuery;
    private PlanRepository $planRepo;
    private string $grantsTable;
    private string $plansTable;
    private string $ordersTable;
    private string $subscriptionsTable;

    public function __construct()
    {
        global $wpdb;
        $this->memberQuery = new AdminMemberQuery();
        $this->planRepo = new PlanRepository();
        $this->grantsTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fchub_membership_grants');
        $this->plansTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fchub_membership_plans');
        $this->ordersTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fct_orders');
        $this->subscriptionsTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fct_subscriptions');
    }

    /**
     * Get revenue grouped by plan per month.
     * Joins grants -> fct_orders to get revenue.
     *
     * @param string $period E.g. '12m', '6m'.
     * @return array Array of ['month' => string, 'plan_id' => int, 'plan_title' => string, 'revenue' => int].
     */
    public function getRevenuePerPlan(string $period = '12m', ?string $from = null, ?string $to = null): array
    {
        global $wpdb;

        $range = $this->resolveRange($period, $from, $to);

        $rows = \FChubMemberships\Support\CustomTableDatabase::getResults(\FChubMemberships\Support\CustomTableDatabase::prepare(
            "SELECT
                g.month,
                g.plan_id,
                p.title AS plan_title,
                COALESCE(SUM(o.total_amount), 0) AS revenue
             FROM (
                SELECT DISTINCT
                    DATE_FORMAT(created_at, '%%Y-%%m') AS month,
                    plan_id,
                    source_id
                FROM {$this->grantsTable}
                WHERE source_type = 'order'
                  AND plan_id IS NOT NULL
                  AND created_at >= %s
                  AND created_at <= %s
             ) g
             JOIN {$this->ordersTable} o ON g.source_id = o.id
             LEFT JOIN {$this->plansTable} p ON g.plan_id = p.id
             GROUP BY month, g.plan_id, p.title
             ORDER BY month ASC, revenue DESC",
            $range['from'],
            $range['to']
        ), ARRAY_A);

        return array_map(function ($row) {
            return [
                'month'      => $row['month'],
                'plan_id'    => (int) $row['plan_id'],
                'plan_title' => $row['plan_title'] ?? __('(Deleted Plan)', 'fchub-memberships'),
                'revenue'    => (int) $row['revenue'],
            ];
        }, $rows ?: []);
    }

    /**
     * Calculate Monthly Recurring Revenue from membership-linked subscriptions.
     * Sums the recurring_amount of active subscriptions tied to membership grants.
     *
     * @return int MRR in the smallest currency unit (cents).
     */
    public function getMRR(): int
    {
        global $wpdb;

        $mrr = \FChubMemberships\Support\CustomTableDatabase::getVar(
            \FChubMemberships\Support\CustomTableDatabase::prepare("SELECT COALESCE(SUM(
                CASE s.billing_interval
                    WHEN 'yearly' THEN s.recurring_amount / 12
                    WHEN 'quarterly' THEN s.recurring_amount / 3
                    ELSE s.recurring_amount
                END
            ), 0)
             FROM (
                SELECT DISTINCT source_id
                FROM {$this->grantsTable}
                WHERE status = 'active'
                  AND source_type = 'subscription'
             ) g
             JOIN {$this->subscriptionsTable} s ON g.source_id = s.id
             WHERE s.status = %s",
                'active',
            )
        );

        return (int) round((float) $mrr);
    }

    /**
     * Get average revenue per active member.
     * Total revenue from membership orders / active member count.
     *
     * @return int Average revenue in the smallest currency unit.
     */
    public function getAverageRevenuePerMember(?string $from = null, ?string $to = null): int
    {
        global $wpdb;

        $range = $this->resolveRange('12m', $from, $to);
        $activeMembers = $this->memberQuery->countActiveMembers(null, $range['to']);

        if ($activeMembers === 0) {
            return 0;
        }

        $totalRevenue = (int) \FChubMemberships\Support\CustomTableDatabase::getVar(\FChubMemberships\Support\CustomTableDatabase::prepare(
            "SELECT COALESCE(SUM(o.total_amount), 0)
             FROM (
                SELECT DISTINCT g.source_id
                FROM {$this->grantsTable} g
                WHERE g.status = 'active'
                  AND g.source_type = 'order'
                  AND g.created_at >= %s
                  AND g.created_at <= %s
             ) distinct_orders
             JOIN {$this->ordersTable} o ON distinct_orders.source_id = o.id",
            $range['from'],
            $range['to']
        ));

        return (int) round($totalRevenue / $activeMembers);
    }

    /**
     * Get lifetime value per plan.
     * Average total revenue per member per plan.
     *
     * @return array Array of ['plan_id' => int, 'plan_title' => string, 'ltv' => int, 'member_count' => int, 'total_revenue' => int].
     */
    public function getLifetimeValuePerPlan(?string $from = null, ?string $to = null): array
    {
        global $wpdb;
        $range = $this->resolveRange('12m', $from, $to);

        $rows = \FChubMemberships\Support\CustomTableDatabase::getResults(\FChubMemberships\Support\CustomTableDatabase::prepare(
            "SELECT
                g.plan_id,
                p.title AS plan_title,
                COUNT(DISTINCT g.user_id) AS member_count,
                COALESCE(SUM(o.total_amount), 0) AS total_revenue
             FROM (
                SELECT DISTINCT plan_id, user_id, source_id
                FROM {$this->grantsTable}
                WHERE source_type = 'order'
                  AND plan_id IS NOT NULL
                  AND created_at >= %s
                  AND created_at <= %s
             ) g
             JOIN {$this->ordersTable} o ON g.source_id = o.id
             LEFT JOIN {$this->plansTable} p ON g.plan_id = p.id
             GROUP BY g.plan_id, p.title
             ORDER BY total_revenue DESC",
            $range['from'],
            $range['to']
        ), ARRAY_A);

        return array_map(function ($row) {
            $memberCount = (int) $row['member_count'];
            $totalRevenue = (int) $row['total_revenue'];
            $ltv = $memberCount > 0 ? (int) round($totalRevenue / $memberCount) : 0;

            return [
                'plan_id'       => (int) $row['plan_id'],
                'plan_title'    => $row['plan_title'] ?? __('(Deleted Plan)', 'fchub-memberships'),
                'ltv'           => $ltv,
                'member_count'  => $memberCount,
                'total_revenue' => $totalRevenue,
            ];
        }, $rows ?: []);
    }

    /**
     * Parse a period string into from/to date strings.
     */
    private function parsePeriod(string $period): array
    {
        $to = current_time('mysql');
        $amount = (int) substr($period, 0, -1);
        $unit = substr($period, -1);

        if ($unit === 'm') {
            $from = gmdate('Y-m-d H:i:s', strtotime("-{$amount} months"));
        } else {
            $from = gmdate('Y-m-d H:i:s', strtotime("-{$amount} days"));
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * @return array{from: string, to: string}
     */
    private function resolveRange(string $period, ?string $from, ?string $to): array
    {
        if ($from !== null && $to !== null && $from !== '' && $to !== '') {
            return [
                'from' => gmdate('Y-m-d 00:00:00', strtotime($from)),
                'to' => gmdate('Y-m-d 23:59:59', strtotime($to)),
            ];
        }

        return $this->parsePeriod($period);
    }
}
