<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\AgingEndpointService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Aging Report Controller (/api/aging & /table_settings/fetch_aging_report.php)
 */
class AgingController extends BaseController
{
    public static function handle(): void
    {
        $isBinary = isset($_GET['export'])
            || in_array(trim((string)($_REQUEST['action'] ?? '')), ['invoice_file', 'credit_memo_file', 'incident_report_file'], true);

        AuthGuard::requireAuth(!$isBinary);
        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, !$isBinary);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'POST') {
            verify_csrf_token();
        }

        try {
            $conn = Connection::getConnection();
            $payload = AgingEndpointService::dispatch($conn, $_GET, $_POST, $_REQUEST, $method);
            self::jsonRaw($payload);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            if ($code === 405 || $code === 403 || $code === 404 || $code === 409 || $code === 500) {
                self::jsonRaw(['success' => false, 'message' => $e->getMessage()], $code);
            }
            error_log('Aging Report API runtime notice: ' . $e->getMessage());
            self::jsonRaw(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            error_log('Aging Report API error: ' . $e->getMessage());
            self::jsonRaw([
                'success' => false,
                'message' => 'An unexpected error occurred while processing the Aging Report request.',
            ], 500);
        }
    }
}
