<?php

namespace Mdash\Services;

use DateTime;
use Mdash\Access\Roles\ReceivableAccess;
use Mdash\Database\Connection;
use mysqli;

/**
 * Pure-PHP Dashboard Aggregation Service (serves React DashboardPage & role backends)
 */
class DashboardService
{
    public static function getUnifiedDashboard(mysqli $conn, string $filterType = 'month', string $monthValue = '', string $yearValue = '', string $dateValue = ''): array
    {
        $rawFilter = strtolower(trim($filterType));
        $filter = in_array($rawFilter, ['today', 'week', 'month', 'year', 'date'], true) ? $rawFilter : 'month';
        $monthYm = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($monthValue)) ? trim($monthValue) : date('Y-m');
        $currentYearInt = (int)date('Y');
        $yearInt = preg_match('/^\d{4}$/', trim($yearValue)) ? (int)trim($yearValue) : $currentYearInt;
        if ($yearInt < 2000 || $yearInt > ($currentYearInt + 2)) {
            $yearInt = $currentYearInt;
        }
        $yearStr = sprintf('%04d', $yearInt);

        $today = date('Y-m-d');
        $dateYmd = self::sanitizeYmd($dateValue, $today);
        $startDate = $today;
        $endDate = $today;
        $defaultGoal = 1350000.0;
        $periodKey = $monthYm;

        if ($filter === 'today') {
            $defaultGoal = 50000.0;
            $periodKey = $today;
        } elseif ($filter === 'date') {
            $startDate = $dateYmd;
            $endDate = $dateYmd;
            $defaultGoal = 50000.0;
            $periodKey = $dateYmd;
        } elseif ($filter === 'week') {
            $startDate = date('Y-m-d', strtotime('monday this week'));
            $defaultGoal = 350000.0;
            $periodKey = date('oW');
        } elseif ($filter === 'month') {
            $startDate = $monthYm . '-01';
            $endDate = date('Y-m-t', strtotime($startDate));
            if ($endDate > $today) {
                $endDate = $today;
            }
            if ($endDate < $startDate) {
                $endDate = $startDate;
            }
            $defaultGoal = 1350000.0;
            $periodKey = $monthYm;
        } elseif ($filter === 'year') {
            $startDate = $yearStr . '-01-01';
            $endDate = ($yearInt === $currentYearInt) ? $today : ($yearStr . '-12-31');
            $defaultGoal = 16200000.0;
            $periodKey = $yearStr;
        }

        // Build chart buckets
        $chartLabels = [];
        $salesTrend = [];
        $ordersTrend = [];
        $collectionTrend = [];

        if ($filter === 'year') {
            $chartLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $salesTrend = array_fill(0, 12, 0.0);
            $ordersTrend = array_fill(0, 12, 0);
            $collectionTrend = array_fill(0, 12, 0.0);

            foreach (Connection::fetchAll(
                $conn,
                "SELECT MONTH(date) AS m,
                        COALESCE(SUM(CASE WHEN UPPER(COALESCE(payment_status, '')) != 'DECLINE' THEN total_amount ELSE 0 END), 0) AS s_val,
                        COUNT(*) AS o_cnt
                 FROM mgp_maintracker
                 WHERE (is_deleted = 0 OR is_deleted IS NULL)
                   AND date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ?
                 GROUP BY MONTH(date)",
                'ss',
                [$startDate, $endDate]
            ) as $row) {
                $idx = (int)$row['m'] - 1;
                if ($idx >= 0 && $idx < 12) {
                    $salesTrend[$idx] = (float)$row['s_val'];
                    $ordersTrend[$idx] = (int)$row['o_cnt'];
                }
            }

            foreach (Connection::fetchAll(
                $conn,
                "SELECT MONTH(date) AS m, COALESCE(SUM(processed_amount), 0) AS c_val
                 FROM process_tracker
                 WHERE UPPER(COALESCE(status, '')) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE', 'SENT', 'WEBSITE PAID', 'PAYLINK PAID')
                   AND date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ?
                 GROUP BY MONTH(date)",
                'ss',
                [$startDate, $endDate]
            ) as $row) {
                $idx = (int)$row['m'] - 1;
                if ($idx >= 0 && $idx < 12) {
                    $collectionTrend[$idx] = (float)$row['c_val'];
                }
            }
        } else {
            $pStart = new DateTime($startDate);
            $pEnd = new DateTime($endDate);
            $diffDays = max(1, (int)$pStart->diff($pEnd)->format('%a') + 1);

            $salesMap = [];
            $orderMap = [];
            $collMap = [];

            foreach (Connection::fetchAll(
                $conn,
                "SELECT DATE(date) AS dd,
                        COALESCE(SUM(CASE WHEN UPPER(COALESCE(payment_status, '')) != 'DECLINE' THEN total_amount ELSE 0 END), 0) AS s_val,
                        COUNT(*) AS o_cnt
                 FROM mgp_maintracker
                 WHERE (is_deleted = 0 OR is_deleted IS NULL)
                   AND date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ?
                 GROUP BY DATE(date)",
                'ss',
                [$startDate, $endDate]
            ) as $row) {
                $salesMap[(string)$row['dd']] = (float)$row['s_val'];
                $orderMap[(string)$row['dd']] = (int)$row['o_cnt'];
            }

            foreach (Connection::fetchAll(
                $conn,
                "SELECT DATE(date) AS dd, COALESCE(SUM(processed_amount), 0) AS c_val
                 FROM process_tracker
                 WHERE UPPER(COALESCE(status, '')) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE', 'SENT', 'WEBSITE PAID', 'PAYLINK PAID')
                   AND date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ?
                 GROUP BY DATE(date)",
                'ss',
                [$startDate, $endDate]
            ) as $row) {
                $collMap[(string)$row['dd']] = (float)$row['c_val'];
            }

            for ($i = 0; $i < $diffDays; $i++) {
                $d = clone $pStart;
                $d->modify("+{$i} days");
                $ymd = $d->format('Y-m-d');
                $chartLabels[] = $d->format('M j');
                $salesTrend[] = $salesMap[$ymd] ?? 0.0;
                $ordersTrend[] = $orderMap[$ymd] ?? 0;
                $collectionTrend[] = $collMap[$ymd] ?? 0.0;
            }
        }

        $totalSales = array_sum($salesTrend);
        $totalOrders = array_sum($ordersTrend);
        $totalCollection = array_sum($collectionTrend);

        // Sales Goal (period-matched or fallback to month)
        $salesGoal = $defaultGoal;
        try {
            if (Connection::tableExists($conn, 'dashboard_goals')) {
                $gRow = Connection::fetchOne(
                    $conn,
                    'SELECT goal_amount FROM dashboard_goals WHERE period_type = ? AND period_value = ? LIMIT 1',
                    'ss',
                    [$filter, $periodKey]
                );
                if (!$gRow && $filter === 'date' && $dateYmd === $today) {
                    $gRow = Connection::fetchOne(
                        $conn,
                        "SELECT goal_amount FROM dashboard_goals WHERE period_type = 'today' AND period_value = ? LIMIT 1",
                        's',
                        [$today]
                    );
                }
                if (!$gRow && !in_array($filter, ['month', 'year'], true)) {
                    $fallbackYm = ($filter === 'date') ? substr($dateYmd, 0, 7) : $monthYm;
                    $gRow = Connection::fetchOne(
                        $conn,
                        "SELECT goal_amount FROM dashboard_goals WHERE period_type = 'month' AND period_value = ? LIMIT 1",
                        's',
                        [$fallbackYm]
                    );
                }
                if ($gRow && isset($gRow['goal_amount'])) {
                    $salesGoal = (float)$gRow['goal_amount'];
                }
            }
        } catch (\Throwable $e) {
            error_log('Dashboard goal lookup error: ' . $e->getMessage());
        }

        // Credit memos
        $cmRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(creditmemo_id) AS cm_count, COALESCE(SUM(balance_credit), 0) AS cm_total
             FROM credit_memo
             WHERE date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ?",
            'ss',
            [$startDate, $endDate]
        ) ?: [];
        $cmCount = (int)($cmRow['cm_count'] ?? 0);
        $cmAmount = (float)($cmRow['cm_total'] ?? 0);

        $pharmacyCmBreakdown = [];
        foreach (Connection::fetchAll(
            $conn,
            "SELECT COALESCE(NULLIF(TRIM(pharmacy_name), ''), 'Unknown') AS name,
                    COALESCE(SUM(balance_credit), 0) AS amount
             FROM credit_memo
             WHERE date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ?
             GROUP BY COALESCE(NULLIF(TRIM(pharmacy_name), ''), 'Unknown')
             HAVING COALESCE(SUM(balance_credit), 0) > 0
             ORDER BY amount DESC
             LIMIT 5",
            'ss',
            [$startDate, $endDate]
        ) as $row) {
            $pharmacyCmBreakdown[] = [
                'name'   => (string)$row['name'],
                'amount' => round((float)$row['amount'], 2),
            ];
        }

        $topPharmacies = [];
        foreach (Connection::fetchAll(
            $conn,
            "SELECT COALESCE(NULLIF(TRIM(account_name), ''), 'Unknown') AS name,
                    COUNT(*) AS order_count,
                    COALESCE(SUM(CASE WHEN UPPER(COALESCE(payment_status, '')) != 'DECLINE' THEN total_amount ELSE 0 END), 0) AS sales
             FROM mgp_maintracker
             WHERE (is_deleted = 0 OR is_deleted IS NULL)
               AND date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ?
             GROUP BY COALESCE(NULLIF(TRIM(account_name), ''), 'Unknown')
             ORDER BY sales DESC
             LIMIT 8",
            'ss',
            [$startDate, $endDate]
        ) as $row) {
            $topPharmacies[] = [
                'name'        => (string)$row['name'],
                'order_count' => (int)$row['order_count'],
                'sales'       => round((float)$row['sales'], 2),
            ];
        }

        $openInvRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(*) AS cnt FROM mgp_maintracker
             WHERE (is_deleted = 0 OR is_deleted IS NULL)
               AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'DECLINE', 'CANCELLED')"
        );
        $pendingProcRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(*) AS cnt FROM process_tracker
             WHERE (status IS NULL OR TRIM(status) = '' OR LOWER(TRIM(status)) = 'pending')"
        );
        $activeCustRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(*) AS cnt FROM customer
             WHERE (is_deleted = 0 OR is_deleted IS NULL)
               AND UPPER(COALESCE(pharmacy_status, 'ACTIVE')) = 'ACTIVE'"
        );

        $yearMap = [];
        foreach (range(2023, $currentYearInt) as $baseYr) {
            $yearMap[$baseYr] = true;
        }
        $yearMap[$yearInt] = true;
        $yearQueries = [
            "SELECT DISTINCT YEAR(date) AS yr FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND date IS NOT NULL",
            "SELECT DISTINCT YEAR(date) AS yr FROM process_tracker WHERE date IS NOT NULL",
            "SELECT DISTINCT YEAR(date) AS yr FROM credit_memo WHERE date IS NOT NULL",
        ];
        foreach ($yearQueries as $yq) {
            try {
                foreach (Connection::fetchAll($conn, $yq) as $yrRow) {
                    $yNum = (int)($yrRow['yr'] ?? 0);
                    if ($yNum >= 2000 && $yNum <= ($currentYearInt + 2)) {
                        $yearMap[$yNum] = true;
                    }
                }
            } catch (\Throwable $e) {
                // Skip if optional table is unavailable
            }
        }
        $availableYears = array_keys($yearMap);
        rsort($availableYears, SORT_NUMERIC);

        return [
            'filter_type'           => $filter,
            'selected_month'        => $monthYm,
            'selected_year'         => $yearStr,
            'selected_date'         => $dateYmd,
            'available_years'       => $availableYears,
            'start_date'            => $startDate,
            'end_date'              => $endDate,
            'total_sales'           => round($totalSales, 2),
            'total_orders'          => $totalOrders,
            'total_collection'      => round($totalCollection, 2),
            'uncollected_amount'    => round(max(0, $totalSales - $totalCollection), 2),
            'sales_goal'            => round($salesGoal, 2),
            'goal_remaining'        => round(max(0, $salesGoal - $totalSales), 2),
            'goal_percent'          => $salesGoal > 0 ? round(($totalSales / $salesGoal) * 100, 2) : 0,
            'collection_percent'    => $totalSales > 0 ? round(($totalCollection / $totalSales) * 100, 2) : 0,
            'credit_memo_count'     => $cmCount,
            'credit_memo_amount'    => round($cmAmount, 2),
            'credit_memo_percent'   => $totalSales > 0 ? round(($cmAmount / $totalSales) * 100, 2) : 0,
            'pharmacy_cm_breakdown' => $pharmacyCmBreakdown,
            'top_pharmacies'        => $topPharmacies,
            'chart_labels'          => $chartLabels,
            'sales_trend'           => $salesTrend,
            'orders_trend'          => $ordersTrend,
            'collection_trend'      => $collectionTrend,
            'counters'              => [
                'open_invoices'    => (int)($openInvRow['cnt'] ?? 0),
                'pending_process'  => (int)($pendingProcRow['cnt'] ?? 0),
                'active_customers' => (int)($activeCustRow['cnt'] ?? 0),
            ],
        ];
    }

    public static function updateGoal(mysqli $conn, string $filterType, string $monthValue, $goalAmount, string $yearValue = '', string $dateValue = ''): bool
    {
        $clean = str_replace([',', '$', '₱', ' '], '', (string)$goalAmount);
        if ($clean === '' || !is_numeric($clean) || (float)$clean < 0) {
            throw new \InvalidArgumentException('Invalid goal amount.');
        }

        $filter = in_array(strtolower(trim($filterType)), ['today', 'week', 'month', 'year', 'date'], true)
            ? strtolower(trim($filterType))
            : 'month';
        $ym = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($monthValue)) ? trim($monthValue) : date('Y-m');
        $yr = preg_match('/^\d{4}$/', trim($yearValue)) ? trim($yearValue) : date('Y');
        $ymd = self::sanitizeYmd($dateValue, date('Y-m-d'));

        switch ($filter) {
            case 'today':
                $periodValue = date('Y-m-d');
                break;
            case 'date':
                $periodValue = $ymd;
                break;
            case 'week':
                $periodValue = date('oW');
                break;
            case 'year':
                $periodValue = $yr;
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
            [$filter, $periodValue, (float)$clean]
        );
        return true;
    }

    private static function sanitizeYmd(string $raw, string $fallback): string
    {
        $trimmed = trim($raw);
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $trimmed, $m)) {
            if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                return $trimmed;
            }
        }
        return $fallback;
    }
}
