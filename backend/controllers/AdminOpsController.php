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
                    RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);
                    $q = (string)($_GET['q'] ?? '');
                    $page = (int)($_GET['page'] ?? 1);
                    $limit = (int)($_GET['limit'] ?? 25);
                    self::jsonSuccess(AdminOpsService::listCreditMemos($conn, $q, $page, $limit));

                case 'junk_files':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::jsonSuccess(AdminOpsService::listJunkFiles());

                case 'training_list':
                    RoleGuard::requireRole(['ADMIN', 'EMPLOYEE', 'ACCOUNTING'], true);
                    self::jsonSuccess(AdminOpsService::listTraining($conn));

                case 'training_upload':
                    RoleGuard::requireRole(['ADMIN', 'EMPLOYEE', 'ACCOUNTING'], true);
                    self::requirePost();
                    verify_csrf_token();
                    if (!isset($_FILES['file'])) {
                        self::jsonError('Please attach an image file.', 400);
                    }
                    $res = AdminOpsService::uploadTraining(
                        $conn,
                        (string)($input['title'] ?? ''),
                        (string)($input['description'] ?? ''),
                        $_FILES['file']
                    );
                    self::jsonSuccess($res, 'Training material uploaded.');

                case 'training_delete':
                    RoleGuard::requireRole(['ADMIN', 'EMPLOYEE', 'ACCOUNTING'], true);
                    self::requirePost();
                    verify_csrf_token();
                    $id = (int)($input['id'] ?? 0);
                    AdminOpsService::deleteTraining($conn, $id);
                    self::jsonSuccess(null, 'Training material deleted.');

                case 'users_list':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::jsonSuccess(AdminOpsService::listUsers($conn));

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
