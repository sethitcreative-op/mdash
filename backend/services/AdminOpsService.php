<?php

namespace Mdash\Services;

use Mdash\Access\Roles\AdminAccess;
use Mdash\Access\Roles\OperationsAccess;
use Mdash\Database\Connection;
use mysqli;

/**
 * Pure-PHP Admin & Operations Shared Service
 * Serves /api/admin_ops.php (credit_memos, junk_files, training_list/upload/delete, users_list)
 */
class AdminOpsService
{
    public static function listCreditMemos(mysqli $conn, string $q = '', int $page = 1, int $limit = 25): array
    {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $types = '';
        $params = [];
        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(pharmacy_name LIKE ? OR credit_no LIKE ? OR date LIKE ?)';
            array_push($params, $like, $like, $like);
            $types .= 'sss';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS total FROM credit_memo {$whereSql}", $types, $params);
        $rows = Connection::fetchAll(
            $conn,
            "SELECT creditmemo_id, customer_id, date, pharmacy_name, credit_no, balance_credit, creditfile, IRfile
             FROM credit_memo
             {$whereSql}
             ORDER BY date DESC, creditmemo_id DESC
             LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        foreach ($rows as &$r) {
            $id = (int)$r['creditmemo_id'];
            $hasCm = !empty($r['creditfile']);
            $hasIr = !empty($r['IRfile']);
            $r['cm_view_url'] = $hasCm
                ? '/table_settings/download_document.php?type=credit_memo&id=' . $id . '&inline=1'
                : '';
            $r['cm_download_url'] = $hasCm
                ? '/table_settings/download_document.php?type=credit_memo&id=' . $id
                : '';
            $r['generated_pdf_url'] = '/table_settings/erp_so_pdf.php?type=cm&id=' . $id;
            $r['generated_download_url'] = '/table_settings/erp_so_pdf.php?type=cm&id=' . $id . '&download=1';
            $r['ir_view_url'] = $hasIr
                ? '/table_settings/download_document.php?type=incident_report&id=' . $id . '&inline=1'
                : '';
            $r['ir_download_url'] = $hasIr
                ? '/table_settings/download_document.php?type=incident_report&id=' . $id
                : '';
        }
        unset($r);

        return [
            'rows'  => $rows,
            'total' => (int)($countRow['total'] ?? 0),
        ];
    }

    public static function listUsers(mysqli $conn): array
    {
        PaymentService::ensurePaymentModuleSchema($conn);
        $hasBlocked = Connection::columnExists($conn, 'user', 'is_blocked');
        $hasPayCode = Connection::columnExists($conn, 'user', 'payment_security_code');
        $cols = ['emp_id', 'emp_name', 'emp_user', 'email', 'emp_type', 'photo'];
        if ($hasBlocked) {
            $cols[] = 'is_blocked';
        }
        $cols[] = $hasPayCode
            ? "(CASE WHEN payment_security_code IS NOT NULL AND payment_security_code != '' THEN 1 ELSE 0 END) AS has_payment_code"
            : '0 AS has_payment_code';
        $colSql = implode(', ', $cols);
        $rows = Connection::fetchAll($conn, "SELECT {$colSql} FROM user ORDER BY emp_id ASC");
        foreach ($rows as &$r) {
            $photo = !empty($r['photo']) ? basename((string)$r['photo']) : 'default.png';
            $r['photo_url'] = '/img/userspic/' . rawurlencode($photo);
        }
        unset($r);
        return $rows;
    }

    public static function listJunkFiles(): array
    {
        return AdminAccess::listJunkFiles();
    }

    public static function listTraining(mysqli $conn): array
    {
        return OperationsAccess::listTraining($conn);
    }

    public static function uploadTraining(mysqli $conn, string $title, string $description, array $file): array
    {
        return OperationsAccess::uploadTraining($conn, $title, $description, $file);
    }

    public static function deleteTraining(mysqli $conn, int $id): bool
    {
        return OperationsAccess::deleteTraining($conn, $id);
    }
}
