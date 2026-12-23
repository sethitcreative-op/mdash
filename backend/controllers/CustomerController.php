<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\CustomerService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Customers Controller (/api/customers.php)
 */
class CustomerController extends BaseController
{
    public static function handle(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
        $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? 'list')));

        try {
            $conn = Connection::getConnection();

            if ($method === 'GET') {
                if ($action === 'detail') {
                    $id = (int)($_GET['id'] ?? 0);
                    $detail = CustomerService::getCustomerDetail($conn, $id);
                    if (!$detail) {
                        self::jsonError('Customer not found.', 404);
                    }
                    self::jsonSuccess($detail);
                }

                $q = (string)($_GET['q'] ?? '');
                $status = (string)($_GET['status'] ?? 'All');
                $rep = (string)($_GET['rep'] ?? 'All');
                $stage = (string)($_GET['stage'] ?? 'All');
                $page = (int)($_GET['page'] ?? 1);
                $limit = (int)($_GET['limit'] ?? 25);
                $data = CustomerService::listCustomers($conn, $q, $status, $rep, $page, $limit, $stage);
                self::jsonSuccess($data);
            }

            verify_csrf_token();
            RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);

            if ($action === 'add_note') {
                $cid = (int)($input['customer_id'] ?? 0);
                $notes = (string)($input['notes'] ?? '');
                $noteId = CustomerService::addNote($conn, $cid, $notes);
                self::jsonSuccess(['notes_id' => $noteId], 'Customer note added.');
            }

            if ($action === 'delete') {
                RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
                $cid = (int)($input['customer_id'] ?? 0);
                $reason = (string)($input['delete_reason'] ?? $input['reason'] ?? '');
                CustomerService::archiveCustomer($conn, $cid, $reason);
                self::jsonSuccess(null, 'Customer archived.');
            }

            if ($action === 'restore') {
                RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
                $cid = (int)($input['customer_id'] ?? 0);
                CustomerService::restoreCustomer($conn, $cid);
                self::jsonSuccess(null, 'Customer restored to active directory.');
            }

            if ($action === 'save') {
                $saved = CustomerService::saveCustomer($conn, $input);
                self::jsonSuccess($saved, 'Customer saved.');
            }

            self::jsonError('Unsupported customer action.', 400);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\Throwable $e) {
            error_log('CustomerController error: ' . $e->getMessage());
            self::jsonError('Customer request failed.', 500);
        }
    }
}
