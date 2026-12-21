<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\FileStreamService;

/**
 * Pure-PHP File Streaming Controller (/api/files & download_* shims)
 */
class FileStreamController extends BaseController
{
    public static function handle(): void
    {
        $kind = strtolower(trim((string)($_GET['kind'] ?? 'document')));
        switch ($kind) {
            case 'document':
                self::handleDocument();
                return;
            case 'invoice':
                self::handleInvoice();
                return;
            case 'sales_order':
                self::handleSalesOrder();
                return;
            default:
                AuthGuard::requireAuth(true);
                self::jsonError('Unsupported file stream kind.', 400);
        }
    }

    public static function handleDocument(): void
    {
        AuthGuard::requireAuth(false);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, false);

        $type = strtolower(trim((string)($_GET['type'] ?? '')));
        $id = (int)($_GET['id'] ?? 0);
        $file = trim((string)($_GET['file'] ?? ''));
        $inline = isset($_GET['inline']) && $_GET['inline'] === '1';

        if ($type === 'junk') {
            RoleGuard::requireRole(['ADMIN'], false);
        } elseif ($type === 'credit_memo' || $type === 'incident_report') {
            RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, false);
        }

        try {
            $conn = ($type === 'credit_memo' || $type === 'incident_report')
                ? Connection::getConnection()
                : null;
            FileStreamService::streamProtectedDocument($conn, $type, $id, $file, $inline);
            exit;
        } catch (\Throwable $e) {
            error_log('FileStreamController::handleDocument error: ' . $e->getMessage());
            http_response_code(500);
            exit('Failed to stream document.');
        }
    }

    public static function handleInvoice(): void
    {
        AuthGuard::requireAuth(false);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, false);

        $invoiceId = (int)($_GET['invoice_id'] ?? 0);
        $invoiceNo = trim((string)($_GET['id'] ?? ''));
        $fileParam = trim((string)($_GET['file'] ?? ''));
        $inline = isset($_GET['inline']) && $_GET['inline'] === '1';

        try {
            $conn = Connection::getConnection();
            FileStreamService::streamInvoice($conn, $invoiceId, $invoiceNo, $fileParam, $inline);
            exit;
        } catch (\Throwable $e) {
            error_log('FileStreamController::handleInvoice error: ' . $e->getMessage());
            http_response_code(500);
            exit('Failed to download invoice.');
        }
    }

    public static function handleSalesOrder(): void
    {
        AuthGuard::requireAuth(false);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, false);

        $orderId = (int)($_GET['id'] ?? 0);
        $inline = isset($_GET['inline']) && $_GET['inline'] === '1';

        try {
            $conn = Connection::getConnection();
            FileStreamService::streamSalesOrder($conn, $orderId, $inline);
            exit;
        } catch (\Throwable $e) {
            error_log('FileStreamController::handleSalesOrder error: ' . $e->getMessage());
            http_response_code(500);
            exit('Failed to download sales order.');
        }
    }
}
