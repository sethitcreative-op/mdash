<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\AuthService;

require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Authentication & Session Controller
 */
class AuthController extends BaseController
{
    public static function handleLogin(): void
    {
        try {
            mdash_start_session();
            if (!headers_sent()) {
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
                header('Expires: 0');
            }

            self::requirePost();
            verify_csrf_token();

            $conn = Connection::getConnection();
            $input = self::readJsonOrPost();
            $result = AuthService::handleLoginStep($conn, $input);
            self::jsonRaw($result);
        } catch (\Throwable $e) {
            error_log('AuthController::handleLogin error: ' . $e->getMessage());
            self::jsonRaw(['status' => 'error', 'message' => 'A server error occurred while signing in. Please try again.'], 500);
        }
    }

    public static function handleSession(): void
    {
        try {
            $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
            $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? 'status')));

            if ($method === 'POST' || $action === 'logout') {
                if ($method === 'POST') {
                    verify_csrf_token();
                }
                if ($action === 'logout') {
                    self::jsonRaw(AuthService::logout());
                }
            }

            self::jsonRaw(AuthService::getSessionResponse());
        } catch (\Throwable $e) {
            error_log('AuthController::handleSession error: ' . $e->getMessage());
            self::jsonError('Unable to check session status.', 500);
        }
    }

    public static function handleChangeOwnPassword(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);
        self::requirePost();
        verify_csrf_token();

        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            self::jsonError('Session expired. Please log in again.', 401);
        }

        $input = self::readJsonOrPost();
        $action = trim((string)($input['action'] ?? ''));

        try {
            $conn = Connection::getConnection();
            if ($action === 'verify_universal') {
                $res = AuthService::verifyUniversalOrCurrentPassword($conn, $userId, (string)($input['universal_pwd'] ?? ''));
                $code = (int)($res['code'] ?? 200);
                unset($res['code']);
                self::jsonRaw($res, $code);
            }
            if ($action === 'update_password') {
                $res = AuthService::updateOwnPassword($conn, $userId, (string)($input['new_pwd'] ?? ''));
                $code = (int)($res['code'] ?? 200);
                unset($res['code']);
                self::jsonRaw($res, $code);
            }
            self::jsonError('Unsupported password action.', 400);
        } catch (\Throwable $e) {
            error_log('AuthController::handleChangeOwnPassword error: ' . $e->getMessage());
            self::jsonError('Failed to process password update.', 500);
        }
    }
}
