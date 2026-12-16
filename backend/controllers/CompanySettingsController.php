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
        } catch (\Throwable $e) {
            error_log('CompanySettingsController error: ' . $e->getMessage());
            self::jsonError($e->getMessage() ?: 'Unable to process company settings.', 500);
        }
    }
}
