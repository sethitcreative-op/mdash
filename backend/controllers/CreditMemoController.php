<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\CreditMemoService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Credit Memos Controller (/api/credit_memos & legacy shims)
 */
class CreditMemoController extends BaseController
{
    public static function handle(): void
    {
        $action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? 'list')));

        switch ($action) {
            case 'upload':
                self::handleUpload();
                return;
            case 'update':
                self::handleUpdate();
                return;
            case 'upload_ir':
                self::handleUploadIr();
                return;
            case 'delete':
                self::handleDelete();
                return;
            case 'list':
                AuthGuard::requireAuth(true);
                RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                try {
                    $conn = Connection::getConnection();
                    self::jsonSuccess(CreditMemoService::listCreditMemos(
                        $conn,
                        (string)($_GET['q'] ?? ''),
                        (string)($_GET['status'] ?? 'All'),
                        (int)($_GET['customer_id'] ?? 0),
                        (int)($_GET['page'] ?? 1),
                        (int)($_GET['limit'] ?? 100),
                        (int)($_GET['locate_id'] ?? 0),
                        (string)($_GET['locate_code'] ?? '')
                    ));
                } catch (\Throwable $e) {
                    error_log('CreditMemoController list error: ' . $e->getMessage());
                    self::jsonError('Unable to load credit memos.', 500);
                }
                return;
            default:
                AuthGuard::requireAuth(true);
                self::jsonError('Unsupported credit memo action.', 400);
        }
    }

    public static function handleUpload(): void
    {
        self::runPostWithRoles(
            RoleGuard::INVOICE_MANAGERS,
            static fn(\mysqli $conn, array $input): array => CreditMemoService::uploadCreditMemoPdf($conn, $input, $_FILES['credit_memo_pdf'] ?? null),
            'Failed to process credit memo PDF.'
        );
    }

    public static function handleUpdate(): void
    {
        self::runPostWithRoles(
            RoleGuard::INVOICE_MANAGERS,
            static fn(\mysqli $conn, array $input): array => CreditMemoService::updateCreditMemoRow($conn, $input),
            'A server error occurred.'
        );
    }

    public static function handleUploadIr(): void
    {
        self::runPostWithRoles(
            RoleGuard::INVOICE_MANAGERS,
            static fn(\mysqli $conn, array $input): array => CreditMemoService::uploadIncidentReportPdf($conn, (int)($input['creditmemo_id'] ?? 0), $_FILES['incident_report_pdf'] ?? null),
            'A server error occurred during database update.'
        );
    }

    public static function handleDelete(): void
    {
        self::runPostWithRoles(
            RoleGuard::CREDIT_MEMO_DELETERS,
            static fn(\mysqli $conn, array $input): array => CreditMemoService::deleteCreditMemoRow($conn, (int)($input['creditmemo_id'] ?? 0)),
            'A server error occurred.'
        );
    }

    private static function runPostWithRoles(array $allowedRoles, callable $fn, string $fallbackError): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole($allowedRoles, true);
        self::requirePost();
        verify_csrf_token();

        $input = self::readJsonOrPost();
        try {
            $conn = Connection::getConnection();
            self::jsonRaw($fn($conn, $input));
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404, 409], true) ? $code : 500;
            if ($httpCode >= 500) {
                error_log('CreditMemoController error: ' . $e->getMessage());
            }
            self::jsonError($httpCode >= 500 ? $fallbackError : $e->getMessage(), $httpCode);
        } catch (\Throwable $e) {
            error_log('CreditMemoController error: ' . $e->getMessage());
            self::jsonError($fallbackError, 500);
        }
    }
}
