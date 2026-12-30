<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\AdminOpsService;
use Mdash\Services\RecycleBinService;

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

        if ($action === 'user_add' || $action === 'user_update') {
            self::handleDirectUserAction($action === 'user_update');
            return;
        }

        try {
            $conn = Connection::getConnection();

            switch ($action) {
                case 'credit_memos':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    $q = (string)($_GET['q'] ?? '');
                    $status = (string)($_GET['status'] ?? 'All');
                    $customerId = (int)($_GET['customer_id'] ?? 0);
                    $page = (int)($_GET['page'] ?? 1);
                    $limit = (int)($_GET['limit'] ?? 25);
                    $locateId = (int)($_GET['locate_id'] ?? 0);
                    $locateCode = (string)($_GET['locate_code'] ?? '');
                    self::jsonSuccess(AdminOpsService::listCreditMemos($conn, $q, $page, $limit, $status, $customerId, $locateId, $locateCode));

                case 'junk_files':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::jsonSuccess(AdminOpsService::listJunkFiles());

                case 'recycle_bin_list':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::jsonSuccess(RecycleBinService::listItems($conn, [
                        'q'           => (string)($_GET['q'] ?? ''),
                        'entity_type' => (string)($_GET['entity_type'] ?? 'ALL'),
                        'deleted_by'  => (string)($_GET['deleted_by'] ?? 'ALL'),
                        'start_date'  => (string)($_GET['start_date'] ?? ''),
                        'end_date'    => (string)($_GET['end_date'] ?? ''),
                        'page'        => (int)($_GET['page'] ?? 1),
                        'limit'       => (int)($_GET['limit'] ?? 25),
                    ]));

                case 'recycle_bin_detail':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::jsonSuccess(RecycleBinService::getItemDetail($conn, (int)($_GET['id'] ?? 0)));

                case 'recycle_bin_restore':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::requirePost();
                    verify_csrf_token();
                    $res = RecycleBinService::restoreItem($conn, (int)($input['id'] ?? 0));
                    self::jsonSuccess($res, 'Item restored successfully.');

                case 'recycle_bin_bulk_restore':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::requirePost();
                    verify_csrf_token();
                    $ids = is_array($input['ids'] ?? null) ? $input['ids'] : [];
                    $res = RecycleBinService::bulkRestore($conn, $ids);
                    $msg = "Restored {$res['restored']} item(s)." . ($res['skipped'] > 0 ? " {$res['skipped']} skipped." : '');
                    self::jsonSuccess($res, $msg);

                case 'recycle_bin_delete':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::requirePost();
                    verify_csrf_token();
                    $res = RecycleBinService::permanentlyDeleteItem($conn, (int)($input['id'] ?? 0));
                    self::jsonSuccess($res, 'Item permanently deleted.');

                case 'recycle_bin_bulk_delete':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::requirePost();
                    verify_csrf_token();
                    $ids = is_array($input['ids'] ?? null) ? $input['ids'] : [];
                    $res = RecycleBinService::bulkDelete($conn, $ids);
                    $msg = "Permanently deleted {$res['deleted']} item(s)." . ($res['failed'] > 0 ? " {$res['failed']} failed." : '');
                    self::jsonSuccess($res, $msg);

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
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404, 409, 429], true) ? $code : 500;
            if ($httpCode >= 500) {
                error_log('AdminOpsController error: ' . $e->getMessage());
            }
            self::jsonError($httpCode >= 500 ? 'Operation failed.' : $e->getMessage(), $httpCode);
        } catch (\Throwable $e) {
            error_log('AdminOpsController error: ' . $e->getMessage());
            self::jsonError('Operation failed.', 500);
        }
    }

    public static function addUser(): void
    {
        self::handleDirectUserAction(false);
    }

    public static function updateUser(): void
    {
        self::handleDirectUserAction(true);
    }

    private static function handleDirectUserAction(bool $isUpdate): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN'], true);
        self::requirePost();
        verify_csrf_token();

        $input = self::readJsonOrPost();
        try {
            $conn = Connection::getConnection();
            self::dispatchUserSave($conn, $input, $isUpdate);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404, 409, 429], true) ? $code : 500;
            if ($httpCode >= 500) {
                error_log('AdminOpsController user save error: ' . $e->getMessage());
            }
            self::jsonError($httpCode >= 500 ? 'Operation failed.' : $e->getMessage(), $httpCode);
        } catch (\Throwable $e) {
            error_log('AdminOpsController user save error: ' . $e->getMessage());
            self::jsonError('Operation failed.', 500);
        }
    }

    private static function dispatchUserSave(\mysqli $conn, array $input, bool $isUpdate): void
    {
        $photoFile = $_FILES['photo'] ?? null;
        if ($isUpdate) {
            $empId = (int)($input['emp_id'] ?? 0);
            $res = AdminOpsService::updateUser($conn, $empId, $input, $photoFile);
            self::jsonSuccess(['emp_id' => $res['emp_id'], 'affected' => $res['affected']], (string)$res['message']);
        }
        $res = AdminOpsService::addUser($conn, $input, $photoFile);
        self::jsonSuccess(['emp_id' => $res['emp_id']], (string)$res['message']);
    }
}
