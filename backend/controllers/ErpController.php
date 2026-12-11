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
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        $role = RoleGuard::currentRole();
        $isAgent = ($role === 'EMPLOYEE');
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
        $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? 'summary')));

        try {
            $conn = Connection::getConnection();

            if ($action === 'download_attachment') {
                $rawFile = trim((string)($_GET['file'] ?? ''));
                $safe = mdash_resolve_storage_file('erp_attachments', $rawFile, ['uploads/erp_attachments', 'erp_attachments']);
                if ($safe === null) {
                    http_response_code(404);
                    exit('Attachment not found.');
                }
                $download = isset($_GET['download']) && $_GET['download'] === '1';
                mdash_stream_safe_file($safe, basename($safe), !$download);
                exit;
            }

            if ($method === 'GET') {
                switch ($action) {
                    case 'summary':
                        self::jsonSuccess(ErpService::getSummary($conn, $role));
                    case 'maps_config':
                        self::jsonSuccess(ErpService::getMapsConfig($conn));
                    case 'customers':
                        self::jsonSuccess(ErpService::listCustomers($conn, (string)($_GET['q'] ?? ''), (string)($_GET['stage'] ?? 'All')));
                    case 'customer_detail':
                        $row = ErpService::getCustomerDetail($conn, (int)($_GET['id'] ?? 0));
                        if (!$row) {
                            self::jsonError('Customer not found.', 404);
                        }
                        self::jsonSuccess($row);
                    case 'quotes':
                        self::jsonSuccess(ErpService::listQuotes($conn, (string)($_GET['q'] ?? ''), (string)($_GET['status'] ?? 'All')));
                    case 'quote_detail':
                        $qt = ErpService::getQuoteDetail($conn, (int)($_GET['id'] ?? 0));
                        if (!$qt) {
                            self::jsonError('Quote not found.', 404);
                        }
                        self::jsonSuccess($qt);
                    case 'vendors':
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                        self::jsonSuccess(ErpService::listVendors($conn, (string)($_GET['q'] ?? '')));
                    case 'products':
                        self::jsonSuccess(ErpService::listProducts($conn, (string)($_GET['q'] ?? '')));
                    case 'inventory_items':
                        RoleGuard::requireRole(RoleGuard::INVENTORY_MANAGERS, true);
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
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                        self::jsonSuccess(ErpService::listConvertibleSalesOrders(
                            $conn,
                            (string)($_GET['after'] ?? ''),
                            (string)($_GET['before'] ?? ''),
                            (int)($_GET['customer_id'] ?? 0)
                        ));
                    case 'invoices':
                        self::jsonSuccess(ErpService::listInvoices($conn, (string)($_GET['bucket'] ?? 'all'), (string)($_GET['q'] ?? ''), $isAgent));
                    case 'invoice_detail':
                        $inv = ErpService::getInvoiceDetail($conn, (int)($_GET['id'] ?? 0), $isAgent);
                        if (!$inv) {
                            self::jsonError('Invoice not found.', 404);
                        }
                        self::jsonSuccess($inv);
                    case 'purchase_orders':
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                        self::jsonSuccess(ErpService::listPurchaseOrders($conn, (string)($_GET['q'] ?? ''), (string)($_GET['status'] ?? 'All')));
                    case 'purchase_order_detail':
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                        $po = ErpService::getPurchaseOrderDetail($conn, (int)($_GET['id'] ?? 0));
                        if (!$po) {
                            self::jsonError('Purchase order not found.', 404);
                        }
                        self::jsonSuccess($po);
                    case 'receiving_notes':
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                        self::jsonSuccess(ErpService::listReceivingNotes($conn, (string)($_GET['q'] ?? ''), (string)($_GET['status'] ?? 'All')));
                    default:
                        self::jsonError('Unsupported ERP GET action.', 400);
                }
            }

            verify_csrf_token();

            switch ($action) {
                case 'save_maps_config':
                    RoleGuard::requireRole(['ADMIN'], true);
                    self::jsonSuccess(
                        ErpService::saveMapsConfig(
                            $conn,
                            (string)($input['api_key'] ?? ''),
                            (string)($input['provider'] ?? '')
                        ),
                        'Address autocomplete configuration saved.'
                    );
                case 'save_customer':
                    self::jsonSuccess(CustomerService::saveCustomer($conn, $input), 'Customer saved.');
                case 'save_quote':
                    RoleGuard::requireRole(RoleGuard::QUOTE_MANAGERS, true);
                    self::jsonSuccess(ErpService::saveQuote($conn, $input), 'Quote saved.');
                case 'convert_quote_to_so':
                    RoleGuard::requireRole(RoleGuard::QUOTE_MANAGERS, true);
                    $so = ErpService::convertQuoteToSalesOrder($conn, (int)($input['quote_id'] ?? 0));
                    self::jsonSuccess($so, 'Quote converted to Sales Order.');
                case 'save_vendor':
                    RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    self::jsonSuccess(ErpService::saveVendor($conn, $input), 'Vendor saved.');
                case 'save_product':
                    RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    self::jsonSuccess(ErpService::saveProduct($conn, $input), 'Product added.');
                case 'save_inventory_item':
                    RoleGuard::requireRole(RoleGuard::INVENTORY_MANAGERS, true);
                    self::jsonSuccess(ErpService::saveInventoryItem($conn, $input), 'Inventory item saved.');
                case 'save_sales_order':
                    self::jsonSuccess(ErpService::saveSalesOrder($conn, $input, $role), 'Sales order saved.');
                case 'submit_sales_order':
                    self::jsonSuccess(ErpService::submitSalesOrder($conn, (int)($input['so_header_id'] ?? 0)), 'Sales Order submitted for verification.');
                case 'verify_sales_order':
                    RoleGuard::requireRole(RoleGuard::SALES_VERIFIERS, true);
                    $decision = (string)($input['decision'] ?? 'verify');
                    $notes = (string)($input['verification_notes'] ?? '');
                    $res = ErpService::verifySalesOrder($conn, (int)($input['so_header_id'] ?? 0), $decision, $notes);
                    $msg = strtolower(trim($decision)) === 'request_changes'
                        ? 'Changes requested on Sales Order.'
                        : 'Sales Order verified.';
                    self::jsonSuccess($res, $msg);
                case 'convert_sales_orders':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    $created = ErpService::convertSalesOrders($conn, (array)($input['so_ids'] ?? []), (string)($input['conversion_date'] ?? ''));
                    self::jsonSuccess(['invoices' => $created], 'Verified Sales Orders converted to Invoices.');
                case 'save_invoice':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    self::jsonSuccess(ErpService::saveInvoice($conn, $input), 'Invoice saved.');
                case 'save_purchase_order':
                    RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    self::jsonSuccess(ErpService::savePurchaseOrder($conn, $input), 'Purchase order saved.');
                case 'receive_po_to_note':
                    RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    $rn = ErpService::receivePurchaseOrder(
                        $conn,
                        (int)($input['po_id'] ?? 0),
                        (string)($input['supplier_invoice_no'] ?? ''),
                        (string)($input['receive_date'] ?? ''),
                        (string)($input['notes'] ?? '')
                    );
                    self::jsonSuccess($rn, 'Receiving Note created.');
                case 'mark_rn_billed':
                    RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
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
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404, 409], true) ? $code : 500;
            if ($httpCode >= 500) {
                error_log('ErpController error: ' . $e->getMessage());
            }
            self::jsonError($e->getMessage() ?: 'ERP operation failed.', $httpCode);
        } catch (\Throwable $e) {
            error_log('ErpController error: ' . $e->getMessage());
            self::jsonError($e->getMessage() ?: 'ERP operation failed.', 500);
        }
    }

    public static function handleCommandSearch(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        try {
            $conn = Connection::getConnection();
            $res = ErpService::commandSearch($conn, (string)($_GET['q'] ?? ''), RoleGuard::currentRole());
            self::jsonRaw($res);
        } catch (\Throwable $e) {
            error_log('ErpController::handleCommandSearch error: ' . $e->getMessage());
            self::jsonRaw(['actions' => [], 'records' => []]);
        }
    }

    public static function handlePdf(): void
    {
        AuthGuard::requireAuth(false);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES);

        $type = strtolower(trim((string)($_GET['type'] ?? 'so')));
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            exit('Invalid document ID.');
        }

        if ($type === 'po') {
            RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, false);
        }

        $isAgent = (RoleGuard::currentRole() === 'EMPLOYEE');
        $download = isset($_GET['download']) && $_GET['download'] === '1';

        try {
            $conn = Connection::getConnection();
            $doc = ErpService::generateDocumentPdf($conn, $type, $id, $isAgent);
            $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename((string)($doc['filename'] ?? 'document.pdf')));
            if ($safeName === '' || $safeName === '.' || $safeName === '..') {
                $safeName = 'document.pdf';
            }
            $disposition = $download ? 'attachment' : 'inline';

            while (ob_get_level() > 0) {
                @ob_end_clean();
            }

            header('X-Content-Type-Options: nosniff');
            header('Content-Type: application/pdf');
            header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
            header('Content-Length: ' . (string)strlen($doc['binary']));
            header('Cache-Control: private, no-store, max-age=0');
            echo $doc['binary'];
            exit;
        } catch (\Throwable $e) {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            $code = (int)$e->getCode();
            http_response_code(in_array($code, [403, 404], true) ? $code : 404);
            exit('Unable to render document PDF: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
    }
}
