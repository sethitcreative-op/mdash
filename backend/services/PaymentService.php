<?php

namespace Mdash\Services;

use mysqli;

/**
 * Pure-PHP Payment Service Facade
 *
 * Delegates to focused sub-services while preserving the unified public static API:
 * - PaymentVaultGateService (schema, security gate, listing, reveal decryption, audit)
 * - PaymentChargeService (charge history, customer profiles, manual auth, receipts)
 * - PaymentImportExportService (PDF/CSV/XLSX import & CC/ACH form PDF export)
 */
class PaymentService
{
    public const PAYMENT_GATE_TTL = PaymentVaultGateService::PAYMENT_GATE_TTL;

    public static function ensurePaymentModuleSchema(mysqli $conn): void
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
    }

    public static function paymentExpSelectExpr(mysqli $conn, string $tableAlias = ''): string
    {
        return PaymentVaultGateService::paymentExpSelectExpr($conn, $tableAlias);
    }

    public static function getSecurityGateStatus(mysqli $conn): array
    {
        return PaymentVaultGateService::getSecurityGateStatus($conn);
    }

    public static function verifySecurityCode(mysqli $conn, string $code): array
    {
        return PaymentVaultGateService::verifySecurityCode($conn, $code);
    }

    public static function setOwnSecurityCode(mysqli $conn, string $loginPassword, string $newCode): array
    {
        return PaymentVaultGateService::setOwnSecurityCode($conn, $loginPassword, $newCode);
    }

    public static function lockSecurityGate(): void
    {
        PaymentVaultGateService::lockSecurityGate();
    }

    public static function requirePaymentGateUnlocked(mysqli $conn): void
    {
        PaymentVaultGateService::requirePaymentGateUnlocked($conn);
    }

    public static function logChargeActivity(mysqli $conn, array $entry): void
    {
        PaymentVaultGateService::logChargeActivity($conn, $entry);
    }

    public static function listPayments(mysqli $conn, string $q = '', string $status = 'All', string $mop = 'All', int $page = 1, int $limit = 25, int $customerId = 0): array
    {
        return PaymentVaultGateService::listPayments($conn, $q, $status, $mop, $page, $limit, $customerId);
    }

    public static function getPaymentMethodById(mysqli $conn, int $payId): ?array
    {
        return PaymentVaultGateService::getPaymentMethodById($conn, $payId);
    }

    public static function revealPayment(mysqli $conn, int $payId, string $password): array
    {
        return PaymentVaultGateService::revealPayment($conn, $payId, $password);
    }

    public static function getDetailedChargeHistory(
        mysqli $conn,
        int $customerId,
        int $payId = 0,
        string $last4 = '',
        string $q = '',
        string $status = 'All',
        string $startDate = '',
        string $endDate = '',
        string $docType = 'All'
    ): array {
        return PaymentChargeService::getDetailedChargeHistory($conn, $customerId, $payId, $last4, $q, $status, $startDate, $endDate, $docType);
    }

    public static function getCustomerPaymentProfile(mysqli $conn, int $customerId): ?array
    {
        return PaymentChargeService::getCustomerPaymentProfile($conn, $customerId);
    }

    public static function processManualAuthorization(mysqli $conn, array $input): array
    {
        return PaymentChargeService::processManualAuthorization($conn, $input);
    }

    public static function recordManualTransaction(mysqli $conn, array $input): array
    {
        return PaymentChargeService::recordManualTransaction($conn, $input);
    }

    public static function buildReceiptPdfForProcessTracker(mysqli $conn, int $procTrackerId): array
    {
        return PaymentChargeService::buildReceiptPdfForProcessTracker($conn, $procTrackerId);
    }

    public static function sendChargeReceiptEmail(
        mysqli $conn,
        int $procTrackerId,
        string $toEmail = '',
        string $ccEmails = '',
        string $subject = '',
        string $message = ''
    ): array {
        return PaymentChargeService::sendChargeReceiptEmail($conn, $procTrackerId, $toEmail, $ccEmails, $subject, $message);
    }

    public static function parseImportFile(mysqli $conn, array $file, int $customerId = 0): array
    {
        return PaymentImportExportService::parseImportFile($conn, $file, $customerId);
    }

    public static function commitImportedPayments(mysqli $conn, array $records): array
    {
        return PaymentImportExportService::commitImportedPayments($conn, $records);
    }

    public static function buildImportTemplateCsv(): string
    {
        return PaymentImportExportService::buildImportTemplateCsv();
    }

    public static function buildPaymentAuthFormPdfFromPayId(mysqli $conn, int $payId, bool $includeFull = false): array
    {
        return PaymentImportExportService::buildPaymentAuthFormPdfFromPayId($conn, $payId, $includeFull);
    }

    public static function buildPaymentAuthFormPdfFromInput(mysqli $conn, array $input): array
    {
        return PaymentImportExportService::buildPaymentAuthFormPdfFromInput($conn, $input);
    }

    public static function listNotes(mysqli $conn, int $payId): array
    {
        return PaymentMethodMutationService::listNotes($conn, $payId);
    }

    public static function addNote(mysqli $conn, int $payId, int $userId, string $noteText): void
    {
        PaymentMethodMutationService::addNote($conn, $payId, $userId, $noteText);
    }

    public static function addPayments(mysqli $conn, array $input): array
    {
        return PaymentMethodMutationService::addPayments($conn, $input);
    }

    public static function updatePayment(mysqli $conn, array $input): array
    {
        return PaymentMethodMutationService::updatePayment($conn, $input);
    }

    public static function deletePayment(mysqli $conn, string $payIdRaw): array
    {
        return PaymentMethodMutationService::deletePayment($conn, $payIdRaw);
    }

    public static function handleBulkPasswordReset(mysqli $conn, string $action, array $input): array
    {
        return PaymentMethodMutationService::handleBulkPasswordReset($conn, $action, $input);
    }

    public static function getCardValidatorConfig(mysqli $conn): array
    {
        return CardValidatorService::getPublicConfig($conn);
    }

    public static function saveCardValidatorConfig(
        mysqli $conn,
        ?string $apiKey = null,
        ?bool $blockTestCards = null,
        ?bool $blockHighRisk = null
    ): array {
        return CardValidatorService::saveConfig($conn, $apiKey, $blockTestCards, $blockHighRisk);
    }

    public static function validateCard(mysqli $conn, string $cardNumber, string $expiryRaw = '', array $options = []): array
    {
        return CardValidatorService::validateCard($conn, $cardNumber, $expiryRaw, $options);
    }

    public static function validateStoredPaymentMethod(
        mysqli $conn,
        array $paymentRow,
        string $overrideExpiry = '',
        array $options = []
    ): ?array {
        return CardValidatorService::validateStoredPaymentMethod($conn, $paymentRow, $overrideExpiry, $options);
    }
}
