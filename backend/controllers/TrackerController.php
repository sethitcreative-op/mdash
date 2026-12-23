<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\MainTrackerExportService;
use Mdash\Services\PaymentService;
use Mdash\Services\TrackerService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Trackers Controller (/api/trackers & legacy tracker shims)
 */
class TrackerController extends BaseController
{
    public static function handle(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        $action = strtolower(trim((string)($_GET['action'] ?? 'main_tracker')));

        $delegated = [
            'main_save'      => 'handleMainMutation',
            'main_delete'    => 'handleMainDelete',
            'process_mutate' => 'handleProcessMutation',
            'add_transaction' => 'handleAddTransaction',
            'send_paid_email' => 'handleSendPaidEmail',
            'export_sales_orders_csv' => 'handleSalesOrdersCsvShim',
        ];
        if (isset($delegated[$action])) {
            $handler = $delegated[$action];
            self::{$handler}();
            return;
        }

        $q = (string)($_GET['q'] ?? $_GET['search'] ?? '');
        $startDate = (string)($_GET['start_date'] ?? '');
        $endDate = (string)($_GET['end_date'] ?? '');
        $page = (int)($_GET['page'] ?? 1);
        $limit = (int)($_GET['limit'] ?? 25);
        $locateId = (int)($_GET['locate_id'] ?? 0);
        $locateInv = (string)($_GET['locate_inv'] ?? '');

        try {
            $conn = Connection::getConnection();

            switch ($action) {
                case 'main_tracker':
                    $mode = strtolower(trim((string)($_GET['mode'] ?? 'all')));
                    $data = TrackerService::fetchMainTracker($conn, $mode, $q, $startDate, $endDate, $page, $limit, $locateId, $locateInv);
                    self::jsonSuccess($data);

                case 'process_tracker':
                    $filterStatus = strtolower(trim((string)($_GET['filter_status'] ?? 'all')));
                    $data = TrackerService::fetchProcessTracker($conn, $filterStatus, $q, $startDate, $endDate, $page, $limit, $locateId, $locateInv);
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
                    $format = strtolower(trim((string)($_GET['format'] ?? 'csv')));
                    self::exportTabCsv($conn, $tab, $filterStatus, $q, $startDate, $endDate, $mode, $format);
                    exit;

                case 'main_export':
                    $mode = strtolower(trim((string)($_GET['mode'] ?? 'all')));
                    $format = strtolower(trim((string)($_GET['format'] ?? 'xlsx')));
                    MainTrackerExportService::streamExport($conn, $mode, $q, $startDate, $endDate, $format);
                    exit;

                default:
                    self::jsonError('Unsupported tracker action.', 400);
            }
        } catch (\Throwable $e) {
            error_log('TrackerController error: ' . $e->getMessage());
            self::jsonError('Unable to load tracker records.', 500);
        }
    }

    public static function handleMainMutation(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'POST') {
            verify_csrf_token();
        }

        try {
            $conn = Connection::getConnection();
            if ($method === 'GET' && ((isset($_GET['export']) && $_GET['export'] === 'csv') || (isset($_GET['action']) && $_GET['action'] === 'export_csv'))) {
                $mode = strtolower(trim((string)($_GET['mode'] ?? 'all')));
                if (!in_array($mode, ['all', 'open', 'processed'], true)) {
                    $mode = 'all';
                }
                self::exportTabCsv(
                    $conn,
                    'main',
                    'all',
                    trim((string)($_GET['search'] ?? $_GET['q'] ?? '')),
                    trim((string)($_GET['start_date'] ?? '')),
                    trim((string)($_GET['end_date'] ?? '')),
                    $mode
                );
                exit;
            }

            if ($method !== 'POST') {
                self::jsonRaw(['status' => 'error', 'message' => 'Invalid request.'], 400);
            }

            $input = self::readJsonOrPost();
            $subAction = trim((string)($input['action'] ?? ''));

            if ($subAction === 'fetch_history') {
                self::jsonRaw(TrackerService::fetchMainTrackerHistory($conn, (int)($input['id'] ?? 0)));
            }
            if ($subAction === 'add') {
                self::jsonRaw(TrackerService::addMainTrackerEntry($conn, $input));
            }
            self::jsonRaw(TrackerService::updateMainTrackerEntry($conn, $input));
        } catch (\InvalidArgumentException $e) {
            self::jsonRaw(['status' => 'error', 'success' => false, 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404], true) ? $code : 500;
            self::jsonRaw(['status' => 'error', 'success' => false, 'message' => $e->getMessage()], $httpCode);
        } catch (\Throwable $e) {
            error_log('TrackerController::handleMainMutation error: ' . $e->getMessage());
            self::jsonRaw(['status' => 'error', 'success' => false, 'message' => 'Failed to update tracker record.'], 500);
        }
    }

    public static function handleMainDelete(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
        self::requirePost();
        verify_csrf_token();

        $input = self::readJsonOrPost();
        $trackerId = filter_var($input['tracker_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$trackerId || (int)$trackerId <= 0) {
            self::jsonRaw(['success' => false, 'message' => 'Invalid tracker ID']);
        }

        try {
            $conn = Connection::getConnection();
            self::jsonRaw(TrackerService::deleteMainTrackerEntry($conn, (int)$trackerId));
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404], true) ? $code : 500;
            self::jsonRaw(['success' => false, 'message' => $e->getMessage()], $httpCode);
        } catch (\Throwable $e) {
            error_log('TrackerController::handleMainDelete error: ' . $e->getMessage());
            self::jsonRaw(['success' => false, 'message' => 'Failed to delete tracker entry.'], 500);
        }
    }

    public static function handleProcessMutation(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'POST') {
            verify_csrf_token();
        }

        try {
            $conn = Connection::getConnection();
            if ($method === 'GET' && isset($_GET['export']) && $_GET['export'] === 'csv') {
                $filterStatus = strtolower(trim((string)($_REQUEST['filter_status'] ?? 'all')));
                self::exportTabCsv(
                    $conn,
                    'process',
                    $filterStatus,
                    trim((string)($_REQUEST['search']['value'] ?? $_GET['q'] ?? '')),
                    trim((string)($_REQUEST['start_date'] ?? '')),
                    trim((string)($_REQUEST['end_date'] ?? '')),
                    ''
                );
                exit;
            }

            $input = $method === 'POST' ? self::readJsonOrPost() : $_REQUEST;
            $subAction = trim((string)($input['action'] ?? ''));
            if ($method === 'POST' && $subAction !== '') {
                self::jsonRaw(TrackerService::handleProcessTrackerAction($conn, $subAction, $input));
            }

            self::jsonRaw(TrackerService::fetchProcessTrackerDataTable($conn, $_REQUEST));
        } catch (\InvalidArgumentException $e) {
            self::jsonRaw(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404, 409], true) ? $code : 500;
            self::jsonRaw(['success' => false, 'message' => $e->getMessage()], $httpCode);
        } catch (\Throwable $e) {
            error_log('TrackerController::handleProcessMutation error: ' . $e->getMessage());
            self::jsonRaw(['success' => false, 'message' => 'Failed to process tracker request.'], 500);
        }
    }

    public static function handleAddTransaction(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::INVOICE_PAYMENT_VERIFIERS, true);
        self::requirePost();
        verify_csrf_token();

        $input = self::readJsonOrPost();
        try {
            $conn = Connection::getConnection();
            self::jsonRaw(PaymentService::recordManualTransaction($conn, $input));
        } catch (\InvalidArgumentException $e) {
            self::jsonRaw(['status' => 'error', 'success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            error_log('TrackerController::handleAddTransaction error: ' . $e->getMessage());
            self::jsonRaw(['status' => 'error', 'success' => false, 'message' => 'Failed to save transaction. Please try again.'], 500);
        }
    }

    public static function handleSalesOrdersCsvShim(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        try {
            $conn = Connection::getConnection();
            $type = $_GET['type'] ?? 'filtered';
            $search = trim((string)($_GET['q'] ?? ($type === 'filtered' ? ($_GET['search'] ?? '') : '')));
            $startDate = trim((string)($_GET['start_date'] ?? ''));
            $endDate = trim((string)($_GET['end_date'] ?? ''));
            self::exportTabCsv($conn, 'sales_orders', 'all', $search, $startDate, $endDate);
            exit;
        } catch (\Throwable $e) {
            error_log('TrackerController::handleSalesOrdersCsvShim error: ' . $e->getMessage());
            self::jsonError('Unable to export sales orders CSV.', 500);
        }
    }

    public static function exportTabCsv(
        \mysqli $conn,
        string $tab,
        string $filterStatus = 'all',
        string $q = '',
        string $startDate = '',
        string $endDate = '',
        string $mode = '',
        string $format = 'csv'
    ): void {
        TrackerService::exportTabCsv($conn, $tab, $filterStatus, $q, $startDate, $endDate, $mode, $format);
    }

    public static function handleSendPaidEmail(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
        self::requirePost();
        verify_csrf_token();

        $input = !empty($_POST) ? $_POST : self::readJsonOrPost();
        try {
            $conn = Connection::getConnection();
            self::jsonRaw(TrackerService::sendPaidInvoiceEmail($conn, $input, $_FILES));
        } catch (\InvalidArgumentException $e) {
            self::jsonRaw(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404, 409], true) ? $code : 500;
            if ($httpCode === 500) {
                error_log('TrackerController::handleSendPaidEmail runtime error: ' . $e->getMessage());
                self::jsonRaw(['success' => false, 'message' => 'Failed to send paid invoice email.'], 500);
            }
            self::jsonRaw(['success' => false, 'message' => $e->getMessage()], $httpCode);
        } catch (\Throwable $e) {
            error_log('TrackerController::handleSendPaidEmail error: ' . $e->getMessage());
            self::jsonRaw(['success' => false, 'message' => 'Failed to send paid invoice email.'], 500);
        }
    }
}
