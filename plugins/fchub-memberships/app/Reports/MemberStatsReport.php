<?php

namespace FChubMemberships\Reports;

defined('ABSPATH') || exit;

use FChubMemberships\Storage\AdminMemberQuery;
use FChubMemberships\Storage\PlanRepository;

class MemberStatsReport
{
    private AdminMemberQuery $memberQuery;
    private PlanRepository $planRepo;
    private string $statsTable;
    private string $grantsTable;

    public function __construct()
    {
        global $wpdb;
        $this->memberQuery = new AdminMemberQuery();
        $this->planRepo = new PlanRepository();
        $this->statsTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fchub_membership_stats_daily');
        $this->grantsTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fchub_membership_grants');
    }

    /**
     * Get overview stats for the dashboard.
     */
    public function getOverview(?string $from = null, ?string $to = null): array
    {
        global $wpdb;

        $range = $this->resolveRange('30d', $from, $to);
        $activeAt = $range['to_datetime'];

        $activeMembers = $this->memberQuery->countActiveMembers(null, $activeAt);
        $newThisMonth = $this->memberQuery->countNewMembers($range['from_datetime'], $range['to_datetime']);
        $churnedThisMonth = $this->memberQuery->countChurnedMembers($range['from_datetime'], $range['to_datetime']);

        $churnRate = 0.0;
        if ($activeMembers + $churnedThisMonth > 0) {
            $churnRate = round(($churnedThisMonth / ($activeMembers + $churnedThisMonth)) * 100, 2);
        }

        $plansTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fchub_membership_plans');
        $protectionTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fchub_membership_protection_rules');

        $activePlans = (int) \FChubMemberships\Support\CustomTableDatabase::getVar(
            \FChubMemberships\Support\CustomTableDatabase::prepare(
                "SELECT COUNT(*) FROM {$plansTable} WHERE status = %s",
                'active',
            )
        );
        $contentProtected = (int) \FChubMemberships\Support\CustomTableDatabase::getVar(
            \FChubMemberships\Support\CustomTableDatabase::prepare(
                "SELECT COUNT(*) FROM {$protectionTable} WHERE 1 = %d",
                1,
            )
        );
        $grantsThisMonth = (int) \FChubMemberships\Support\CustomTableDatabase::getVar(\FChubMemberships\Support\CustomTableDatabase::prepare(
            "SELECT COUNT(*) FROM {$this->grantsTable} WHERE created_at >= %s AND created_at <= %s",
            $range['from_datetime'],
            $range['to_datetime']
        ));

        return [
            'active_members'      => $activeMembers,
            'active_plans'        => $activePlans,
            'content_protected'   => $contentProtected,
            'grants_this_month'   => $grantsThisMonth,
            'new_this_month'      => $newThisMonth,
            'churned_this_month'  => $churnedThisMonth,
            'churn_rate'          => $churnRate,
        ];
    }

    /**
     * Get member counts over time for charting.
     *
     * @param string $period E.g. '12m', '6m', '30d'.
     * @return array Array of ['date' => string, 'count' => int].
     */
    public function getMembersOverTime(string $period = '12m', ?string $from = null, ?string $to = null): array
    {
        global $wpdb;

        $range = $this->resolveRange($period, $from, $to);

        $rows = \FChubMemberships\Support\CustomTableDatabase::getResults(\FChubMemberships\Support\CustomTableDatabase::prepare(
            "SELECT stat_date AS date, SUM(active_count) AS count
             FROM {$this->statsTable}
             WHERE plan_id = 0
               AND stat_date >= %s AND stat_date <= %s
             GROUP BY stat_date
             ORDER BY stat_date ASC",
            $range['from_date'],
            $range['to_date']
        ), ARRAY_A);

        return array_map(function ($row) {
            return [
                'date'  => $row['date'],
                'count' => (int) $row['count'],
            ];
        }, $rows ?: []);
    }

    /**
     * Get member distribution across plans.
     *
     * @return array Array of ['plan_id' => int, 'plan_title' => string, 'count' => int].
     */
    public function getPlanDistribution(?string $from = null, ?string $to = null): array
    {
        global $wpdb;
        $range = $this->resolveRange('30d', $from, $to);
        $now = $range['to_datetime'];
        $plansTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fchub_membership_plans');

        $rows = \FChubMemberships\Support\CustomTableDatabase::getResults(\FChubMemberships\Support\CustomTableDatabase::prepare(
            "SELECT g.plan_id, p.title AS plan_title, COUNT(DISTINCT g.user_id) AS count
             FROM {$this->grantsTable} g
             LEFT JOIN {$plansTable} p ON g.plan_id = p.id
             WHERE g.status = 'active'
               AND g.plan_id IS NOT NULL
               AND (g.starts_at IS NULL OR g.starts_at <= %s)
               AND (g.expires_at IS NULL OR g.expires_at > %s)
             GROUP BY g.plan_id, p.title
             ORDER BY count DESC",
            $now,
            $now
        ), ARRAY_A);

        return array_map(function ($row) {
            return [
                'plan_id'    => (int) $row['plan_id'],
                'plan_title' => $row['plan_title'] ?? __('(Deleted Plan)', 'fchub-memberships'),
                'count'      => (int) $row['count'],
            ];
        }, $rows ?: []);
    }

    /**
     * Aggregate daily stats. Called by daily cron.
     * Inserts/updates rows in wp_fchub_membership_stats_daily.
     */
    public function aggregateDaily(): void
    {
        global $wpdb;

        $today = gmdate('Y-m-d');
        $now = current_time('mysql');
        $dayStart = $today . ' 00:00:00';
        $dayEnd = $today . ' 23:59:59';

        $plans = $this->planRepo->all();

        // Aggregate per plan
        foreach ($plans as $plan) {
            $planId = $plan['id'];

            $activeCount = $this->memberQuery->countActiveMembers($planId);
            $newCount = $this->memberQuery->countNewMembers($dayStart, $dayEnd, $planId);
            $churnedCount = $this->memberQuery->countChurnedMembers($dayStart, $dayEnd, $planId);

            // Get revenue from orders linked to this plan's grants today
            $revenue = $this->getDailyRevenue($planId, $dayStart, $dayEnd);

            $existing = \FChubMemberships\Support\CustomTableDatabase::getVar(\FChubMemberships\Support\CustomTableDatabase::prepare(
                "SELECT id FROM {$this->statsTable} WHERE stat_date = %s AND plan_id = %d",
                $today,
                $planId
            ));

            if ($existing) {
                \FChubMemberships\Support\CustomTableDatabase::update(
                    $this->statsTable,
                    [
                        'active_count'  => $activeCount,
                        'new_count'     => $newCount,
                        'churned_count' => $churnedCount,
                        'revenue'       => $revenue,
                    ],
                    ['id' => (int) $existing]
                );
            } else {
                \FChubMemberships\Support\CustomTableDatabase::insert($this->statsTable, [
                    'stat_date'     => $today,
                    'plan_id'       => $planId,
                    'active_count'  => $activeCount,
                    'new_count'     => $newCount,
                    'churned_count' => $churnedCount,
                    'revenue'       => $revenue,
                ]);
            }
        }

        // Aggregate totals (plan_id = 0)
        $totalActive = $this->memberQuery->countActiveMembers();
        $totalNew = $this->memberQuery->countNewMembers($dayStart, $dayEnd);
        $totalChurned = $this->memberQuery->countChurnedMembers($dayStart, $dayEnd);
        $totalRevenue = $this->getDailyRevenue(null, $dayStart, $dayEnd);

        $existing = \FChubMemberships\Support\CustomTableDatabase::getVar(\FChubMemberships\Support\CustomTableDatabase::prepare(
            "SELECT id FROM {$this->statsTable} WHERE stat_date = %s AND plan_id = 0",
            $today
        ));

        if ($existing) {
            \FChubMemberships\Support\CustomTableDatabase::update(
                $this->statsTable,
                [
                    'active_count'  => $totalActive,
                    'new_count'     => $totalNew,
                    'churned_count' => $totalChurned,
                    'revenue'       => $totalRevenue,
                ],
                ['id' => (int) $existing]
            );
        } else {
            \FChubMemberships\Support\CustomTableDatabase::insert($this->statsTable, [
                'stat_date'     => $today,
                'plan_id'       => 0,
                'active_count'  => $totalActive,
                'new_count'     => $totalNew,
                'churned_count' => $totalChurned,
                'revenue'       => $totalRevenue,
            ]);
        }
    }

    /**
     * Get daily revenue for a plan from FluentCart orders.
     */
    private function getDailyRevenue(?int $planId, string $from, string $to): int
    {
        global $wpdb;

        $ordersTable = \FChubMemberships\Support\CustomTableDatabase::identifier($wpdb->prefix . 'fct_orders');

        if ($planId !== null) {
            $revenue = \FChubMemberships\Support\CustomTableDatabase::getVar(\FChubMemberships\Support\CustomTableDatabase::prepare(
                "SELECT COALESCE(SUM(o.total_amount), 0)
                 FROM (
                    SELECT DISTINCT g.source_id
                    FROM {$this->grantsTable} g
                    WHERE g.plan_id = %d
                      AND g.source_type = 'order'
                      AND g.created_at >= %s
                      AND g.created_at <= %s
                 ) distinct_orders
                 JOIN {$ordersTable} o ON distinct_orders.source_id = o.id",
                $planId,
                $from,
                $to
            ));
        } else {
            $revenue = \FChubMemberships\Support\CustomTableDatabase::getVar(\FChubMemberships\Support\CustomTableDatabase::prepare(
                "SELECT COALESCE(SUM(o.total_amount), 0)
                 FROM (
                    SELECT DISTINCT g.source_id
                    FROM {$this->grantsTable} g
                    WHERE g.source_type = 'order'
                      AND g.created_at >= %s
                      AND g.created_at <= %s
                 ) distinct_orders
                 JOIN {$ordersTable} o ON distinct_orders.source_id = o.id",
                $from,
                $to
            ));
        }

        return (int) $revenue;
    }

    /**
     * Parse a period string like '12m', '6m', '30d' into from/to dates.
     */
    private function parsePeriod(string $period): array
    {
        $to = gmdate('Y-m-d');
        $amount = (int) substr($period, 0, -1);
        $unit = substr($period, -1);

        if ($unit === 'm') {
            $from = gmdate('Y-m-d', strtotime("-{$amount} months"));
        } else {
            $from = gmdate('Y-m-d', strtotime("-{$amount} days"));
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * @return array{from_date: string, to_date: string, from_datetime: string, to_datetime: string}
     */
    private function resolveRange(string $period, ?string $from, ?string $to): array
    {
        if ($from !== null && $to !== null && $from !== '' && $to !== '') {
            return [
                'from_date' => gmdate('Y-m-d', strtotime($from)),
                'to_date' => gmdate('Y-m-d', strtotime($to)),
                'from_datetime' => gmdate('Y-m-d 00:00:00', strtotime($from)),
                'to_datetime' => gmdate('Y-m-d 23:59:59', strtotime($to)),
            ];
        }

        $range = $this->parsePeriod($period);

        return [
            'from_date' => $range['from'],
            'to_date' => $range['to'],
            'from_datetime' => $range['from'] . ' 00:00:00',
            'to_datetime' => $range['to'] . ' 23:59:59',
        ];
    }
}
