<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\DashboardService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Dashboard Controller (/api/dashboard.php)
 */
class DashboardController extends BaseController
{
    public static function handle(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
        $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? 'overview')));

        try {
            $conn = Connection::getConnection();

            if ($method === 'POST' && $action === 'update_goal') {
                RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'ADMIN_SALES'], true);
                verify_csrf_token();
                $filterType = (string)($input['filter_type'] ?? $input['filterType'] ?? 'month');
                $monthValue = (string)($input['month_value'] ?? $input['monthValue'] ?? date('Y-m'));
                $yearValue = (string)($input['year_value'] ?? $input['yearValue'] ?? date('Y'));
                $dateValue = (string)($input['date_value'] ?? $input['dateValue'] ?? date('Y-m-d'));
                $goalAmount = $input['goal_amount'] ?? $input['goalAmount'] ?? '';

                DashboardService::updateGoal($conn, $filterType, $monthValue, $goalAmount, $yearValue, $dateValue);
                self::jsonSuccess(null, 'Goal updated successfully.');
            }

            $filterType = (string)($_GET['filter_type'] ?? 'month');
            $monthValue = (string)($_GET['month_value'] ?? date('Y-m'));
            $yearValue = (string)($_GET['year_value'] ?? $_GET['year'] ?? date('Y'));
            $dateValue = (string)($_GET['date_value'] ?? $_GET['date'] ?? date('Y-m-d'));
            $data = DashboardService::getUnifiedDashboard($conn, $filterType, $monthValue, $yearValue, $dateValue);
            self::jsonSuccess($data);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\Throwable $e) {
            error_log('DashboardController error: ' . $e->getMessage());
            self::jsonError('Unable to load dashboard metrics.', 500);
        }
    }
}
