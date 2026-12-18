<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\AdminOpsService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Admin & Operations Controller (/api/admin_ops.php)
 */
class AdminOpsController extends BaseController
{
    public static function handle(): void
    {
        AuthGuard::requireAuth(true);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
        $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? '')));

        try {
            $conn = Connection::getConnection();

            switch ($action) {
                case 'credit_memos':
                    RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);
                    $q = (string)($_GET['q'] ?? '');
                    $status = (string)($_GET['status'] ?? 'All');
                    $customerId = (int)($_GET['customer_id'] ?? 0);
                    $page = (int)($_GET['page'] ?? 1);
                    $limit = (int)($_GET['limit'] ?? 25);
                    self::jsonSuccess(AdminOpsService::listCreditMemos($conn, $q, $page, $limit, $status, $customerId));

                case 'junk_files':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::jsonSuccess(AdminOpsService::listJunkFiles());

                case 'training_list':
                    RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);
                    self::jsonSuccess(AdminOpsService::listTraining($conn));

                case 'training_upload':
                    RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);
                    self::requirePost();
                    verify_csrf_token();
                    if (!isset($_FILES['file'])) {
                        self::jsonError('Please attach an image or PDF file.', 400);
                    }
                    $res = AdminOpsService::uploadTraining(
                        $conn,
                        (string)($input['title'] ?? ''),
                        (string)($input['description'] ?? ''),
                        $_FILES['file']
                    );
                    self::jsonSuccess($res, 'Training material uploaded.');

                case 'training_delete':
                    RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);
                    self::requirePost();
                    verify_csrf_token();
                    $id = (int)($input['id'] ?? 0);
                    AdminOpsService::deleteTraining($conn, $id);
                    self::jsonSuccess(null, 'Training material deleted.');

                case 'users_list':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::jsonSuccess(AdminOpsService::listUsers($conn));

                case 'request_vault_code_otp':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::requirePost();
                    verify_csrf_token();
                    $empId = (int)($input['emp_id'] ?? 0);
                    $res = AdminOpsService::requestVaultCodeOtp($conn, $empId);
                    self::jsonSuccess($res, 'OTP sent to registered email.');

                case 'change_vault_code':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::requirePost();
                    verify_csrf_token();
                    $empId = (int)($input['emp_id'] ?? 0);
                    $otp = (string)($input['otp_code'] ?? '');
                    $newCode = (string)($input['new_code'] ?? '');
                    $res = AdminOpsService::changeVaultCodeWithOtp($conn, $empId, $otp, $newCode);
                    self::jsonSuccess($res, 'Vault code updated successfully.');

                default:
                    self::jsonError('Unsupported admin_ops action.', 400);
            }
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\Throwable $e) {
            error_log('AdminOpsController error: ' . $e->getMessage());
            self::jsonError($e->getMessage() ?: 'Operation failed.', 500);
        }
    }
}
