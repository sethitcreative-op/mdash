<?php

namespace Mdash\Access\Roles;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\AuditLogService;
use Mdash\Services\InvoiceSyncService;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * ADMIN Access Backend (extracted from api/access/admin/*)
 * Handles Admin dashboard period analytics, open invoices, junk files vault,
 * user/password management, and admin email ticket replies.
 */
class AdminAccess
{
    public static function guard(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN'], true);
    }

    public static function getDashboardOverview(mysqli $conn, string $requestedMonth = ''): array
    {
        self::guard();
        $calendarMonth = date('Y-m');
        $defaultMonthlyGoal = 1350000.0;

        $activeMonthMap = [];
        $monthQueries = [
            "SELECT YEAR(date) AS y, MONTH(date) AS m FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND UPPER(COALESCE(payment_status, '')) != 'DECLINE' AND date IS NOT NULL AND date >= '1900-01-01' GROUP BY YEAR(date), MONTH(date)",
            "SELECT YEAR(date) AS y, MONTH(date) AS m FROM process_tracker WHERE UPPER(COALESCE(status, '')) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE', 'SENT', 'WEBSITE PAID', 'PAYLINK PAID') AND date IS NOT NULL AND date >= '1900-01-01' GROUP BY YEAR(date), MONTH(date)",
            "SELECT YEAR(date) AS y, MONTH(date) AS m FROM credit_memo WHERE date IS NOT NULL AND date >= '1900-01-01' GROUP BY YEAR(date), MONTH(date)",
        ];
        foreach ($monthQueries as $sqlMonths) {
            try {
                $rows = Connection::fetchAll($conn, $sqlMonths);
                foreach ($rows as $mRow) {
                    $y = (int)($mRow['y'] ?? 0);
                    $m = (int)($mRow['m'] ?? 0);
                    if ($y >= 1900 && $m >= 1 && $m <= 12) {
                        $activeMonthMap[sprintf('%04d-%02d', $y, $m)] = true;
                    }
                }
            } catch (\Throwable $e) {
                error_log('Admin dashboard month list error: ' . $e->getMessage());
            }
        }

        $activeMonths = array_keys($activeMonthMap);
        rsort($activeMonths, SORT_STRING);

        if ($requestedMonth === 'all') {
            $selectedPeriod = 'all';
        } elseif (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requestedMonth)) {
            $selectedPeriod = $requestedMonth;
        } elseif (isset($activeMonthMap[$calendarMonth])) {
            $selectedPeriod = $calendarMonth;
        } elseif (!empty($activeMonths)) {
            $selectedPeriod = $activeMonths[0];
        } else {
            $selectedPeriod = $calendarMonth;
        }

        $isAllTime = ($selectedPeriod === 'all');
        $periodYear = 0;
        $periodMonth = 0;
        if (!$isAllTime) {
            [$yStr, $mStr] = explode('-', $selectedPeriod);
            $periodYear = (int)$yStr;
            $periodMonth = (int)$mStr;
        }

        $totalSales = 0.0;
        $totalCollection = 0.0;
        $salesGoal = $defaultMonthlyGoal;
        $creditMemoCount = 0;
        $creditMemoAmount = 0.0;
        $topCmPharmacies = [];

        $sqlSales = "SELECT COALESCE(SUM(total_amount), 0) AS total_sales FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND UPPER(COALESCE(payment_status, '')) != 'DECLINE' AND date IS NOT NULL AND date >= '1900-01-01'";
        if (!$isAllTime) {
            $sqlSales .= ' AND YEAR(date) = ? AND MONTH(date) = ?';
            $row = Connection::fetchOne($conn, $sqlSales, 'ii', [$periodYear, $periodMonth]);
        } else {
            $row = Connection::fetchOne($conn, $sqlSales);
        }
        $totalSales = (float)($row['total_sales'] ?? 0);

        $sqlColl = "SELECT COALESCE(SUM(processed_amount), 0) AS total_collection FROM process_tracker WHERE UPPER(COALESCE(status, '')) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE', 'SENT', 'WEBSITE PAID', 'PAYLINK PAID') AND date IS NOT NULL AND date >= '1900-01-01'";
        if (!$isAllTime) {
            $sqlColl .= ' AND YEAR(date) = ? AND MONTH(date) = ?';
            $row = Connection::fetchOne($conn, $sqlColl, 'ii', [$periodYear, $periodMonth]);
        } else {
            $row = Connection::fetchOne($conn, $sqlColl);
        }
        $totalCollection = (float)($row['total_collection'] ?? 0);

        try {
            if (Connection::tableExists($conn, 'dashboard_goals')) {
                if ($isAllTime) {
                    $gRow = Connection::fetchOne($conn, "SELECT COALESCE(SUM(goal_amount), 0) AS total_goal FROM dashboard_goals WHERE period_type = 'month'");
                    if ($gRow && (float)($gRow['total_goal'] ?? 0) > 0) {
                        $salesGoal = (float)$gRow['total_goal'];
                    }
                } else {
                    $gRow = Connection::fetchOne($conn, "SELECT goal_amount FROM dashboard_goals WHERE period_type = 'month' AND period_value = ? LIMIT 1", 's', [$selectedPeriod]);
                    if ($gRow && isset($gRow['goal_amount'])) {
                        $salesGoal = (float)$gRow['goal_amount'];
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('Admin dashboard goal lookup error: ' . $e->getMessage());
        }

        $sqlCm = "SELECT COUNT(creditmemo_id) AS cm_count, COALESCE(SUM(balance_credit), 0) AS cm_total FROM credit_memo WHERE date IS NOT NULL AND date >= '1900-01-01'";
        if (!$isAllTime) {
            $sqlCm .= ' AND YEAR(date) = ? AND MONTH(date) = ?';
            $cmRow = Connection::fetchOne($conn, $sqlCm, 'ii', [$periodYear, $periodMonth]);
        } else {
            $cmRow = Connection::fetchOne($conn, $sqlCm);
        }
        $creditMemoCount = (int)($cmRow['cm_count'] ?? 0);
        $creditMemoAmount = (float)($cmRow['cm_total'] ?? 0);

        $sqlCmPharm = "SELECT COALESCE(NULLIF(TRIM(pharmacy_name), ''), 'Unknown') AS pharm_name, COALESCE(SUM(balance_credit), 0) AS total_cm FROM credit_memo WHERE date IS NOT NULL AND date >= '1900-01-01'";
        if (!$isAllTime) {
            $sqlCmPharm .= ' AND YEAR(date) = ? AND MONTH(date) = ?';
        }
        $sqlCmPharm .= " GROUP BY COALESCE(NULLIF(TRIM(pharmacy_name), ''), 'Unknown') HAVING COALESCE(SUM(balance_credit), 0) > 0 ORDER BY total_cm DESC LIMIT 5";
        $pRows = $isAllTime
            ? Connection::fetchAll($conn, $sqlCmPharm)
            : Connection::fetchAll($conn, $sqlCmPharm, 'ii', [$periodYear, $periodMonth]);
        foreach ($pRows as $p) {
            $topCmPharmacies[] = [
                'name'   => (string)$p['pharm_name'],
                'amount' => round((float)$p['total_cm'], 2),
            ];
        }

        return [
            'role'               => 'ADMIN',
            'selected_period'    => $selectedPeriod,
            'active_months'      => $activeMonths,
            'total_sales'        => round($totalSales, 2),
            'total_collection'   => round($totalCollection, 2),
            'uncollected_amount' => round(max(0, $totalSales - $totalCollection), 2),
            'sales_goal'         => round($salesGoal, 2),
            'goal_remaining'     => round(max(0, $salesGoal - $totalSales), 2),
            'goal_percent'       => $salesGoal > 0 ? round(($totalSales / $salesGoal) * 100, 2) : 0,
            'collection_percent' => $totalSales > 0 ? round(($totalCollection / $totalSales) * 100, 2) : 0,
            'credit_memo_count'  => $creditMemoCount,
            'credit_memo_amount' => round($creditMemoAmount, 2),
            'credit_memo_percent'=> $totalSales > 0 ? round(($creditMemoAmount / $totalSales) * 100, 2) : 0,
            'top_cm_pharmacies'  => $topCmPharmacies,
        ];
    }

    public static function getOpenInvoices(mysqli $conn, string $search = '', int $start = 0, int $length = 50): array
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);

        $length = max(1, min(500, $length));
        $start = max(0, $start);
        $accountLike = $search . '%';
        $otherLike = '%' . $search . '%';

        $totalRow = Connection::fetchOne($conn, 'SELECT COUNT(*) AS total FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL)');
        $filtRow = Connection::fetchOne(
            $conn,
            'SELECT COUNT(*) AS total FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND (account_name LIKE ? OR inv_no LIKE ? OR payment_status LIKE ? OR delivery_status LIKE ? OR notes LIKE ?)',
            'sssss',
            [$accountLike, $otherLike, $otherLike, $otherLike, $otherLike]
        );

        $rows = Connection::fetchAll(
            $conn,
            "SELECT m.*, COALESCE(u.emp_name, m.uploaded_by) AS uploaded_by_name
             FROM mgp_maintracker m
             LEFT JOIN user u ON m.uploaded_by COLLATE utf8mb4_unicode_ci = u.emp_user COLLATE utf8mb4_unicode_ci
             WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
               AND (m.account_name LIKE ? OR m.inv_no LIKE ? OR m.payment_status LIKE ? OR m.delivery_status LIKE ? OR m.notes LIKE ?)
             ORDER BY m.date DESC
             LIMIT ?, ?",
            'sssssii',
            [$accountLike, $otherLike, $otherLike, $otherLike, $otherLike, $start, $length]
        );
        foreach ($rows as &$r) {
            if (isset($r['payment_status'])) {
                $r['payment_status'] = InvoiceSyncService::canonicalizePaidAlias((string)$r['payment_status']);
            }
        }
        unset($r);

        return [
            'recordsTotal'    => (int)($totalRow['total'] ?? 0),
            'recordsFiltered' => (int)($filtRow['total'] ?? 0),
            'rows'            => $rows,
        ];
    }

    public static function listJunkFiles(): array
    {
        self::guard();
        $filesDir = mdash_storage_path('files');
        $out = [];
        if (is_dir($filesDir)) {
            $entries = @scandir($filesDir) ?: [];
            foreach ($entries as $file) {
                if ($file === '.' || $file === '..' || strpos($file, '.') === 0) {
                    continue;
                }
                $full = $filesDir . DIRECTORY_SEPARATOR . $file;
                if (!is_file($full)) {
                    continue;
                }
                $baseUrl = '/table_settings/download_document.php?type=junk&file=' . rawurlencode($file);
                $out[] = [
                    'name'         => $file,
                    'size_bytes'   => (int)@filesize($full),
                    'modified_at'  => date('Y-m-d H:i:s', (int)@filemtime($full)),
                    'view_url'     => $baseUrl . '&inline=1',
                    'download_url' => $baseUrl,
                ];
            }
        }
        return $out;
    }

    public static function sendTicketReply(mysqli $conn, array $rawRecipients, string $subject, string $body): array
    {
        self::guard();
        $recipients = [];
        foreach ($rawRecipients as $addr) {
            $clean = trim((string)$addr);
            if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL)) {
                $recipients[$clean] = $clean;
            }
        }
        $recipients = array_values($recipients);
        if (empty($recipients)) {
            throw new \InvalidArgumentException('Please provide at least one valid recipient email.');
        }
        if (trim($subject) === '' || trim($body) === '') {
            throw new \InvalidArgumentException('Subject and message body are required.');
        }

        $safeSubject = str_replace(["\r", "\n"], ' ', mb_substr(trim($subject), 0, 200));
        $emailCfg = mdash_email_config();
        if ($emailCfg['username'] === '' || $emailCfg['password'] === '') {
            throw new \RuntimeException('Email service credentials are not configured in config.ini.');
        }

        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            throw new \RuntimeException('PHPMailer is not installed in backend/vendor.');
        }

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $emailCfg['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $emailCfg['username'];
        $mail->Password = $emailCfg['password'];
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $emailCfg['port'];
        $mail->setFrom($emailCfg['username'], 'MDash Admin Support');
        foreach ($recipients as $to) {
            $mail->addAddress($to);
        }
        $mail->isHTML(true);
        $mail->Subject = $safeSubject;
        $mail->Body = nl2br(htmlspecialchars(trim($body), ENT_QUOTES, 'UTF-8'));
        $mail->send();

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        AuditLogService::writeActivity($conn, "{$actor} sent admin reply '{$safeSubject}' to " . implode(', ', $recipients), 'Ticket');

        return ['recipients' => $recipients, 'subject' => $safeSubject];
    }
}
