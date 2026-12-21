<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\CompanySettingsService;

require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Website & Company Settings Controller (/api/company_settings)
 */
class CompanySettingsController extends BaseController
{
    public static function handle(): void
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
        $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? 'get')));

        try {
            $conn = Connection::getConnection();

            if ($method === 'GET') {
                if ($action === 'logo') {
                    CompanySettingsService::streamLogo($conn);
                    exit;
                }

                $session = AuthGuard::checkSessionStatus();
                $isAuthed = !empty($session['authenticated']);
                $includeAdmin = $isAuthed && RoleGuard::hasRole(['ADMIN']);
                $data = CompanySettingsService::getSettings($conn, !$isAuthed, $includeAdmin);
                self::jsonSuccess($data);
            }

            self::requirePost();
            AuthGuard::requireAuth(true);
            RoleGuard::requireRole(['ADMIN'], true);
            verify_csrf_token();

            if ($action === 'request_admin_email_otp') {
                $res = CompanySettingsService::requestAdminEmailChangeOtp($conn, (string)($input['current_password'] ?? ''));
                self::jsonSuccess($res, !empty($res['otp_required']) ? 'Verification OTP sent to current Admin / OTP email.' : 'Password verified.');
            }

            if ($action === 'remove_logo') {
                $input['remove_logo'] = '1';
                $updated = CompanySettingsService::saveSettings($conn, $input, null);
                self::jsonSuccess($updated, 'Company logo removed.');
            }

            if ($action === 'save' || $action === 'upload_logo' || $action === 'get' || $action === '') {
                $logoFile = $_FILES['logo'] ?? null;
                $updated = CompanySettingsService::saveSettings($conn, $input, $logoFile);
                self::jsonSuccess($updated, 'Company & website settings saved.');
            }

            self::jsonError('Unsupported company_settings action.', 400);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 401, 403, 404, 409, 429], true) ? $code : 500;
            if ($httpCode >= 500) {
                error_log('CompanySettingsController error: ' . $e->getMessage());
            }
            self::jsonError($httpCode >= 500 ? 'Unable to process company settings.' : $e->getMessage(), $httpCode);
        } catch (\Throwable $e) {
            error_log('CompanySettingsController error: ' . $e->getMessage());
            self::jsonError('Unable to process company settings.', 500);
        }
    }
}
