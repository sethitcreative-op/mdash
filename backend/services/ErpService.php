<?php

namespace Mdash\Services;

use mysqli;

/**
 * Pure-PHP OneUp ERP Service Facade
 *
 * Preserves all public static ErpService entrypoints while delegating to focused services:
 * - ErpDirectoryService (summary, customers/vendors/products/inventory, command search, maps & shared helpers)
 * - ErpQuoteSalesService (quotes, sales orders, verification workflow & invoice conversion)
 * - ErpInvoiceService (invoices, payment verification, cancellation & tracker sync)
 * - ErpPurchasingService (purchase orders, receiving notes & AP bill payments)
 * - ErpDocumentService (PDF rendering, template customization & document email delivery)
 */
class ErpService
{
    public static function isSchemaReady(mysqli $conn): bool
    {
        return ErpDirectoryService::isSchemaReady($conn);
    }

    public static function isV2SchemaReady(mysqli $conn): bool
    {
        return ErpDirectoryService::isV2SchemaReady($conn);
    }

    public static function getSummary(mysqli $conn, string $role = ''): array
    {
        return ErpDirectoryService::getSummary($conn, $role);
    }

    public static function listCustomers(mysqli $conn, string $q = '', string $stage = 'All'): array
    {
        return ErpDirectoryService::listCustomers($conn, $q, $stage);
    }

    public static function getCustomerDetail(mysqli $conn, int $id): ?array
    {
        return ErpDirectoryService::getCustomerDetail($conn, $id);
    }

    public static function listVendors(mysqli $conn, string $q = ''): array
    {
        return ErpDirectoryService::listVendors($conn, $q);
    }

    public static function saveVendor(mysqli $conn, array $input): array
    {
        return ErpDirectoryService::saveVendor($conn, $input);
    }

    public static function listProductCategories(mysqli $conn): array
    {
        return ErpDirectoryService::listProductCategories($conn);
    }

    public static function listProducts(mysqli $conn, string $q = '', bool $includeCost = true, string $category = '', int $limit = 500): array
    {
        return ErpDirectoryService::listProducts($conn, $q, $includeCost, $category, $limit);
    }

    public static function saveProduct(mysqli $conn, array $input): array
    {
        return ErpDirectoryService::saveProduct($conn, $input);
    }

    public static function parseProductImport(mysqli $conn, array $file, int $sheetIndex = 0): array
    {
        return ProductImportService::parseImportFile($conn, $file, $sheetIndex);
    }

    public static function commitProductImport(mysqli $conn, array $records, string $duplicateMode = 'skip'): array
    {
        return ProductImportService::commitImportedProducts($conn, $records, $duplicateMode);
    }

    public static function buildProductImportTemplateCsv(): string
    {
        return ProductImportService::buildImportTemplateCsv();
    }

    public static function exportProducts(
        mysqli $conn,
        string $q = '',
        bool $includeCost = true,
        string $category = '',
        string $format = 'xlsx'
    ): void {
        ProductExportService::streamExport($conn, $q, $includeCost, $category, $format);
    }

    public static function saveInventoryItem(mysqli $conn, array $input): array
    {
        return ErpDirectoryService::saveInventoryItem($conn, $input);
    }

    public static function uploadAttachment(array $file): string
    {
        return ErpDirectoryService::uploadAttachment($file);
    }

    public static function commandSearch(mysqli $conn, string $q = '', string $role = ''): array
    {
        return ErpDirectoryService::commandSearch($conn, $q, $role);
    }

    public static function insertDocumentItems(mysqli $conn, string $table, string $fkCol, int $parentId, array $items): void
    {
        ErpDirectoryService::insertDocumentItems($conn, $table, $fkCol, $parentId, $items);
    }

    public static function computeTotals(array $items, float $discRate): array
    {
        return ErpDirectoryService::computeTotals($items, $discRate);
    }

    public static function getMapsConfig(mysqli $conn): array
    {
        return ErpDirectoryService::getMapsConfig($conn);
    }

    public static function saveMapsConfig(mysqli $conn, string $apiKey, string $provider = ''): array
    {
        return ErpDirectoryService::saveMapsConfig($conn, $apiKey, $provider);
    }

    public static function geocodeAutocomplete(mysqli $conn, string $query): array
    {
        return ErpDirectoryService::geocodeAutocomplete($conn, $query);
    }

    public static function listQuotes(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        return ErpQuoteSalesService::listQuotes($conn, $q, $status);
    }

    public static function getQuoteDetail(mysqli $conn, int $id): ?array
    {
        return ErpQuoteSalesService::getQuoteDetail($conn, $id);
    }

    public static function saveQuote(mysqli $conn, array $input): array
    {
        return ErpQuoteSalesService::saveQuote($conn, $input);
    }

    public static function convertQuoteToSalesOrder(mysqli $conn, int $quoteId): array
    {
        return ErpQuoteSalesService::convertQuoteToSalesOrder($conn, $quoteId);
    }

    public static function sanitizeSoCreditPlan(array $raw, float $orderTotal): array
    {
        return ErpQuoteSalesService::sanitizeSoCreditPlan($raw, $orderTotal);
    }

    public static function listSalesOrders(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        return ErpQuoteSalesService::listSalesOrders($conn, $q, $status);
    }

    public static function getSalesOrderDetail(mysqli $conn, int $id): ?array
    {
        return ErpQuoteSalesService::getSalesOrderDetail($conn, $id);
    }

    public static function saveSalesOrder(mysqli $conn, array $input, string $actorRole = 'ADMIN'): array
    {
        return ErpQuoteSalesService::saveSalesOrder($conn, $input, $actorRole);
    }

    public static function submitSalesOrder(mysqli $conn, int $soId): array
    {
        return ErpQuoteSalesService::submitSalesOrder($conn, $soId);
    }

    public static function verifySalesOrder(mysqli $conn, int $soId, string $decision = 'verify', string $notes = ''): array
    {
        return ErpQuoteSalesService::verifySalesOrder($conn, $soId, $decision, $notes);
    }

    public static function requestSalesOrderCancellation(mysqli $conn, int $soId, string $reason): array
    {
        return ErpQuoteSalesService::requestSalesOrderCancellation($conn, $soId, $reason);
    }

    public static function respondCancelRequest(mysqli $conn, int $soId, string $decision, string $notes = ''): array
    {
        return ErpQuoteSalesService::respondCancelRequest($conn, $soId, $decision, $notes);
    }

    public static function listConvertibleSalesOrders(mysqli $conn, string $after = '', string $before = '', int $customerId = 0): array
    {
        return ErpQuoteSalesService::listConvertibleSalesOrders($conn, $after, $before, $customerId);
    }

    public static function convertSalesOrders(mysqli $conn, array $soIds, string $convDate = '', array $creditPlans = []): array
    {
        return ErpQuoteSalesService::convertSalesOrders($conn, $soIds, $convDate, $creditPlans);
    }

    public static function listInvoices(mysqli $conn, string $bucket = 'all', string $q = '', bool $verifiedOnly = false): array
    {
        return ErpInvoiceService::listInvoices($conn, $bucket, $q, $verifiedOnly);
    }

    public static function getInvoiceDetail(mysqli $conn, int $id, bool $verifiedOnly = false): ?array
    {
        return ErpInvoiceService::getInvoiceDetail($conn, $id, $verifiedOnly);
    }

    public static function parseLegacyInvoicePdf(mysqli $conn, int $erpInvoiceId): array
    {
        return ErpInvoiceService::parseLegacyInvoicePdf($conn, $erpInvoiceId);
    }

    public static function importLegacyInvoiceData(mysqli $conn, int $erpInvoiceId, array $input): array
    {
        return ErpInvoiceService::importLegacyInvoiceData($conn, $erpInvoiceId, $input);
    }

    public static function saveInvoice(mysqli $conn, array $input): array
    {
        return ErpInvoiceService::saveInvoice($conn, $input);
    }

    public static function verifyInvoicePaid(
        mysqli $conn,
        int $invoiceId,
        string $paymentMethod = '',
        string $notes = '',
        string $paymentRef = '',
        array $emailOptions = [],
        string $paidDate = ''
    ): array {
        return ErpInvoiceService::verifyInvoicePaid($conn, $invoiceId, $paymentMethod, $notes, $paymentRef, $emailOptions, $paidDate);
    }

    public static function previewBulkInvoiceStatus(mysqli $conn, array $input): array
    {
        return ErpInvoiceService::previewBulkInvoiceStatus($conn, $input);
    }

    public static function bulkUpdateInvoiceStatus(mysqli $conn, array $input): array
    {
        return ErpInvoiceService::bulkUpdateInvoiceStatus($conn, $input);
    }

    public static function cancelInvoice(mysqli $conn, int $invoiceId, string $reason): array
    {
        return ErpInvoiceService::cancelInvoice($conn, $invoiceId, $reason);
    }

    public static function updateInvoiceTracking(
        mysqli $conn,
        int $invoiceId,
        string $deliveryStatus,
        string $trackingNumber = ''
    ): array {
        return ErpInvoiceService::updateInvoiceTracking($conn, $invoiceId, $deliveryStatus, $trackingNumber);
    }

    public static function normalizeInvoiceNoKey(string $invNo): string
    {
        return ErpInvoiceService::normalizeInvoiceNoKey($invNo);
    }

    public static function ensureTrackerLinkSchema(mysqli $conn): void
    {
        ErpInvoiceService::ensureTrackerLinkSchema($conn);
    }

    public static function syncMissingInvoicesToTracker(mysqli $conn): void
    {
        ErpInvoiceService::syncMissingInvoicesToTracker($conn);
    }

    public static function syncMissingTrackerInvoicesToErp(mysqli $conn): int
    {
        return ErpInvoiceService::syncMissingTrackerInvoicesToErp($conn);
    }

    public static function syncInvoiceStatusFromTracker(
        mysqli $conn,
        string $invoiceNo,
        string $newStatus,
        int $customerId = 0,
        ?int $erpInvoiceId = 0,
        int $trackerId = 0
    ): array {
        return ErpInvoiceService::syncInvoiceStatusFromTracker($conn, $invoiceNo, $newStatus, $customerId, (int)($erpInvoiceId ?? 0), $trackerId);
    }

    public static function listPurchaseOrders(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        return ErpPurchasingService::listPurchaseOrders($conn, $q, $status);
    }

    public static function getPurchaseOrderDetail(mysqli $conn, int $id): ?array
    {
        return ErpPurchasingService::getPurchaseOrderDetail($conn, $id);
    }

    public static function savePurchaseOrder(mysqli $conn, array $input): array
    {
        return ErpPurchasingService::savePurchaseOrder($conn, $input);
    }

    public static function receivePurchaseOrder(mysqli $conn, int $poId, string $supInv, string $receiveDate, string $notes = ''): array
    {
        return ErpPurchasingService::receivePurchaseOrder($conn, $poId, $supInv, $receiveDate, $notes);
    }

    public static function listReceivingNotes(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        return ErpPurchasingService::listReceivingNotes($conn, $q, $status);
    }

    public static function markReceivingNoteBilled(mysqli $conn, int $rnId): bool
    {
        return ErpPurchasingService::markReceivingNoteBilled($conn, $rnId);
    }

    public static function markReceivingNotePayment(mysqli $conn, array $input): array
    {
        return ErpPurchasingService::markReceivingNotePayment($conn, $input);
    }

    public static function generateDocumentPdf(mysqli $conn, string $type, int $id, bool $verifiedOnly = false, array $params = []): array
    {
        return ErpDocumentService::generateDocumentPdf($conn, $type, $id, $verifiedOnly, $params);
    }

    public static function defaultDocumentCustomization(string $docType, ?array $company = null): array
    {
        return ErpDocumentService::defaultDocumentCustomization($docType, $company);
    }

    public static function getDocumentCustomization(mysqli $conn, string $docType, int $docId, bool $includeDocument = true, bool $verifiedOnly = false): array
    {
        return ErpDocumentService::getDocumentCustomization($conn, $docType, $docId, $includeDocument, $verifiedOnly);
    }

    public static function saveDocumentCustomization(mysqli $conn, string $docType, int $docId, array $settings, string $scope = 'document'): array
    {
        return ErpDocumentService::saveDocumentCustomization($conn, $docType, $docId, $settings, $scope);
    }

    public static function resetDocumentCustomization(mysqli $conn, string $docType, int $docId, string $section = 'all'): array
    {
        return ErpDocumentService::resetDocumentCustomization($conn, $docType, $docId, $section);
    }

    public static function emailDocument(mysqli $conn, string $docType, int $docId, string $toEmail, string $subject, string $message, bool $verifiedOnly = false): array
    {
        return ErpDocumentService::emailDocument($conn, $docType, $docId, $toEmail, $subject, $message, $verifiedOnly);
    }
}
