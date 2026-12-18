<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\TrackerService;

/**
 * Pure-PHP Trackers Controller (/api/trackers.php)
 */
class TrackerController extends BaseController
{
    public static function handle(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        $action = strtolower(trim((string)($_GET['action'] ?? 'main_tracker')));
        $q = (string)($_GET['q'] ?? $_GET['search'] ?? '');
        $startDate = (string)($_GET['start_date'] ?? '');
        $endDate = (string)($_GET['end_date'] ?? '');
        $page = (int)($_GET['page'] ?? 1);
        $limit = (int)($_GET['limit'] ?? 25);

        try {
            $conn = Connection::getConnection();

            switch ($action) {
                case 'main_tracker':
                    $mode = strtolower(trim((string)($_GET['mode'] ?? 'all')));
                    $data = TrackerService::fetchMainTracker($conn, $mode, $q, $startDate, $endDate, $page, $limit);
                    self::jsonSuccess($data);

                case 'process_tracker':
                    $filterStatus = strtolower(trim((string)($_GET['filter_status'] ?? 'all')));
                    $data = TrackerService::fetchProcessTracker($conn, $filterStatus, $q, $startDate, $endDate, $page, $limit);
                    self::jsonSuccess($data);

                case 'sales_orders':
                    $data = TrackerService::fetchLegacySalesOrders($conn, $q, $startDate, $endDate, $page, $limit);
                    self::jsonSuccess($data);

                case 'transactions':
                    $data = TrackerService::fetchTransactions($conn, $q, $startDate, $endDate, $page, $limit);
                    self::jsonSuccess($data);

                case 'export_csv':
                    $tab = strtolower(trim((string)($_GET['tab'] ?? 'process')));
                    $filterStatus = strtolower(trim((string)($_GET['filter_status'] ?? 'all')));
                    $mode = strtolower(trim((string)($_GET['mode'] ?? '')));
                    self::exportTabCsv($conn, $tab, $filterStatus, $q, $startDate, $endDate, $mode);
                    exit;

                default:
                    self::jsonError('Unsupported tracker action.', 400);
            }
        } catch (\Throwable $e) {
            error_log('TrackerController error: ' . $e->getMessage());
            self::jsonError('Unable to load tracker records.', 500);
        }
    }

    public static function exportTabCsv(
        \mysqli $conn,
        string $tab,
        string $filterStatus = 'all',
        string $q = '',
        string $startDate = '',
        string $endDate = '',
        string $mode = ''
    ): void {
        TrackerService::exportTabCsv($conn, $tab, $filterStatus, $q, $startDate, $endDate, $mode);
    }
}
