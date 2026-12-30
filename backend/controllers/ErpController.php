<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\AccountingReportsService;
use Mdash\Services\CreditMemoService;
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
                    case 'geocode_autocomplete':
                        self::jsonSuccess(ErpService::geocodeAutocomplete($conn, (string)($_GET['q'] ?? '')));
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
                    case 'product_categories':
                        self::jsonSuccess(ErpService::listProductCategories($conn));
                    case 'products':
                        self::jsonSuccess(ErpService::listProducts(
                            $conn,
                            (string)($_GET['q'] ?? ''),
                            RoleGuard::hasRole(RoleGuard::PURCHASING_MANAGERS),
                            (string)($_GET['category'] ?? $_GET['collection'] ?? ''),
                            (int)($_GET['limit'] ?? 500)
                        ));
                    case 'product_import_template':
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                        $csv = ErpService::buildProductImportTemplateCsv();
                        while (ob_get_level() > 0) {
                            @ob_end_clean();
                        }
                        header('X-Content-Type-Options: nosniff');
                        header('Content-Type: text/csv; charset=UTF-8');
                        header('Content-Disposition: attachment; filename="product_import_template.csv"');
                        header('Content-Length: ' . strlen($csv));
                        echo $csv;
                        exit;
                    case 'products_export':
                        ErpService::exportProducts(
                            $conn,
                            (string)($_GET['q'] ?? ''),
                            RoleGuard::hasRole(RoleGuard::PURCHASING_MANAGERS),
                            (string)($_GET['category'] ?? $_GET['collection'] ?? ''),
                            (string)($_GET['format'] ?? 'xlsx')
                        );
                        exit;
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
                    case 'parse_legacy_invoice':
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                        self::jsonSuccess(ErpService::parseLegacyInvoicePdf($conn, (int)($_GET['id'] ?? 0)));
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
                    case 'credit_memos':
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                        self::jsonSuccess(CreditMemoService::listCreditMemos(
                            $conn,
                            (string)($_GET['q'] ?? ''),
                            (string)($_GET['status'] ?? 'All'),
                            (int)($_GET['customer_id'] ?? 0),
                            (int)($_GET['page'] ?? 1),
                            (int)($_GET['limit'] ?? 100),
                            (int)($_GET['locate_id'] ?? 0),
                            (string)($_GET['locate_code'] ?? '')
                        ));
                    case 'credit_memo_open_invoices':
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                        self::jsonSuccess(CreditMemoService::listCustomerOpenInvoicesForCredit($conn, (int)($_GET['customer_id'] ?? 0)));
                    case 'customer_available_credits':
                        self::jsonSuccess(CreditMemoService::listCustomerAvailableCredits($conn, (int)($_GET['customer_id'] ?? 0)));
                    case 'customer_credit_context':
                        $ctxCid = (int)($_GET['customer_id'] ?? 0);
                        $excludeSo = (int)($_GET['exclude_so_id'] ?? 0);
                        self::jsonSuccess([
                            'credits'      => CreditMemoService::listCustomerAvailableCredits($conn, $ctxCid),
                            'reservations' => CreditMemoService::listCustomerSoCreditReservations($conn, $ctxCid, $excludeSo),
                        ]);
                    case 'customer_statement':
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::getCustomerStatement(
                            $conn,
                            (int)($_GET['customer_id'] ?? 0),
                            (string)($_GET['from'] ?? ''),
                            (string)($_GET['to'] ?? '')
                        ));
                    case 'payable_report':
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::getPayableReport(
                            $conn,
                            (string)($_GET['status'] ?? 'all'),
                            (string)($_GET['q'] ?? ''),
                            (string)($_GET['as_of'] ?? '')
                        ));
                    case 'payment_breakdown':
                        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::getPaymentBreakdown($conn, (string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? '')));
                    case 'income_breakdown':
                        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::getIncomeBreakdown($conn, (string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? '')));
                    case 'expenses_list':
                        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::listExpenses($conn, (string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? '')));
                    case 'cash_adjustments_list':
                        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::listCashAdjustments($conn));
                    case 'pl_report':
                        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::getProfitAndLoss($conn, (string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? '')));
                    case 'cash_flow_report':
                        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::getCashFlowStatement($conn, (string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? '')));
                    case 'balance_sheet_report':
                        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                        self::jsonSuccess(AccountingReportsService::getBalanceSheet($conn, (string)($_GET['as_of'] ?? '')));
                    case 'document_customization':
                        $cType = strtolower(trim((string)($_GET['type'] ?? 'inv')));
                        if ($cType === 'po') {
                            RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                        } elseif ($cType === 'cm') {
                            RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                        }
                        self::jsonSuccess(ErpService::getDocumentCustomization($conn, $cType, (int)($_GET['id'] ?? 0), true, $isAgent));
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
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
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
                case 'import_products_parse':
                    RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    if (!isset($_FILES['file'])) {
                        self::jsonError('Please choose an XLS, XLSX, CSV, or PDF file to import.', 400);
                    }
                    $sheetIdx = (int)($input['sheet_index'] ?? $_POST['sheet_index'] ?? $_GET['sheet_index'] ?? 0);
                    $parsed = ErpService::parseProductImport($conn, $_FILES['file'], $sheetIdx);
                    self::jsonSuccess($parsed, 'File parsed successfully.');
                case 'import_products_commit':
                    RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    $records = is_array($input['records'] ?? null) ? $input['records'] : [];
                    $dupMode = (string)($input['duplicate_mode'] ?? 'skip');
                    $res = ErpService::commitProductImport($conn, $records, $dupMode);
                    self::jsonSuccess(
                        $res,
                        "Imported {$res['created_count']} new product(s)"
                            . ($res['updated_count'] > 0 ? ", updated {$res['updated_count']}" : '')
                            . ($res['skipped_count'] > 0 ? ", skipped {$res['skipped_count']}" : '')
                            . '.'
                    );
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
                    $convRes = ErpService::convertSalesOrders(
                        $conn,
                        (array)($input['so_ids'] ?? []),
                        (string)($input['conversion_date'] ?? ''),
                        is_array($input['credit_plans'] ?? null) ? $input['credit_plans'] : []
                    );
                    $msg = 'Verified Sales Orders converted to Invoices.';
                    if (!empty($convRes['applied_credits'])) {
                        $msg = 'Verified Sales Orders converted to Invoices and selected Store Credits applied.';
                    }
                    self::jsonSuccess($convRes, $msg);
                case 'save_invoice':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    $savedInv = ErpService::saveInvoice($conn, $input);
                    $saveInvMsg = strcasecmp((string)($savedInv['status'] ?? ''), 'Draft') === 0
                        ? 'Invoice draft saved.'
                        : 'Invoice saved and synced to Tracker.';
                    self::jsonSuccess($savedInv, $saveInvMsg);
                case 'update_invoice_tracking':
                    RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);
                    self::jsonSuccess(
                        ErpService::updateInvoiceTracking(
                            $conn,
                            (int)($input['erp_invoice_id'] ?? $input['invoice_id'] ?? 0),
                            (string)($input['delivery_status'] ?? ''),
                            (string)($input['tracking_number'] ?? '')
                        ),
                        'Delivery & tracking details saved.'
                    );
                case 'verify_invoice_paid':
                    RoleGuard::requireRole(RoleGuard::INVOICE_PAYMENT_VERIFIERS, true);
                    $emailOptions = [
                        'send_email' => filter_var($input['send_email'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        'to_email'   => (string)($input['to_email'] ?? ''),
                        'cc_emails'  => (string)($input['cc_emails'] ?? ''),
                        'subject'    => (string)($input['email_subject'] ?? ''),
                        'message'    => (string)($input['email_message'] ?? ''),
                    ];
                    $verifiedInv = ErpService::verifyInvoicePaid(
                        $conn,
                        (int)($input['erp_invoice_id'] ?? $input['invoice_id'] ?? 0),
                        (string)($input['payment_method'] ?? ''),
                        (string)($input['notes'] ?? ''),
                        (string)($input['payment_ref'] ?? $input['trans_number'] ?? ''),
                        $emailOptions
                    );
                    $er = is_array($verifiedInv['email_result'] ?? null) ? $verifiedInv['email_result'] : [];
                    $msg = 'Invoice payment verified as Paid and synced to Tracker.';
                    if (!empty($er['requested'])) {
                        if (!empty($er['sent'])) {
                            $msg = 'Invoice verified Paid, synced to Tracker, and confirmation email sent to ' . (string)($er['sent_to'] ?? '') . '.';
                        } else {
                            $msg = 'Invoice verified Paid and synced to Tracker, but confirmation email failed: ' . ((string)($er['error'] ?? '') ?: 'Check SMTP settings.');
                        }
                    }
                    self::jsonSuccess($verifiedInv, $msg);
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
                case 'mark_rn_payment':
                    RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                    self::jsonSuccess(ErpService::markReceivingNotePayment($conn, $input), 'Vendor payment status updated.');
                case 'request_so_cancel':
                    self::jsonSuccess(
                        ErpService::requestSalesOrderCancellation(
                            $conn,
                            (int)($input['so_header_id'] ?? 0),
                            (string)($input['reason'] ?? '')
                        ),
                        'Cancellation request submitted.'
                    );
                case 'respond_cancel_request':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    $dec = (string)($input['decision'] ?? 'approve');
                    self::jsonSuccess(
                        ErpService::respondCancelRequest(
                            $conn,
                            (int)($input['so_header_id'] ?? 0),
                            $dec,
                            (string)($input['notes'] ?? '')
                        ),
                        strtolower(trim($dec)) === 'approve' ? 'Cancellation approved and synced.' : 'Cancellation request declined.'
                    );
                case 'bulk_invoice_status_preview':
                    RoleGuard::requireRole(RoleGuard::INVOICE_PAYMENT_VERIFIERS, true);
                    self::jsonSuccess(ErpService::previewBulkInvoiceStatus($conn, $input), 'Preview ready.');
                case 'bulk_invoice_status_update':
                    RoleGuard::requireRole(RoleGuard::INVOICE_PAYMENT_VERIFIERS, true);
                    $bulkRes = ErpService::bulkUpdateInvoiceStatus($conn, $input);
                    $c = $bulkRes['counts'] ?? ['updated' => 0, 'skipped' => 0, 'failed' => 0];
                    $bulkMsg = "Bulk update ({$bulkRes['target_status']}): {$c['updated']} updated"
                        . ($c['skipped'] > 0 ? ", {$c['skipped']} skipped" : '')
                        . ($c['failed'] > 0 ? ", {$c['failed']} failed" : '')
                        . '.';
                    self::jsonSuccess($bulkRes, $bulkMsg);
                case 'cancel_invoice':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    self::jsonSuccess(
                        ErpService::cancelInvoice(
                            $conn,
                            (int)($input['erp_invoice_id'] ?? $input['invoice_id'] ?? 0),
                            (string)($input['reason'] ?? '')
                        ),
                        'Invoice and linked records cancelled.'
                    );
                case 'import_legacy_invoice':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    self::jsonSuccess(
                        ErpService::importLegacyInvoiceData(
                            $conn,
                            (int)($input['erp_invoice_id'] ?? $input['invoice_id'] ?? 0),
                            $input
                        ),
                        'Legacy invoice imported and saved as editable invoice.'
                    );
                case 'save_credit_memo':
                    RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);
                    $savedCm = CreditMemoService::createCreditMemo(
                        $conn,
                        $input,
                        $_FILES['credit_memo_pdf'] ?? null,
                        $_FILES['incident_report_pdf'] ?? null,
                        $role
                    );
                    $cmMsg = $isAgent
                        ? 'Credit Memo submitted for Admin approval.'
                        : 'Credit Memo recorded.';
                    self::jsonSuccess($savedCm, $cmMsg);
                case 'review_credit_memo':
                    RoleGuard::requireRole(['ADMIN'], true);
                    $revDecision = strtolower(trim((string)($input['decision'] ?? '')));
                    $revRes = CreditMemoService::reviewCreditMemo(
                        $conn,
                        (int)($input['creditmemo_id'] ?? 0),
                        $revDecision,
                        (string)($input['notes'] ?? $input['approval_notes'] ?? '')
                    );
                    self::jsonSuccess(
                        $revRes,
                        $revDecision === 'approve' ? 'Credit Memo approved.' : 'Credit Memo rejected.'
                    );
                case 'apply_credit_memo':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    self::jsonSuccess(
                        CreditMemoService::applyCreditMemo(
                            $conn,
                            (int)($input['creditmemo_id'] ?? 0),
                            (string)($input['target_type'] ?? 'ERP_INVOICE'),
                            (int)($input['target_id'] ?? 0),
                            (float)($input['amount'] ?? 0),
                            (string)($input['notes'] ?? ''),
                            (string)($input['application_type'] ?? 'Store Credit Applied')
                        ),
                        'Credit Memo applied to invoice.'
                    );
                case 'apply_credit_plan':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    $planRaw = is_array($input['plan'] ?? null) ? $input['plan'] : $input;
                    self::jsonSuccess(
                        CreditMemoService::applyMultipleCreditMemos(
                            $conn,
                            (string)($input['target_type'] ?? 'ERP_INVOICE'),
                            (int)($input['target_id'] ?? 0),
                            $planRaw,
                            (string)($input['notes'] ?? ''),
                            (string)($input['application_type'] ?? 'Store Credit Applied')
                        ),
                        'Customer Store Credit applied to invoice.'
                    );
                case 'reverse_credit_app':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    self::jsonSuccess(
                        CreditMemoService::reverseApplication(
                            $conn,
                            (int)($input['app_id'] ?? 0),
                            (string)($input['reason'] ?? '')
                        ),
                        'Credit Memo application reversed.'
                    );
                case 'activate_legacy_cm':
                    RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    self::jsonSuccess(
                        CreditMemoService::activateLegacyCreditMemo($conn, (int)($input['creditmemo_id'] ?? 0)),
                        'Legacy Credit Memo activated as Available Store Credit.'
                    );
                case 'save_expense':
                    RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                    self::jsonSuccess(AccountingReportsService::saveExpense($conn, $input), 'Expense saved.');
                case 'delete_expense':
                    RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                    AccountingReportsService::deleteExpense($conn, (int)($input['expense_id'] ?? 0));
                    self::jsonSuccess(null, 'Expense removed.');
                case 'save_cash_adjustment':
                    RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                    self::jsonSuccess(AccountingReportsService::saveCashAdjustment($conn, $input), 'Adjustment recorded.');
                case 'delete_cash_adjustment':
                    RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                    AccountingReportsService::deleteCashAdjustment($conn, (int)($input['adj_id'] ?? 0));
                    self::jsonSuccess(null, 'Adjustment removed.');
                case 'upload_attachment':
                    if (!isset($_FILES['file'])) {
                        self::jsonError('No attachment file provided.', 400);
                    }
                    $fname = ErpService::uploadAttachment($_FILES['file']);
                    self::jsonRaw(['success' => true, 'filename' => $fname]);
                case 'save_document_customization':
                    $cType = strtolower(trim((string)($input['type'] ?? 'inv')));
                    $cScope = strtolower(trim((string)($input['scope'] ?? 'document')));
                    if (in_array($cScope, ['global', 'doc_type'], true)) {
                        RoleGuard::requireRole(['ADMIN'], true);
                    } elseif ($cType === 'po') {
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    } elseif (in_array($cType, ['cm', 'inv', 'quote', 'so'], true)) {
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    } else {
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    }
                    self::jsonSuccess(
                        ErpService::saveDocumentCustomization(
                            $conn,
                            $cType,
                            (int)($input['id'] ?? 0),
                            is_array($input['settings'] ?? null) ? $input['settings'] : [],
                            (string)($input['scope'] ?? 'document')
                        ),
                        'Document customization saved.'
                    );
                case 'reset_document_customization':
                    $cType = strtolower(trim((string)($input['type'] ?? 'inv')));
                    $section = strtolower(trim((string)($input['section'] ?? 'all')));
                    if ($section === 'global') {
                        RoleGuard::requireRole(['ADMIN'], true);
                    } elseif ($cType === 'po') {
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    } else {
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    }
                    self::jsonSuccess(
                        ErpService::resetDocumentCustomization(
                            $conn,
                            $cType,
                            (int)($input['id'] ?? 0),
                            (string)($input['section'] ?? 'all')
                        ),
                        'Document customization reset.'
                    );
                case 'email_document':
                    $cType = strtolower(trim((string)($input['type'] ?? 'inv')));
                    if ($cType === 'po') {
                        RoleGuard::requireRole(RoleGuard::PURCHASING_MANAGERS, true);
                    } elseif (in_array($cType, ['inv', 'cm', 'statement'], true)) {
                        RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, true);
                    } else {
                        RoleGuard::requireRole(RoleGuard::QUOTE_MANAGERS, true);
                    }
                    self::jsonSuccess(
                        ErpService::emailDocument(
                            $conn,
                            $cType,
                            (int)($input['id'] ?? 0),
                            (string)($input['to_email'] ?? ''),
                            (string)($input['subject'] ?? ''),
                            (string)($input['message'] ?? ''),
                            $isAgent
                        ),
                        'Document emailed successfully.'
                    );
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
                self::jsonError('ERP operation failed.', 500);
            }
            self::jsonError($e->getMessage() ?: 'ERP operation failed.', $httpCode);
        } catch (\Throwable $e) {
            error_log('ErpController error: ' . $e->getMessage());
            self::jsonError('ERP operation failed.', 500);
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
        } elseif ($type === 'statement') {
            RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, false);
        } elseif ($type === 'cm') {
            RoleGuard::requireRole(RoleGuard::INVOICE_MANAGERS, false);
        }

        $isAgent = (RoleGuard::currentRole() === 'EMPLOYEE');
        $download = isset($_GET['download']) && $_GET['download'] === '1';

        try {
            $conn = Connection::getConnection();
            $doc = ErpService::generateDocumentPdf($conn, $type, $id, $isAgent, [
                'from' => (string)($_GET['from'] ?? ''),
                'to'   => (string)($_GET['to'] ?? ''),
            ]);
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
            $httpCode = in_array($code, [403, 404], true) ? $code : 500;
            if ($httpCode >= 500) {
                error_log('ErpController::handlePdf error: ' . $e->getMessage());
                http_response_code(500);
                exit('Unable to render document PDF.');
            }
            http_response_code($httpCode);
            exit(htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
    }
}
