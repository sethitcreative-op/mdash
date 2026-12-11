<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

/**
 * Pure-PHP Trackers & Order Logs Service
 * Serves main_tracker (all/open/processed), process_tracker, legacy sales_orders, and transactions.
 */
class TrackerService
{
    public static function fetchMainTracker(
        mysqli $conn,
        string $mode = 'all',
        string $q = '',
        string $startDate = '',
        string $endDate = '',
        int $page = 1,
        int $limit = 25
    ): array {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $where = ['(m.is_deleted = 0 OR m.is_deleted IS NULL)'];
        $types = '';
        $params = [];

        if ($mode === 'open') {
            $where[] = "UPPER(TRIM(COALESCE(m.payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'DECLINE', 'CANCELLED')";
        } elseif ($mode === 'processed') {
            $where[] = "UPPER(TRIM(COALESCE(m.payment_status, ''))) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID')";
        }

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(m.account_name LIKE ? OR m.inv_no LIKE ? OR m.payment_status LIKE ? OR m.delivery_status LIKE ? OR m.notes LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
            $types .= 'sssss';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $where[] = 'DATE(m.date) >= ?';
            $params[] = $startDate;
            $types .= 's';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $where[] = 'DATE(m.date) <= ?';
            $params[] = $endDate;
            $types .= 's';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS total FROM mgp_maintracker m {$whereSql}", $types, $params);

        $rows = Connection::fetchAll(
            $conn,
            "SELECT m.*, COALESCE(u.emp_name, m.uploaded_by) AS uploaded_by_name
             FROM mgp_maintracker m
             LEFT JOIN user u ON m.uploaded_by COLLATE utf8mb4_unicode_ci = u.emp_user COLLATE utf8mb4_unicode_ci
             {$whereSql}
             ORDER BY m.date DESC, m.mgptracker_id DESC
             LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        self::attachTrackerInvoiceUrls($conn, $rows);

        return [
            'rows'  => $rows,
            'total' => (int)($countRow['total'] ?? 0),
        ];
    }

    /**
     * Resolve view/download invoice PDF URLs for tracker rows when an uploaded file exists.
     */
    private static function attachTrackerInvoiceUrls(mysqli $conn, array &$rows): void
    {
        if (empty($rows) || !Connection::tableExists($conn, 'invoice')) {
            return;
        }
        $normKey = static function ($invNo): string {
            $clean = strtoupper(trim(ltrim((string)$invNo, "# \t")));
            return preg_replace('/\s+/', '', $clean) ?? '';
        };

        $candidates = [];
        foreach ($rows as $r) {
            $raw = trim((string)($r['inv_no'] ?? ''));
            $norm = $normKey($raw);
            if ($raw !== '') {
                $candidates[$raw] = true;
            }
            if ($norm !== '') {
                $candidates[$norm] = true;
                $candidates['#' . $norm] = true;
            }
        }
        if (empty($candidates)) {
            return;
        }

        $list = array_keys($candidates);
        $placeholders = implode(', ', array_fill(0, count($list), '?'));
        $types = str_repeat('s', count($list));
        $invRows = Connection::fetchAll(
            $conn,
            "SELECT invoice_id, customerID, invoice_no, invoice_file
             FROM invoice
             WHERE is_deleted = 0 AND invoice_file IS NOT NULL AND TRIM(invoice_file) != '' AND invoice_no IN ({$placeholders})
             ORDER BY invoice_id DESC",
            $types,
            $list
        );

        $byCustAndNo = [];
        $byNo = [];
        foreach ($invRows as $ir) {
            $k = $normKey($ir['invoice_no'] ?? '');
            if ($k === '') {
                continue;
            }
            $ck = (int)($ir['customerID'] ?? 0) . '|' . $k;
            if (!isset($byCustAndNo[$ck])) {
                $byCustAndNo[$ck] = (int)$ir['invoice_id'];
            }
            if (!isset($byNo[$k])) {
                $byNo[$k] = (int)$ir['invoice_id'];
            }
        }

        foreach ($rows as &$r) {
            $k = $normKey($r['inv_no'] ?? '');
            $ck = (int)($r['customerID'] ?? 0) . '|' . $k;
            $invId = $byCustAndNo[$ck] ?? ($byNo[$k] ?? 0);
            if ($invId > 0) {
                $base = '/table_settings/download_invoice.php?invoice_id=' . $invId;
                $r['invoice_view_url'] = $base . '&inline=1';
                $r['invoice_download_url'] = $base;
            } else {
                $r['invoice_view_url'] = '';
                $r['invoice_download_url'] = '';
            }
        }
        unset($r);
    }

    public static function fetchProcessTracker(
        mysqli $conn,
        string $filterStatus = 'all',
        string $q = '',
        string $startDate = '',
        string $endDate = '',
        int $page = 1,
        int $limit = 25
    ): array {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $types = '';
        $params = [];

        if ($filterStatus === 'pending') {
            $where[] = "(status IS NULL OR TRIM(status) = '' OR LOWER(TRIM(status)) = 'pending')";
        } elseif ($filterStatus === 'processed') {
            $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('COMPLETED', 'CANCELLED', 'PAID', 'PAID IN ONE UP', 'DECLINED', 'WEBSITE', 'TO PROCESS', 'PAST DUE', 'WEBSITE ORDER', 'WEBSITE PAID', 'PAYLINK', 'PAYLINK PAID', 'SENT')";
        }

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(pharmacy_name LIKE ? OR inv_number LIKE ? OR ccdigit LIKE ? OR trans_number LIKE ? OR status LIKE ? OR notes LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like);
            $types .= 'ssssss';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $where[] = 'DATE(date) >= ?';
            $params[] = $startDate;
            $types .= 's';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $where[] = 'DATE(date) <= ?';
            $params[] = $endDate;
            $types .= 's';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS total FROM process_tracker {$whereSql}", $types, $params);
        $rows = Connection::fetchAll(
            $conn,
            "SELECT * FROM process_tracker {$whereSql} ORDER BY date DESC, proc_trackerid DESC LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        return [
            'rows'  => $rows,
            'total' => (int)($countRow['total'] ?? 0),
        ];
    }

    public static function fetchLegacySalesOrders(
        mysqli $conn,
        string $q = '',
        string $startDate = '',
        string $endDate = '',
        int $page = 1,
        int $limit = 25
    ): array {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $where = ['(so.is_deleted = 0 OR so.is_deleted IS NULL)'];
        $types = '';
        $params = [];

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(so.order_no LIKE ? OR c.customer_name LIKE ? OR so.notes LIKE ? OR so.payment_status LIKE ? OR so.delivery_status LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
            $types .= 'sssss';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $where[] = 'DATE(so.sales_date) >= ?';
            $params[] = $startDate;
            $types .= 's';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $where[] = 'DATE(so.sales_date) <= ?';
            $params[] = $endDate;
            $types .= 's';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(*) AS total FROM sales_order so LEFT JOIN customer c ON so.customerID = c.customer_id {$whereSql}",
            $types,
            $params
        );

        $rows = Connection::fetchAll(
            $conn,
            "SELECT so.*, COALESCE(c.customer_name, 'Unknown') AS account_name
             FROM sales_order so
             LEFT JOIN customer c ON so.customerID = c.customer_id
             {$whereSql}
             ORDER BY so.sales_date DESC, so.sales_order DESC
             LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        foreach ($rows as &$r) {
            $hasFile = trim((string)($r['order_file'] ?? '')) !== '';
            $soId = (int)$r['sales_order'];
            $r['view_url'] = $hasFile ? '/table_settings/download_sales_order.php?id=' . $soId . '&inline=1' : '';
            $r['download_url'] = $hasFile ? '/table_settings/download_sales_order.php?id=' . $soId : '';
        }
        unset($r);

        return [
            'rows'  => $rows,
            'total' => (int)($countRow['total'] ?? 0),
        ];
    }

    public static function fetchTransactions(
        mysqli $conn,
        string $q = '',
        string $startDate = '',
        string $endDate = '',
        int $page = 1,
        int $limit = 25
    ): array {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $types = '';
        $params = [];

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(t.trans_no LIKE ? OR t.trans_invoice LIKE ? OR c.customer_name LIKE ? OR t.customer_name LIKE ? OR t.trans_status LIKE ? OR t.card_used LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like);
            $types .= 'ssssss';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $where[] = 'DATE(t.trans_date) >= ?';
            $params[] = $startDate;
            $types .= 's';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $where[] = 'DATE(t.trans_date) <= ?';
            $params[] = $endDate;
            $types .= 's';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(*) AS total FROM `transaction` t LEFT JOIN customer c ON t.customer_id = c.customer_id {$whereSql}",
            $types,
            $params
        );

        $rows = Connection::fetchAll(
            $conn,
            "SELECT t.*, c.customer_name AS pharmacy_name
             FROM `transaction` t
             LEFT JOIN customer c ON t.customer_id = c.customer_id
             {$whereSql}
             ORDER BY t.trans_date DESC, t.trans_id DESC
             LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        return [
            'rows'  => $rows,
            'total' => (int)($countRow['total'] ?? 0),
        ];
    }
}
