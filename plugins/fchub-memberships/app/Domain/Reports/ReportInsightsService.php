<?php

namespace FChubMemberships\Domain\Reports;

use FChubMemberships\Storage\AdminMemberQuery;
use FChubMemberships\Storage\PlanRepository;

defined('ABSPATH') || exit;

final class ReportInsightsService
{
    private AdminMemberQuery $grants;
    private PlanRepository $plans;
    private \wpdb $database;
    private string $grantsTable;
    private string $plansTable;

    public function __construct(?AdminMemberQuery $grants = null, ?PlanRepository $plans = null, ?\wpdb $database = null)
    {
        $this->grants = $grants ?? new AdminMemberQuery();
        $this->plans = $plans ?? new PlanRepository();
        $this->database = $database ?? $GLOBALS['wpdb'];
        $this->grantsTable = \FChubMemberships\Support\CustomTableDatabase::identifierOn($this->database, $this->database->prefix . 'fchub_membership_grants');
        $this->plansTable = \FChubMemberships\Support\CustomTableDatabase::identifierOn($this->database, $this->database->prefix . 'fchub_membership_plans');
    }

    public function expiringSoon(int $days = 7, int $limit = 10): array
    {
        $days = max(1, min(365, $days));
        $limit = max(1, min(100, $limit));
        $items = [];
        $grants = $this->grants->getExpiringSoon($days, $limit);

        if ($grants === []) {
            return [];
        }

        $userIds = array_values(array_unique(array_filter(array_map(
            static fn(array $grant): int => (int) ($grant['user_id'] ?? 0),
            $grants
        ))));
        if ($userIds !== [] && function_exists('cache_users')) {
            cache_users($userIds);
        }

        $planIds = array_values(array_unique(array_filter(array_map(
            static fn(array $grant): int => (int) ($grant['plan_id'] ?? 0),
            $grants
        ))));
        $plansById = [];
        if (count($planIds) === 1) {
            $plan = $this->plans->find($planIds[0]);
            if ($plan !== null) {
                $plansById[$planIds[0]] = $plan;
            }
        } elseif ($planIds !== []) {
            $plansById = $this->plans->findMany($planIds);
        }

        foreach ($grants as $grant) {
            $user = get_userdata($grant['user_id']);
            $planId = !empty($grant['plan_id']) ? (int) $grant['plan_id'] : null;
            $planTitle = $planId !== null && isset($plansById[$planId]) ? $plansById[$planId]['title'] : '';

            $items[] = [
                'id' => $grant['id'],
                'user_id' => $grant['user_id'],
                'user_email' => $user ? $user->user_email : '',
                'user_name' => $user ? $user->display_name : '',
                'plan_id' => $grant['plan_id'] ?? null,
                'plan_title' => $planTitle,
                'expires_at' => $grant['expires_at'],
                'status' => $grant['status'],
            ];
        }

        return $items;
    }

    public function renewalRate(?string $from = null, ?string $to = null): array
    {
        [$fromDate, $toDate] = $this->resolveRange($from, $to);

        $total = (int) \FChubMemberships\Support\CustomTableDatabase::getVarFrom($this->database, \FChubMemberships\Support\CustomTableDatabase::prepareOn($this->database,
            "SELECT COUNT(DISTINCT user_id) FROM {$this->grantsTable}
             WHERE status IN ('active', 'expired', 'revoked')
               AND created_at >= %s
               AND created_at <= %s",
            $fromDate,
            $toDate
        ));
        $renewed = (int) \FChubMemberships\Support\CustomTableDatabase::getVarFrom($this->database, \FChubMemberships\Support\CustomTableDatabase::prepareOn($this->database,
            "SELECT COUNT(DISTINCT user_id) FROM {$this->grantsTable}
             WHERE renewal_count > 0
               AND updated_at >= %s
               AND updated_at <= %s",
            $fromDate,
            $toDate
        ));
        $rate = $total > 0 ? round(($renewed / $total) * 100, 1) : 0;

        $avgRenewalsPerMember = 0.0;
        if ($renewed > 0) {
            $avgRenewalsPerMember = (float) \FChubMemberships\Support\CustomTableDatabase::getVarFrom($this->database,
                \FChubMemberships\Support\CustomTableDatabase::prepareOn($this->database,
            "SELECT AVG(renewal_count) FROM {$this->grantsTable}
                     WHERE renewal_count > 0
                       AND updated_at >= %s
                       AND updated_at <= %s",
                    $fromDate,
                    $toDate
                )
            );
            $avgRenewalsPerMember = round($avgRenewalsPerMember, 1);
        }

        $byPlan = \FChubMemberships\Support\CustomTableDatabase::getResultsFrom($this->database, \FChubMemberships\Support\CustomTableDatabase::prepareOn($this->database,
            "SELECT g.plan_id, p.title AS plan_title, COUNT(DISTINCT g.user_id) AS total_members,
                    SUM(CASE WHEN g.renewal_count > 0 THEN 1 ELSE 0 END) AS renewed_members,
                    AVG(g.renewal_count) AS avg_renewals
             FROM {$this->grantsTable} g
             LEFT JOIN {$this->plansTable} p ON g.plan_id = p.id
             WHERE g.plan_id IS NOT NULL
               AND g.created_at >= %s
               AND g.created_at <= %s
             GROUP BY g.plan_id, p.title",
            $fromDate,
            $toDate
        ),
            ARRAY_A
        );

        $overTime = \FChubMemberships\Support\CustomTableDatabase::getResultsFrom($this->database, \FChubMemberships\Support\CustomTableDatabase::prepareOn($this->database,
            "SELECT DATE_FORMAT(updated_at, '%%Y-%%m') AS month,
                    COUNT(*) AS total_renewals
             FROM {$this->grantsTable}
             WHERE renewal_count > 0
               AND updated_at >= %s
               AND updated_at <= %s
             GROUP BY DATE_FORMAT(updated_at, '%%Y-%%m')
             ORDER BY month ASC",
            $fromDate,
            $toDate
        ),
            ARRAY_A
        );

        return [
            'overall_rate' => $rate,
            'total_members' => $total,
            'renewed_members' => $renewed,
            'avg_renewals_per_member' => $avgRenewalsPerMember,
            'by_plan' => $byPlan,
            'over_time' => $overTime,
        ];
    }

    public function trialConversion(?string $from = null, ?string $to = null): array
    {
        [$fromDate, $toDate] = $this->resolveRange($from, $to);

        $trials = \FChubMemberships\Support\CustomTableDatabase::getResultsFrom($this->database, \FChubMemberships\Support\CustomTableDatabase::prepareOn($this->database,
            "SELECT g.plan_id, p.title AS plan_title,
                    COUNT(*) AS total_trials,
                    SUM(CASE WHEN g.status = 'active' AND (g.trial_ends_at IS NULL OR g.trial_ends_at < NOW()) THEN 1 ELSE 0 END) AS converted,
                    SUM(CASE WHEN g.status IN ('expired', 'revoked') THEN 1 ELSE 0 END) AS dropped
             FROM {$this->grantsTable} g
             LEFT JOIN {$this->plansTable} p ON g.plan_id = p.id
             WHERE g.trial_ends_at IS NOT NULL
               AND g.created_at >= %s
               AND g.created_at <= %s
             GROUP BY g.plan_id, p.title",
            $fromDate,
            $toDate
        ),
            ARRAY_A
        );

        $totalTrials = array_sum(array_column($trials, 'total_trials'));
        $totalConverted = array_sum(array_column($trials, 'converted'));
        $totalDropped = array_sum(array_column($trials, 'dropped'));
        $overallRate = $totalTrials > 0 ? round(($totalConverted / $totalTrials) * 100, 1) : 0;

        return [
            'overall_rate' => $overallRate,
            'total_trials' => $totalTrials,
            'total_converted' => $totalConverted,
            'total_dropped' => $totalDropped,
            'by_plan' => $trials,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveRange(?string $from, ?string $to): array
    {
        if ($from !== null && $to !== null && $from !== '' && $to !== '') {
            return [
                gmdate('Y-m-d 00:00:00', strtotime($from)),
                gmdate('Y-m-d 23:59:59', strtotime($to)),
            ];
        }

        return [
            gmdate('Y-m-d H:i:s', strtotime('-12 months')),
            current_time('mysql'),
        ];
    }
}
