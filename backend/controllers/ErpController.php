<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\CustomerService;
use Mdash\Services\ErpService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP OneUp ERP Controller
 * Handles /table_settings/erp_api.php, erp_command_search.php, and erp_so_pdf.php
 */
class ErpController extends BaseController
{
    public static function handleApi(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
        $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? 'summary')));

        try {
            $conn = Connection::getConnection();

            if ($action === 'download_attachment') {
                $file = basename((string)($_GET['file'] ?? ''));
                $safe = mdash_resolve_safe_path(mdash_storage_path('erp_attachments'), $file);
                if ($safe === null) {
                    http_response_code(404);
                    exit('Attachment not found.');
                }
                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                $mime = (string)$finfo->file($safe);
                header('X-Content-Type-Options: nosniff');
                header('Content-Type: ' . $mime);
                header('Content-Disposition: inline; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($safe)) . '"');
                header('Content-Length: ' . filesize($safe));
                readfile($safe);
                exit;
            }

            if ($method === 'GET') {
                switch ($action) {
                    case 'summary':
                        self::jsonSuccess(ErpService::getSummary($conn));
                    case 'customers':
                        self::jsonSuccess(ErpService::listCustomers($conn, (string)($_GET['q'] ?? '')));
                    case 'customer_detail':
                        $row = ErpService::getCustomerDetail($conn, (int)($_GET['id'] ?? 0));
                        if (!$row) {
                            self::jsonError('Customer not found.', 404);
                        }
                        self::jsonSuccess($row);
                    case 'vendors':
                        self::jsonSuccess(ErpService::listVendors($conn, (string)($_GET['q'] ?? '')));
                    case 'products':
                        self::jsonSuccess(ErpService::listProducts($conn, (string)($_GET['q'] ?? '')));
                    case 'sales_orders':
                        self::jsonSuccess(ErpService::listSalesOrders($conn, (string)($_GET['q'] ?? ''), (string)($_GET['status'] ?? 'All')));
                    case 'sales_order_detail':
                        $so = ErpService::getSalesOrderDetail($conn, (int)($_GET['id'] ?? 0));
                        if (!$so) {
                            self::jsonError('Sales order not found.', 404);
                        }
                        self::jsonSuccess($so);
                    case 'convertible_so':
                        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
                        self::jsonSuccess(ErpService::listConvertibleSalesOrders(
                            $conn,
                            (string)($_GET['after'] ?? ''),
                            (string)($_GET['before'] ?? ''),
                            (int)($_GET['customer_id'] ?? 0)
                        ));
                    case 'invoices':
                        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
                        self::jsonSuccess(ErpService::listInvoices($conn, (string)($_GET['bucket'] ?? 'all'), (string)($_GET['q'] ?? '')));
                    case 'purchase_orders':
                        self::jsonSuccess(ErpService::listPurchaseOrders($conn, (string)($_GET['q'] ?? ''), (string)($_GET['status'] ?? 'All')));
                    case 'purchase_order_detail':
                        $po = ErpService::getPurchaseOrderDetail($conn, (int)($_GET['id'] ?? 0));
                        if (!$po) {
                            self::jsonError('Purchase order not found.', 404);
                        }
                        self::jsonSuccess($po);
                    case 'receiving_notes':
                        self::jsonSuccess(ErpService::listReceivingNotes($conn, (string)($_GET['q'] ?? ''), (string)($_GET['status'] ?? 'All')));
                    default:
                        self::jsonError('Unsupported ERP GET action.', 400);
                }
            }

            verify_csrf_token();

            switch ($action) {
                case 'save_customer':
                    self::jsonSuccess(CustomerService::saveCustomer($conn, $input), 'Customer saved.');
                case 'save_vendor':
                    self::jsonSuccess(ErpService::saveVendor($conn, $input), 'Vendor saved.');
                case 'save_product':
                    self::jsonSuccess(ErpService::saveProduct($conn, $input), 'Product added.');
                case 'save_sales_order':
                    self::jsonSuccess(ErpService::saveSalesOrder($conn, $input), 'Sales order saved.');
                case 'convert_sales_orders':
                    RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
                    $created = ErpService::convertSalesOrders($conn, (array)($input['so_ids'] ?? []), (string)($input['conversion_date'] ?? ''));
                    self::jsonSuccess(['invoices' => $created], 'Sales Orders converted to Invoices.');
                case 'save_purchase_order':
                    self::jsonSuccess(ErpService::savePurchaseOrder($conn, $input), 'Purchase order saved.');
                case 'receive_po_to_note':
                    $rn = ErpService::receivePurchaseOrder(
                        $conn,
                        (int)($input['po_id'] ?? 0),
                        (string)($input['supplier_invoice_no'] ?? ''),
                        (string)($input['receive_date'] ?? ''),
                        (string)($input['notes'] ?? '')
                    );
                    self::jsonSuccess($rn, 'Receiving Note created.');
                case 'mark_rn_billed':
                    ErpService::markReceivingNoteBilled($conn, (int)($input['rn_id'] ?? 0));
                    self::jsonSuccess(null, 'Receiving Note marked Billed.');
                case 'upload_attachment':
                    if (!isset($_FILES['file'])) {
                        self::jsonError('No attachment file provided.', 400);
                    }
                    $fname = ErpService::uploadAttachment($_FILES['file']);
                    self::jsonRaw(['success' => true, 'filename' => $fname]);
                default:
                    self::jsonError('Unsupported ERP POST action.', 400);
            }
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\Throwable $e) {
            error_log('ErpController error: ' . $e->getMessage());
            self::jsonError($e->getMessage() ?: 'ERP operation failed.', 500);
        }
    }

    public static function handleCommandSearch(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);

        try {
            $conn = Connection::getConnection();
            $res = ErpService::commandSearch($conn, (string)($_GET['q'] ?? ''));
            self::jsonRaw($res);
        } catch (\Throwable $e) {
            error_log('ErpController::handleCommandSearch error: ' . $e->getMessage());
            self::jsonRaw(['actions' => [], 'records' => []]);
        }
    }

    public static function handlePdf(): void
    {
        AuthGuard::requireAuth(false);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

        $type = (string)($_GET['type'] ?? 'so');
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            exit('Invalid document ID.');
        }

        try {
            $conn = Connection::getConnection();
            $doc = ErpService::generateDocumentPdf($conn, $type, $id);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $doc['filename'] . '"');
            header('Content-Length: ' . strlen($doc['binary']));
            header('Cache-Control: private, no-store, max-age=0');
            echo $doc['binary'];
            exit;
        } catch (\Throwable $e) {
            http_response_code(404);
            exit('Unable to render document PDF: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
    }
}
