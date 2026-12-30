<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP Unified Authenticated File Streaming Service
 * Replaces duplicated download_document.php, download_invoice.php, download_sales_order.php,
 * and agingServeSafeDirectoryFile logic while preserving exact path-traversal protections.
 */
class FileStreamService
{
    public static function serveDirectoryFile(
        string $baseSubdir,
        string $rawFile,
        string $mode,
        string $notFoundMsg
    ): void {
        $cleanRaw = str_replace('\\', '/', $rawFile);
        $fileName = basename($cleanRaw);
        $cleanMode = ($mode === 'download') ? 'download' : 'preview';

        if (
            $fileName === '' ||
            $fileName === '.' ||
            $fileName === '..' ||
            strpos($rawFile, '..') !== false ||
            strpos($fileName, "\0") !== false
        ) {
            http_response_code(400);
            exit('Invalid file requested.');
        }

        $cleanSub = trim(str_replace('\\', '/', $baseSubdir), '/');
        $storageMap = [
            'invoices'                 => ['invoices', ['uploads/invoices', 'uploads', 'invoices']],
            'uploads/credit_memos'     => ['credit_memos', ['uploads/credit_memos', 'credit_memos']],
            'uploads/incident_reports' => ['incident_reports', ['uploads/incident_reports', 'incident_reports']],
        ];
        [$primarySubDir, $legacyDirs] = $storageMap[$cleanSub] ?? [$cleanSub, [$cleanSub]];
        $resolvedPath = mdash_resolve_storage_file($primarySubDir, $fileName, $legacyDirs);

        if ($resolvedPath === null) {
            http_response_code(404);
            exit($notFoundMsg);
        }

        mdash_stream_safe_file($resolvedPath, basename($resolvedPath), $cleanMode !== 'download');
    }

    public static function streamProtectedDocument(
        ?mysqli $conn,
        string $type,
        int $id,
        string $file,
        bool $inline
    ): void {
        $downloadName = null;
        if ($type === 'credit_memo' || $type === 'incident_report') {
            if (!$conn instanceof mysqli) {
                throw new \RuntimeException('Database connection unavailable.', 500);
            }
            if ($id <= 0) {
                http_response_code(400);
                exit('Invalid document ID.');
            }

            $col = ($type === 'credit_memo') ? 'creditfile' : 'IRfile';
            $row = Connection::fetchOne(
                $conn,
                "SELECT cm.{$col} AS fname,
                        COALESCE(NULLIF(TRIM(c.customer_name), ''), cm.pharmacy_name, '') AS pharmacy_name,
                        COALESCE(cm.credit_no, '') AS credit_no
                 FROM credit_memo cm
                 LEFT JOIN customer c ON cm.customer_id = c.customer_id
                 WHERE cm.creditmemo_id = ? LIMIT 1",
                'i',
                [$id]
            );
            if (!$row || empty($row['fname'])) {
                http_response_code(404);
                exit('Document not found.');
            }

            $fileName = basename(str_replace('\\', '/', (string)$row['fname']));
            $safePharm = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)($row['pharmacy_name'] ?? '')), '_');
            $safeCredit = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)($row['credit_no'] ?? '')), '_');
            $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) ?: 'pdf';
            $kindPrefix = ($type === 'credit_memo') ? 'CM' : 'IR';
            if ($safePharm !== '' && $safeCredit !== '') {
                $codePart = preg_match('/^' . $kindPrefix . '[-_]?/i', $safeCredit) ? $safeCredit : ($kindPrefix . '_' . $safeCredit);
                $downloadName = substr($safePharm, 0, 60) . '_' . $codePart . '.' . $ext;
            } elseif ($safeCredit !== '') {
                $downloadName = $kindPrefix . '_' . $safeCredit . '.' . $ext;
            }
            $primarySubDir = ($type === 'credit_memo') ? 'credit_memos' : 'incident_reports';
            $legacyDirs = ($type === 'credit_memo')
                ? ['uploads/credit_memos', 'credit_memos']
                : ['uploads/incident_reports', 'incident_reports'];
        } elseif ($type === 'training' || $type === 'junk') {
            if ($file === '') {
                http_response_code(400);
                exit('Invalid filename.');
            }
            $fileName = basename(str_replace('\\', '/', $file));
            if ($fileName === '.htaccess' || strpos($fileName, '.') === 0) {
                http_response_code(403);
                exit('Access denied.');
            }
            $primarySubDir = $type === 'training' ? 'training' : 'files';
            $legacyDirs = $type === 'training'
                ? ['uploads/training', 'training', 'img', 'uploads/img']
                : ['files', 'uploads/files'];
        } else {
            http_response_code(400);
            exit('Unsupported document type.');
        }

        $safePath = mdash_resolve_storage_file($primarySubDir, $fileName, $legacyDirs);
        if ($safePath === null) {
            http_response_code(404);
            exit('File not found on server.');
        }

        mdash_stream_safe_file($safePath, $downloadName ?: basename($safePath), $inline);
    }

    private static function lookupInvoiceFileName(
        mysqli $conn,
        int $invoiceId,
        string $invoiceNo,
        string $fileParam
    ): ?string {
        if ($invoiceId > 0) {
            $invoiceData = Connection::fetchOne(
                $conn,
                'SELECT invoice_file FROM invoice WHERE invoice_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                'i',
                [$invoiceId]
            );
        } elseif ($invoiceNo !== '') {
            $invoiceData = Connection::fetchOne(
                $conn,
                'SELECT invoice_file FROM invoice WHERE invoice_no = ? AND (is_deleted = 0 OR is_deleted IS NULL) ORDER BY invoice_id DESC LIMIT 1',
                's',
                [$invoiceNo]
            );
        } else {
            $cleanFileParam = basename(str_replace('\\', '/', $fileParam));
            if ($cleanFileParam === '' || $cleanFileParam === '.' || $cleanFileParam === '..') {
                return null;
            }
            $invoiceData = Connection::fetchOne(
                $conn,
                "SELECT invoice_file FROM invoice WHERE (invoice_file = ? OR SUBSTRING_INDEX(REPLACE(invoice_file, '\\\\', '/'), '/', -1) = ?) AND (is_deleted = 0 OR is_deleted IS NULL) ORDER BY invoice_id DESC LIMIT 1",
                'ss',
                [$cleanFileParam, $cleanFileParam]
            );
        }

        if (!$invoiceData || empty($invoiceData['invoice_file'])) {
            return null;
        }

        $fileName = basename(str_replace('\\', '/', (string)$invoiceData['invoice_file']));
        return $fileName !== '' ? $fileName : null;
    }

    /**
     * Resolve the safe on-disk path for a legacy uploaded invoice file, or null if absent.
     */
    public static function resolveInvoiceFilePath(
        mysqli $conn,
        int $invoiceId,
        string $invoiceNo = '',
        string $fileParam = ''
    ): ?string {
        if ($invoiceId <= 0 && $invoiceNo === '' && $fileParam === '') {
            return null;
        }
        if (strlen($invoiceNo) > 100 || strlen($fileParam) > 255) {
            return null;
        }

        $fileName = self::lookupInvoiceFileName($conn, $invoiceId, $invoiceNo, $fileParam);
        if ($fileName === null) {
            return null;
        }

        return mdash_resolve_storage_file('invoices', $fileName, ['uploads/invoices', 'uploads', 'invoices']);
    }

    public static function streamInvoice(
        mysqli $conn,
        int $invoiceId,
        string $invoiceNo,
        string $fileParam,
        bool $inline
    ): void {
        if ($invoiceId <= 0 && $invoiceNo === '' && $fileParam === '') {
            http_response_code(400);
            exit('Invalid invoice reference provided.');
        }
        if (strlen($invoiceNo) > 100 || strlen($fileParam) > 255) {
            http_response_code(400);
            exit('Invalid invoice parameter length.');
        }

        $fileName = self::lookupInvoiceFileName($conn, $invoiceId, $invoiceNo, $fileParam);
        if ($fileName === null) {
            http_response_code(404);
            exit('Invoice not found.');
        }

        $filePath = mdash_resolve_storage_file('invoices', $fileName, ['uploads/invoices', 'uploads', 'invoices']);
        if ($filePath === null) {
            http_response_code(404);
            exit('Invoice file not found on server.');
        }

        mdash_stream_safe_file($filePath, $fileName, $inline);
    }

    public static function streamSalesOrder(mysqli $conn, int $orderId, bool $inline): void
    {
        if ($orderId <= 0) {
            http_response_code(400);
            exit('Invalid order ID.');
        }

        $row = Connection::fetchOne(
            $conn,
            'SELECT order_file, order_no FROM sales_order WHERE sales_order = ? AND is_deleted = 0 LIMIT 1',
            'i',
            [$orderId]
        );
        if (!$row) {
            http_response_code(404);
            exit('Sales order not found.');
        }

        $orderFile = basename(str_replace('\\', '/', (string)($row['order_file'] ?? '')));
        $orderNo = (string)($row['order_no'] ?? '');
        $filePath = mdash_resolve_storage_file('sales_orders', $orderFile, ['uploads/sales_orders', 'uploads', 'sales_orders']);
        if ($filePath === null) {
            http_response_code(404);
            exit('File not found on server.');
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $safeOrderNo = (string)preg_replace('/[^a-zA-Z0-9._-]/', '_', $orderNo);
        $downloadName = 'SalesOrder_' . ($safeOrderNo !== '' ? $safeOrderNo : ('order_' . $orderId)) . ($ext !== '' ? '.' . $ext : '');

        mdash_stream_safe_file($filePath, $downloadName, $inline);
    }
}
