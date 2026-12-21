<?php

namespace Mdash\Access\Roles;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

/**
 * ACCOUNTING / RECEIVABLE Access Backend (extracted from api/access/receivable/*)
 * Handles AR dashboard metrics, collections vs sales trajectory, goal persistence,
 * invoice review, and credit memo impact analytics.
 */
class ReceivableAccess
{
    public static function guard(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ACCOUNTING', 'ADMIN'], true);
    }

    public static function getDashboardData(mysqli $conn, string $filterType = 'month', string $monthValue = ''): array
    {
        self::guard();

        $rawFilter = strtolower(trim($filterType));
        $filter = in_array($rawFilter, ['today', 'week', 'month', 'year'], true) ? $rawFilter : 'month';
        $selectedMonth = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($monthValue)) ? trim($monthValue) : date('Y-m');

        $chartLabels = [];
        $contextMax = 0;
        $groupBySql = '';
        $timeOffset = 0;
        $periodKey = '';
        $dateCondition = '';
        $bindTypes = '';
        $bindParams = [];
        $defaultGoal = 1350000;

        $todayEastern = date('Y-m-d');
        $yearEastern = (int)date('Y');
        switch ($filter) {
            case 'today':
                $contextMax = 1;
                $dateCondition = ' AND date = ?';
                $bindTypes = 's';
                $bindParams = [$todayEastern];
                $chartLabels = ['Today'];
                $groupBySql = '1';
                $timeOffset = 1;
                $defaultGoal = 50000;
                $periodKey = $todayEastern;
                break;
            case 'week':
                $contextMax = 7;
                $dateCondition = ' AND YEARWEEK(date, 1) = YEARWEEK(?, 1)';
                $bindTypes = 's';
                $bindParams = [$todayEastern];
                $chartLabels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
                $defaultGoal = 350000;
                $periodKey = date('oW');
                $groupBySql = 'WEEKDAY(date)';
                $timeOffset = 0;
                break;
            case 'year':
                $contextMax = 12;
                $dateCondition = ' AND YEAR(date) = ?';
                $bindTypes = 'i';
                $bindParams = [$yearEastern];
                $chartLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                $defaultGoal = 16200000;
                $periodKey = date('Y');
                $groupBySql = 'MONTH(date)';
                $timeOffset = 1;
                break;
            case 'month':
            default:
                [$selYear, $selMonthNum] = array_map('intval', explode('-', $selectedMonth));
                $contextMax = (int)date('t', strtotime($selectedMonth . '-01'));
                $dateCondition = ' AND YEAR(date) = ? AND MONTH(date) = ?';
                $bindTypes = 'ii';
                $bindParams = [$selYear, $selMonthNum];
                for ($i = 1; $i <= $contextMax; $i++) {
                    $chartLabels[] = "Day {$i}";
                }
                $defaultGoal = 1350000;
                $periodKey = $selectedMonth;
                $groupBySql = 'DAY(date)';
                $timeOffset = 1;
                break;
        }

        $salesGoal = (float)$defaultGoal;
        try {
            $goalRow = Connection::fetchOne(
                $conn,
                'SELECT goal_amount FROM dashboard_goals WHERE period_type = ? AND period_value = ? LIMIT 1',
                'ss',
                [$filter, $periodKey]
            );
            if ($goalRow && isset($goalRow['goal_amount'])) {
                $salesGoal = (float)$goalRow['goal_amount'];
            }
        } catch (\Throwable $e) {
            error_log('Receivable dashboard goal error: ' . $e->getMessage());
        }

        $salesTrend = array_fill(0, $contextMax, 0.0);
        $collectionTrend = array_fill(0, $contextMax, 0.0);
        $groupByClause = ($filter === 'today') ? '' : " GROUP BY {$groupBySql}";
        $validDateClause = " AND date IS NOT NULL AND date >= '1900-01-01'";

        $totalSales = 0.0;
        $salesRows = Connection::fetchAll(
            $conn,
            "SELECT {$groupBySql} AS t, COALESCE(SUM(total_amount), 0) AS total_val
             FROM mgp_maintracker
             WHERE (is_deleted = 0 OR is_deleted IS NULL)
               AND UPPER(COALESCE(payment_status, '')) != 'DECLINE'{$validDateClause}{$dateCondition}{$groupByClause}",
            $bindTypes,
            $bindParams
        );
        foreach ($salesRows as $row) {
            $val = (float)($row['total_val'] ?? 0);
            $totalSales += $val;
            $idx = ($filter === 'today') ? 0 : ((int)$row['t'] - $timeOffset);
            if ($idx >= 0 && $idx < $contextMax) {
                $salesTrend[$idx] = $val;
            }
        }

        $totalCollection = 0.0;
        $collRows = Connection::fetchAll(
            $conn,
            "SELECT {$groupBySql} AS t, COALESCE(SUM(processed_amount), 0) AS total_val
             FROM process_tracker
             WHERE UPPER(COALESCE(status, '')) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE', 'SENT', 'WEBSITE PAID', 'PAYLINK PAID'){$validDateClause}{$dateCondition}{$groupByClause}",
            $bindTypes,
            $bindParams
        );
        foreach ($collRows as $row) {
            $val = (float)($row['total_val'] ?? 0);
            $totalCollection += $val;
            $idx = ($filter === 'today') ? 0 : ((int)$row['t'] - $timeOffset);
            if ($idx >= 0 && $idx < $contextMax) {
                $collectionTrend[$idx] = $val;
            }
        }

        $cmRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(creditmemo_id) AS cm_count, COALESCE(SUM(balance_credit), 0) AS cm_total
             FROM credit_memo
             WHERE 1=1{$validDateClause}{$dateCondition}",
            $bindTypes,
            $bindParams
        );
        $creditMemoCount = (int)($cmRow['cm_count'] ?? 0);
        $creditMemoAmount = (float)($cmRow['cm_total'] ?? 0);

        $pharmacyLabels = [];
        $pharmacyData = [];
        $cmPharmRows = Connection::fetchAll(
            $conn,
            "SELECT COALESCE(NULLIF(TRIM(pharmacy_name), ''), 'Unknown') AS pharm_name,
                    COALESCE(SUM(balance_credit), 0) AS total_cm
             FROM credit_memo
             WHERE 1=1{$validDateClause}{$dateCondition}
             GROUP BY COALESCE(NULLIF(TRIM(pharmacy_name), ''), 'Unknown')
             HAVING COALESCE(SUM(balance_credit), 0) > 0
             ORDER BY total_cm DESC
             LIMIT 5",
            $bindTypes,
            $bindParams
        );
        foreach ($cmPharmRows as $row) {
            $pharmacyLabels[] = (string)$row['pharm_name'];
            $pharmacyData[] = (float)$row['total_cm'];
        }

        $projectedSales = 0.0;
        $contextCurrent = 1;
        if ($filter === 'today') {
            $projectedSales = $totalSales;
        } else {
            $contextCurrent = ($filter === 'month')
                ? (int)date('j')
                : (($filter === 'year') ? (int)date('n') : (int)date('N'));
            if ($totalSales > 0 && $contextCurrent > 0) {
                $projectedSales = ($totalSales / $contextCurrent) * $contextMax;
            }
        }

        return [
            'role'                 => 'ACCOUNTING',
            'filterType'           => $filter,
            'chartLabels'          => $chartLabels,
            'salesTrend'           => $salesTrend,
            'collectionTrend'      => $collectionTrend,
            'pharmacyLabels'       => $pharmacyLabels,
            'pharmacyData'         => $pharmacyData,
            'totalSales'           => $totalSales,
            'salesGoal'            => $salesGoal,
            'totalCollection'      => $totalCollection,
            'creditMemoCount'      => $creditMemoCount,
            'creditMemoAmount'     => $creditMemoAmount,
            'creditMemoPercent'    => $totalSales > 0 ? round(($creditMemoAmount / $totalSales) * 100, 2) : 0,
            'collectionPercent'    => $totalSales > 0 ? round(($totalCollection / $totalSales) * 100, 2) : 0,
            'goalPercent'          => $salesGoal > 0 ? round(($totalSales / $salesGoal) * 100, 2) : 0,
            'projectedSales'       => $projectedSales,
            'predictionStatus'     => ($projectedSales >= $salesGoal) ? 'On Track' : 'At Risk',
            'contextMax'           => $contextMax,
            'contextCurrent'       => $contextCurrent,
        ];
    }

    public static function updateGoal(mysqli $conn, string $filterType, string $monthValue, $rawGoal): bool
    {
        self::guard();
        $filter = in_array(strtolower(trim($filterType)), ['today', 'week', 'month', 'year'], true)
            ? strtolower(trim($filterType))
            : 'month';
        $cleanGoal = str_replace([',', '$', '₱', ' '], '', (string)$rawGoal);
        if ($cleanGoal === '' || !is_numeric($cleanGoal) || (float)$cleanGoal < 0) {
            throw new \InvalidArgumentException('Invalid goal amount.');
        }
        $goalAmount = (float)$cleanGoal;
        $ym = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($monthValue)) ? trim($monthValue) : date('Y-m');

        switch ($filter) {
            case 'today':
                $periodValue = date('Y-m-d');
                break;
            case 'week':
                $periodValue = date('oW');
                break;
            case 'year':
                $periodValue = date('Y');
                break;
            case 'month':
            default:
                $periodValue = $ym;
                break;
        }

        Connection::ensureDashboardGoalsTable($conn);

        Connection::execute(
            $conn,
            'INSERT INTO dashboard_goals (period_type, period_value, goal_amount)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE goal_amount = VALUES(goal_amount)',
            'ssd',
            [$filter, $periodValue, $goalAmount]
        );
        return true;
    }
}
