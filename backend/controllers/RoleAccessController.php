<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\Roles\AccAccess;
use Mdash\Access\Roles\AdminAccess;
use Mdash\Access\Roles\MemAccess;
use Mdash\Access\Roles\OperationsAccess;
use Mdash\Access\Roles\ReceivableAccess;
use Mdash\Database\Connection;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Role-Scoped Access Controller
 * Exposes separated backend functionality for: admin, receivable, operations, acc, and mem.
 */
class RoleAccessController extends BaseController
{
    public static function handle(?string $forcedRoleScope = null): void
    {
        AuthGuard::requireAuth(true);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
        $roleScope = strtolower(trim((string)($forcedRoleScope ?? $_GET['role'] ?? $input['role'] ?? '')));
        $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? 'dashboard')));

        try {
            $conn = Connection::getConnection();

            switch ($roleScope) {
                case 'admin':
                    self::handleAdmin($conn, $method, $action, $input);
                    break;

                case 'receivable':
                    self::handleReceivable($conn, $method, $action, $input);
                    break;

                case 'operations':
                    self::handleOperations($conn, $method, $action, $input);
                    break;

                case 'acc':
                    self::handleAcc($conn, $method, $action, $input);
                    break;

                case 'mem':
                    self::handleMem($conn, $method, $action, $input);
                    break;

                default:
                    self::jsonError('Invalid role scope. Expected: admin, receivable, operations, acc, or mem.', 400);
            }
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\Throwable $e) {
            error_log('RoleAccessController error: ' . $e->getMessage());
            self::jsonError($e->getMessage() ?: 'Role backend request failed.', 500);
        }
    }

    private static function handleAdmin($conn, string $method, string $action, array $input): void
    {
        switch ($action) {
            case 'dashboard':
                $month = (string)($_GET['month'] ?? '');
                self::jsonSuccess(AdminAccess::getDashboardOverview($conn, $month));
            case 'open_invoices':
                $search = (string)($_GET['search']['value'] ?? $_GET['q'] ?? '');
                $start = (int)($_GET['start'] ?? 0);
                $length = (int)($_GET['length'] ?? 50);
                self::jsonSuccess(AdminAccess::getOpenInvoices($conn, $search, $start, $length));
            case 'junk_files':
                self::jsonSuccess(AdminAccess::listJunkFiles());
            case 'send_reply':
                self::requirePost();
                verify_csrf_token();
                $recipients = $input['send_to'] ?? [];
                if (!is_array($recipients)) {
                    $recipients = [$recipients];
                }
                $res = AdminAccess::sendTicketReply($conn, $recipients, (string)($input['subject'] ?? ''), (string)($input['body'] ?? ''));
                self::jsonSuccess($res, 'Reply sent successfully.');
            default:
                self::jsonError('Unsupported admin access action.', 400);
        }
    }

    private static function handleReceivable($conn, string $method, string $action, array $input): void
    {
        switch ($action) {
            case 'dashboard':
                $filter = (string)($_GET['filter_type'] ?? 'month');
                $month = (string)($_GET['month_value'] ?? date('Y-m'));
                self::jsonRaw(ReceivableAccess::getDashboardData($conn, $filter, $month));
            case 'update_goal':
                self::requirePost();
                verify_csrf_token();
                ReceivableAccess::updateGoal(
                    $conn,
                    (string)($input['filterType'] ?? $input['filter_type'] ?? 'month'),
                    (string)($input['monthValue'] ?? $input['month_value'] ?? date('Y-m')),
                    $input['goalAmount'] ?? $input['goal_amount'] ?? ''
                );
                self::jsonRaw(['success' => true]);
            default:
                self::jsonError('Unsupported receivable access action.', 400);
        }
    }

    private static function handleOperations($conn, string $method, string $action, array $input): void
    {
        switch ($action) {
            case 'dashboard':
                $filter = (string)($_GET['filter_type'] ?? 'month');
                $month = (string)($_GET['month_value'] ?? date('Y-m'));
                self::jsonRaw(OperationsAccess::getDashboardData($conn, $filter, $month));
            case 'update_goal':
                self::requirePost();
                verify_csrf_token();
                OperationsAccess::updateGoal(
                    $conn,
                    (string)($input['filterType'] ?? $input['filter_type'] ?? 'month'),
                    (string)($input['monthValue'] ?? $input['month_value'] ?? date('Y-m')),
                    $input['goalAmount'] ?? $input['goal_amount'] ?? ''
                );
                self::jsonRaw(['success' => true]);
            case 'training_list':
                self::jsonSuccess(OperationsAccess::listTraining($conn));
            case 'training_upload':
                self::requirePost();
                verify_csrf_token();
                if (!isset($_FILES['file'])) {
                    self::jsonError('Please attach an image file.', 400);
                }
                self::jsonSuccess(OperationsAccess::uploadTraining($conn, (string)($input['title'] ?? ''), (string)($input['description'] ?? ''), $_FILES['file']));
            case 'training_delete':
                self::requirePost();
                verify_csrf_token();
                OperationsAccess::deleteTraining($conn, (int)($input['id'] ?? 0));
                self::jsonSuccess(null, 'Deleted.');
            default:
                self::jsonError('Unsupported operations access action.', 400);
        }
    }

    private static function handleAcc($conn, string $method, string $action, array $input): void
    {
        switch ($action) {
            case 'dashboard':
                self::jsonSuccess(AccAccess::getSummary($conn));
            case 'tickets':
                self::jsonSuccess(AccAccess::listTickets($conn));
            case 'update_ticket':
                self::requirePost();
                verify_csrf_token();
                AccAccess::updateTicketStatus($conn, (int)($input['ticket_id'] ?? 0), (string)($input['ticket_status'] ?? ''));
                self::jsonSuccess(null, 'Ticket updated successfully.');
            case 'insert_customer':
                self::requirePost();
                verify_csrf_token();
                AccAccess::insertCustomerPayment($conn, $input);
                self::jsonSuccess(null, 'Customer information inserted successfully.');
            case 'customer_table':
                self::jsonSuccess(AccAccess::listCustomerPayments($conn));
            case 'members':
                self::jsonSuccess(AccAccess::listMembers($conn));
            case 'delete_member':
                self::requirePost();
                verify_csrf_token();
                AccAccess::deleteMember($conn, (int)($input['emp_id'] ?? 0));
                self::jsonSuccess(null, 'Member deleted.');
            default:
                self::jsonError('Unsupported acc access action.', 400);
        }
    }

    private static function handleMem($conn, string $method, string $action, array $input): void
    {
        switch ($action) {
            case 'dashboard':
                self::jsonSuccess(MemAccess::getDashboard($conn));
            case 'tickets':
                self::jsonSuccess(MemAccess::listTickets($conn));
            case 'create_ticket':
                self::requirePost();
                verify_csrf_token();
                $id = MemAccess::createTicket($conn, (string)($input['ticket_note'] ?? ''));
                self::jsonSuccess(['ticket_id' => $id], 'Ticket created successfully.');
            case 'customers':
                self::jsonSuccess(MemAccess::getCustomerDirectory($conn, (string)($_GET['q'] ?? '')));
            default:
                self::jsonError('Unsupported mem access action.', 400);
        }
    }
}
