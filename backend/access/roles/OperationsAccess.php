<?php

namespace Mdash\Access\Roles;

use DateTime;
use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * OPERATIONS / EMPLOYEE Access Backend (extracted from api/access/operations/*)
 * Handles Operations KPIs, unupdated delivery status leaderboard, payment/delivery breakdowns,
 * goal updates, and training/SOP material management.
 */
class OperationsAccess
{
    public static function guard(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['EMPLOYEE', 'ADMIN_SALES', 'ADMIN'], true);
    }

    public static function getDashboardData(mysqli $conn, string $filterType = 'month', string $monthValue = ''): array
    {
        self::guard();

        $rawFilter = strtolower(trim($filterType));
        $filter = in_array($rawFilter, ['today', 'week', 'month', 'year'], true) ? $rawFilter : 'month';
        $monthYm = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($monthValue)) ? trim($monthValue) : date('Y-m');

        $today = date('Y-m-d');
        $startDate = $today;
        $endDate = $today;
        if ($filter === 'week') {
            $startDate = date('Y-m-d', strtotime('monday this week'));
        } elseif ($filter === 'month') {
            $startDate = $monthYm . '-01';
            $endDate = date('Y-m-t', strtotime($startDate));
            if ($endDate > $today) {
                $endDate = $today;
            }
            if ($endDate < $startDate) {
                $endDate = $startDate;
            }
        } elseif ($filter === 'year') {
            $startDate = date('Y-01-01');
        }

        $periodStart = new DateTime($startDate);
        $periodEnd = new DateTime($endDate);
        $diffDays = (int)$periodStart->diff($periodEnd)->format('%a') + 1;

        $chartLabels = [];
        $salesTrend = array_fill(0, $diffDays, 0.0);
        $ordersTrend = array_fill(0, $diffDays, 0);
        for ($i = 0; $i < $diffDays; $i++) {
            $d = clone $periodStart;
            $d->modify("+{$i} days");
            $chartLabels[] = $d->format('M j');
        }

        $totalSales = 0.0;
        $salesMap = [];
        $salesRows = Connection::fetchAll(
            $conn,
            "SELECT DATE(m.date) AS dd, COALESCE(SUM(m.total_amount), 0) AS total_val
             FROM mgp_maintracker m
             WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
               AND UPPER(COALESCE(m.payment_status, '')) != 'DECLINE'
               AND m.date IS NOT NULL AND m.date >= '1900-01-01'
               AND m.date >= ? AND m.date <= ?
             GROUP BY DATE(m.date)",
            'ss',
            [$startDate, $endDate]
        );
        foreach ($salesRows as $row) {
            $val = (float)($row['total_val'] ?? 0);
            $salesMap[(string)$row['dd']] = $val;
            $totalSales += $val;
        }

        $orderMap = [];
        $orderRows = Connection::fetchAll(
            $conn,
            "SELECT DATE(m.date) AS dd, COUNT(*) AS cnt
             FROM mgp_maintracker m
             WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
               AND m.date IS NOT NULL
               AND CAST(m.date AS CHAR(10)) != '0000-00-00'
               AND m.date >= ? AND m.date <= ?
             GROUP BY DATE(m.date)",
            'ss',
            [$startDate, $endDate]
        );
        foreach ($orderRows as $row) {
            $orderMap[(string)$row['dd']] = (int)$row['cnt'];
        }

        for ($i = 0; $i < $diffDays; $i++) {
            $d = clone $periodStart;
            $d->modify("+{$i} days");
            $key = $d->format('Y-m-d');
            $salesTrend[$i] = $salesMap[$key] ?? 0.0;
            $ordersTrend[$i] = $orderMap[$key] ?? 0;
        }

        $cntRow = Connection::fetchOne(
            $conn,
            "SELECT
                COUNT(*) AS totalOrders,
                SUM(CASE WHEN UPPER(TRIM(COALESCE(m.payment_status, ''))) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID') THEN 1 ELSE 0 END) AS paidOrders,
                SUM(CASE WHEN UPPER(TRIM(COALESCE(m.payment_status, ''))) = 'DECLINE' THEN 1 ELSE 0 END) AS declinedOrders
             FROM mgp_maintracker m
             WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
               AND m.date IS NOT NULL AND CAST(m.date AS CHAR(10)) != '0000-00-00'
               AND m.date >= ? AND m.date <= ?",
            'ss',
            [$startDate, $endDate]
        ) ?: [];
        $totalOrders = (int)($cntRow['totalOrders'] ?? 0);
        $paidOrders = (int)($cntRow['paidOrders'] ?? 0);
        $declinedOrders = (int)($cntRow['declinedOrders'] ?? 0);
        $pendingOrders = max(0, $totalOrders - $paidOrders - $declinedOrders);

        $unupdatedUsers = [];
        $uRows = Connection::fetchAll(
            $conn,
            "SELECT
                COALESCE(NULLIF(TRIM(u.emp_name COLLATE utf8mb4_unicode_ci), ''), NULLIF(TRIM(m.uploaded_by COLLATE utf8mb4_unicode_ci), ''), 'Unknown') AS user_name,
                COUNT(*) AS cnt
             FROM mgp_maintracker m
             LEFT JOIN user u ON m.uploaded_by COLLATE utf8mb4_unicode_ci = u.emp_user COLLATE utf8mb4_unicode_ci
             WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
               AND m.date IS NOT NULL AND CAST(m.date AS CHAR(10)) != '0000-00-00'
               AND m.date >= ? AND m.date <= ?
               AND (m.delivery_status IS NULL OR TRIM(m.delivery_status) = '')
             GROUP BY COALESCE(NULLIF(TRIM(u.emp_name COLLATE utf8mb4_unicode_ci), ''), NULLIF(TRIM(m.uploaded_by COLLATE utf8mb4_unicode_ci), ''), 'Unknown')
             ORDER BY cnt DESC, user_name ASC
             LIMIT 50",
            'ss',
            [$startDate, $endDate]
        );
        foreach ($uRows as $r) {
            $unupdatedUsers[] = ['user' => (string)$r['user_name'], 'count' => (int)$r['cnt']];
        }

        $paymentLabels = [];
        $paymentData = [];
        foreach (Connection::fetchAll(
            $conn,
            "SELECT CASE
                        WHEN UPPER(TRIM(COALESCE(m.payment_status, ''))) IN ('PAID', 'PAID IN ONE UP') THEN 'PAID'
                        ELSE COALESCE(NULLIF(TRIM(m.payment_status), ''), 'BLANK')
                    END AS label,
                    COUNT(*) AS cnt
             FROM mgp_maintracker m
             WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
               AND m.date IS NOT NULL AND CAST(m.date AS CHAR(10)) != '0000-00-00'
               AND m.date >= ? AND m.date <= ?
             GROUP BY CASE
                        WHEN UPPER(TRIM(COALESCE(m.payment_status, ''))) IN ('PAID', 'PAID IN ONE UP') THEN 'PAID'
                        ELSE COALESCE(NULLIF(TRIM(m.payment_status), ''), 'BLANK')
                    END
             ORDER BY cnt DESC",
            'ss',
            [$startDate, $endDate]
        ) as $r) {
            $paymentLabels[] = (string)$r['label'];
            $paymentData[] = (int)$r['cnt'];
        }

        $deliveryLabels = [];
        $deliveryData = [];
        foreach (Connection::fetchAll(
            $conn,
            "SELECT COALESCE(NULLIF(TRIM(m.delivery_status), ''), 'BLANK') AS label, COUNT(*) AS cnt
             FROM mgp_maintracker m
             WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
               AND m.date IS NOT NULL AND CAST(m.date AS CHAR(10)) != '0000-00-00'
               AND m.date >= ? AND m.date <= ?
             GROUP BY COALESCE(NULLIF(TRIM(m.delivery_status), ''), 'BLANK')
             ORDER BY cnt DESC",
            'ss',
            [$startDate, $endDate]
        ) as $r) {
            $deliveryLabels[] = (string)$r['label'];
            $deliveryData[] = (int)$r['cnt'];
        }

        $salesGoal = 1350000.0;
        $periodKey = ($filter === 'month') ? $monthYm : date('Y-m');
        try {
            if (Connection::tableExists($conn, 'dashboard_goals')) {
                $gRow = Connection::fetchOne(
                    $conn,
                    "SELECT goal_amount FROM dashboard_goals WHERE period_type = 'month' AND period_value = ? LIMIT 1",
                    's',
                    [$periodKey]
                );
                if ($gRow && isset($gRow['goal_amount'])) {
                    $salesGoal = (float)$gRow['goal_amount'];
                }
            }
        } catch (\Throwable $e) {
            error_log('Operations dashboard goal lookup error: ' . $e->getMessage());
        }

        return [
            'role'           => 'EMPLOYEE',
            'totalSales'     => $totalSales,
            'salesGoal'      => $salesGoal,
            'goalPercent'    => $salesGoal > 0 ? round(($totalSales / $salesGoal) * 100, 2) : 0,
            'totalOrders'    => $totalOrders,
            'paidOrders'     => $paidOrders,
            'pendingOrders'  => $pendingOrders,
            'declinedOrders' => $declinedOrders,
            'unupdatedUsers' => $unupdatedUsers,
            'chartLabels'    => $chartLabels,
            'salesTrend'     => $salesTrend,
            'ordersTrend'    => $ordersTrend,
            'paymentLabels'  => $paymentLabels,
            'paymentData'    => $paymentData,
            'deliveryLabels' => $deliveryLabels,
            'deliveryData'   => $deliveryData,
        ];
    }

    public static function updateGoal(mysqli $conn, string $filterType, string $monthValue, $goalAmount): bool
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'ADMIN_SALES'], true);
        return \Mdash\Services\DashboardService::updateGoal($conn, $filterType, $monthValue, $goalAmount);
    }

    public static function listTraining(mysqli $conn): array
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        if (!Connection::tableExists($conn, 'training_uploads')) {
            return [];
        }

        $currentUserId = (int)($_SESSION['user_id'] ?? 0);
        $isAdmin = strtoupper((string)($_SESSION['user_type'] ?? '')) === 'ADMIN';
        $rows = Connection::fetchAll(
            $conn,
            "SELECT t.*, COALESCE(u.emp_name, 'System') AS uploader_name
             FROM training_uploads t
             LEFT JOIN user u ON t.uploaded_by = u.emp_id
             ORDER BY t.uploaded_at DESC"
        );

        return array_map(static function (array $row) use ($currentUserId, $isAdmin): array {
            $fname = basename(str_replace('\\', '/', (string)$row['file_name']));
            $baseUrl = '/table_settings/download_document.php?type=training&file=' . rawurlencode($fname);
            return [
                'id'            => (int)$row['id'],
                'title'         => (string)$row['title'],
                'description'   => (string)($row['description'] ?? ''),
                'file_name'     => $fname,
                'file_url'      => $baseUrl . '&inline=1',
                'download_url'  => $baseUrl,
                'uploader_name' => (string)$row['uploader_name'],
                'uploaded_at'   => (string)($row['uploaded_at'] ?? ''),
                'can_delete'    => $isAdmin || ((int)$row['uploaded_by'] === $currentUserId),
            ];
        }, $rows);
    }

    public static function uploadTraining(mysqli $conn, string $title, string $description, array $file): array
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        $fileCheck = mdash_validate_attachment_upload($file, 10 * 1024 * 1024);
        if (!$fileCheck['ok']) {
            throw new \InvalidArgumentException($fileCheck['error']);
        }

        $dir = mdash_storage_path('training');
        $newFileName = 'trn_' . bin2hex(random_bytes(8)) . '.' . $fileCheck['ext'];
        $targetPath = $dir . DIRECTORY_SEPARATOR . $newFileName;
        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            throw new \RuntimeException('Failed to store uploaded training file.');
        }

        $cleanTitle = trim($title) !== '' ? trim($title) : 'Untitled';
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $stmt = $conn->prepare('INSERT INTO training_uploads (title, description, file_name, uploaded_by) VALUES (?, ?, ?, ?)');
        if (!$stmt) {
            @unlink($targetPath);
            throw new \RuntimeException('Database error saving training record.');
        }
        $stmt->bind_param('sssi', $cleanTitle, $description, $newFileName, $userId);
        if (!$stmt->execute()) {
            $stmt->close();
            @unlink($targetPath);
            throw new \RuntimeException('Database error saving training record.');
        }
        $id = (int)$conn->insert_id;
        $stmt->close();

        return ['id' => $id, 'file_name' => $newFileName];
    }

    public static function deleteTraining(mysqli $conn, int $id): bool
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        if ($id <= 0) {
            throw new \InvalidArgumentException('Invalid training material ID.');
        }

        $row = Connection::fetchOne($conn, 'SELECT * FROM training_uploads WHERE id = ? LIMIT 1', 'i', [$id]);
        if (!$row) {
            throw new \RuntimeException('Training material not found.');
        }

        $currentUserId = (int)($_SESSION['user_id'] ?? 0);
        $isAdmin = strtoupper((string)($_SESSION['user_type'] ?? '')) === 'ADMIN';
        if (!$isAdmin && (int)$row['uploaded_by'] !== $currentUserId) {
            throw new \RuntimeException('Permission denied.');
        }

        Connection::execute($conn, 'DELETE FROM training_uploads WHERE id = ?', 'i', [$id]);
        $quarantinedFiles = [];
        if (!empty($row['file_name'])) {
            $qFile = \Mdash\Services\RecycleBinService::quarantineFile(
                'training',
                ['uploads/training', 'training', 'img', 'uploads/img'],
                (string)$row['file_name'],
                'training_' . $id
            );
            if ($qFile !== null) {
                $quarantinedFiles[] = $qFile;
            }
        }
        \Mdash\Services\RecycleBinService::recordDeletion(
            $conn,
            'training',
            $id,
            trim((string)($row['title'] ?? '')) ?: ("Training #{$id}"),
            [
                'Title'       => $row['title'] ?? '',
                'Description' => $row['description'] ?? '',
                'File'        => $row['file_name'] ?? '',
            ],
            $row,
            '',
            $quarantinedFiles
        );
        return true;
    }
}
