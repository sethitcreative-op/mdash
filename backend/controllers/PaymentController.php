<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\PaymentService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Payments Controller (/api/payments & /table_settings/check_password.php)
 */
class PaymentController extends BaseController
{
    public static function handle(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input = $method === 'POST' ? self::readJsonOrPost() : $_GET;
        $action = strtolower(trim((string)($_GET['action'] ?? $input['action'] ?? 'list')));

        $delegated = [
            'reveal'              => 'handleReveal',
            'bulk_password_reset' => 'handleBulkPasswordReset',
            'notes'               => 'handleNotes',
            'add_note'            => 'handleAddNote',
            'add'                 => 'handleAdd',
            'update'              => 'handleUpdate',
            'delete'              => 'handleDelete',
            'charge_history'      => 'handleChargeHistory',
        ];
        if (isset($delegated[$action])) {
            $handler = $delegated[$action];
            self::{$handler}();
            return;
        }

        try {
            $conn = Connection::getConnection();

            // Security Gate Actions (accessible before unlocking)
            if ($action === 'security_status' && $method === 'GET') {
                self::jsonSuccess(PaymentService::getSecurityGateStatus($conn));
            }
            if ($action === 'verify_security_code') {
                self::requirePost();
                verify_csrf_token();
                $res = PaymentService::verifySecurityCode($conn, (string)($input['code'] ?? ''));
                $code = (int)($res['code'] ?? 200);
                unset($res['code']);
                self::jsonRaw($res, $code);
            }
            if ($action === 'set_security_code') {
                self::requirePost();
                verify_csrf_token();
                $res = PaymentService::setOwnSecurityCode(
                    $conn,
                    (string)($input['login_password'] ?? ''),
                    (string)($input['new_code'] ?? '')
                );
                $code = (int)($res['code'] ?? 200);
                unset($res['code']);
                self::jsonRaw($res, $code);
            }
            if ($action === 'lock_gate') {
                self::requirePost();
                verify_csrf_token();
                PaymentService::lockSecurityGate();
                self::jsonSuccess(['unlocked' => false], 'Payments vault locked.');
            }

            // All remaining Payment Module actions require an unlocked personal security gate
            PaymentService::requirePaymentGateUnlocked($conn);

            if ($method === 'GET') {
                switch ($action) {
                    case 'list':
                        $data = PaymentService::listPayments(
                            $conn,
                            (string)($_GET['q'] ?? ''),
                            (string)($_GET['status'] ?? 'All'),
                            (string)($_GET['mop'] ?? 'All'),
                            (int)($_GET['page'] ?? 1),
                            (int)($_GET['limit'] ?? 25),
                            (int)($_GET['customer_id'] ?? 0)
                        );
                        self::jsonSuccess($data);

                    case 'customer_profile':
                        $profile = PaymentService::getCustomerPaymentProfile($conn, (int)($_GET['customer_id'] ?? 0));
                        if (!$profile) {
                            self::jsonError('Customer not found.', 404);
                        }
                        self::jsonSuccess($profile);

                    case 'method_detail':
                        $methodRow = PaymentService::getPaymentMethodById($conn, (int)($_GET['pay_id'] ?? 0));
                        if (!$methodRow) {
                            self::jsonError('Payment method not found.', 404);
                        }
                        self::jsonSuccess($methodRow);

                    case 'receipt_pdf':
                        $pdf = PaymentService::buildReceiptPdfForProcessTracker($conn, (int)($_GET['proc_trackerid'] ?? 0));
                        $download = isset($_GET['download']) && $_GET['download'] === '1';
                        self::streamPdf($pdf['binary'], $pdf['filename'], $download);
                        exit;

                    case 'export_auth_form':
                        $includeFull = isset($_GET['include_full']) && $_GET['include_full'] === '1';
                        $pdf = PaymentService::buildPaymentAuthFormPdfFromPayId($conn, (int)($_GET['pay_id'] ?? 0), $includeFull);
                        $download = isset($_GET['download']) && $_GET['download'] === '1';
                        self::streamPdf($pdf['binary'], $pdf['filename'], $download);
                        exit;

                    case 'import_template':
                        $csv = PaymentService::buildImportTemplateCsv();
                        while (ob_get_level() > 0) {
                            @ob_end_clean();
                        }
                        header('Content-Type: text/csv; charset=UTF-8');
                        header('Content-Disposition: attachment; filename="cc_ach_import_template.csv"');
                        header('Content-Length: ' . strlen($csv));
                        echo $csv;
                        exit;

                    case 'validator_config':
                        self::jsonSuccess(PaymentService::getCardValidatorConfig($conn));

                    default:
                        self::jsonError('Unsupported payment GET action.', 400);
                }
            }

            verify_csrf_token();

            switch ($action) {
                case 'manual_authorization':
                    $res = PaymentService::processManualAuthorization($conn, $input);
                    self::jsonSuccess($res, 'Manual authorization processed.');

                case 'resend_receipt_email':
                    $res = PaymentService::sendChargeReceiptEmail(
                        $conn,
                        (int)($input['proc_trackerid'] ?? 0),
                        (string)($input['recipient_email'] ?? ''),
                        (string)($input['cc_emails'] ?? ''),
                        (string)($input['email_subject'] ?? ''),
                        (string)($input['email_message'] ?? '')
                    );
                    self::jsonSuccess($res, 'Receipt and invoice emailed successfully.');

                case 'import_parse':
                    if (!isset($_FILES['file'])) {
                        self::jsonError('Please choose a PDF, CSV, or XLSX file to import.', 400);
                    }
                    $rows = PaymentService::parseImportFile($conn, $_FILES['file'], (int)($input['customer_id'] ?? 0));
                    self::jsonSuccess(['rows' => $rows], 'File parsed successfully.');

                case 'import_commit':
                    $records = is_array($input['records'] ?? null) ? $input['records'] : [];
                    $res = PaymentService::commitImportedPayments($conn, $records);
                    self::jsonSuccess($res, "Imported {$res['imported_count']} payment method(s).");

                case 'export_auth_form':
                    $payId = (int)($input['pay_id'] ?? 0);
                    $pdf = $payId > 0 && empty($input['ccnum']) && empty($input['acc_num']) && empty($input['modeofpayment'])
                        ? PaymentService::buildPaymentAuthFormPdfFromPayId($conn, $payId, !empty($input['include_full']))
                        : PaymentService::buildPaymentAuthFormPdfFromInput($conn, $input);
                    self::streamPdf($pdf['binary'], $pdf['filename'], true);
                    exit;

                case 'validate_card':
                    $res = self::runCardValidationAction($conn, $input);
                    self::jsonSuccess($res, !empty($res['is_valid']) ? 'Card validated successfully.' : 'Card validation completed with warnings.');

                case 'save_validator_config':
                    RoleGuard::requireRole(['ADMIN'], true);
                    $apiKeyParam = array_key_exists('api_key', $input) ? (string)$input['api_key'] : null;
                    $blockTestParam = array_key_exists('block_test_cards', $input)
                        ? filter_var($input['block_test_cards'], FILTER_VALIDATE_BOOLEAN)
                        : null;
                    $blockHighRiskParam = array_key_exists('block_high_risk', $input)
                        ? filter_var($input['block_high_risk'], FILTER_VALIDATE_BOOLEAN)
                        : null;
                    $cfg = PaymentService::saveCardValidatorConfig($conn, $apiKeyParam, $blockTestParam, $blockHighRiskParam);
                    self::jsonSuccess($cfg, 'Card Validator settings saved.');

                default:
                    self::jsonError('Unsupported payment POST action.', 400);
            }
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404, 409, 423, 429], true) ? $code : 500;
            if ($httpCode >= 500) {
                error_log('PaymentController error: ' . $e->getMessage());
            }
            self::jsonError($e->getMessage() ?: 'Payment operation failed.', $httpCode);
        } catch (\Throwable $e) {
            error_log('PaymentController error: ' . $e->getMessage());
            self::jsonError('Unable to process payment request.', 500);
        }
    }

    public static function handleReveal(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
        self::requirePost();
        verify_csrf_token();

        $input = self::readJsonOrPost();
        $payId = (int)($input['pay_id'] ?? 0);
        $password = (string)($input['password'] ?? '');

        if ($payId <= 0 || $password === '') {
            self::jsonError('Payment ID and password are required.', 400);
        }

        try {
            $conn = Connection::getConnection();
            PaymentService::requirePaymentGateUnlocked($conn);
            $res = PaymentService::revealPayment($conn, $payId, $password);
            $code = (int)($res['code'] ?? 200);
            unset($res['code']);
            self::jsonRaw($res, $code);
        } catch (\Throwable $e) {
            error_log('PaymentController::handleReveal error: ' . $e->getMessage());
            self::jsonError('Unable to verify vault password.', 500);
        }
    }

    public static function handleNotes(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
        try {
            $conn = Connection::getConnection();
            PaymentService::requirePaymentGateUnlocked($conn);
            $notes = PaymentService::listNotes($conn, (int)($_GET['pay_id'] ?? 0));
            self::jsonRaw(['success' => true, 'notes' => $notes, 'data' => ['notes' => $notes]]);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            self::jsonError($e->getMessage(), in_array($code, [400, 403, 404, 423, 429], true) ? $code : 500);
        } catch (\Throwable $e) {
            error_log('PaymentController::handleNotes error: ' . $e->getMessage());
            self::jsonError('Failed to load payment notes.', 500);
        }
    }

    public static function handleAddNote(): void
    {
        self::runGateProtectedPost(static function (\mysqli $conn, array $input): array {
            PaymentService::addNote(
                $conn,
                (int)($input['pay_id'] ?? 0),
                (int)($_SESSION['user_id'] ?? 0),
                (string)($input['notes'] ?? '')
            );
            return ['success' => true, 'message' => 'Note added successfully'];
        }, 'Failed to save payment note.');
    }

    public static function handleAdd(): void
    {
        self::runGateProtectedPost(static fn(\mysqli $conn, array $input): array => PaymentService::addPayments($conn, $input), 'Server error while registering payment method.');
    }

    public static function handleUpdate(): void
    {
        self::runGateProtectedPost(static fn(\mysqli $conn, array $input): array => PaymentService::updatePayment($conn, $input), 'Server error while updating payment.');
    }

    public static function handleDelete(): void
    {
        self::runGateProtectedPost(static fn(\mysqli $conn, array $input): array => PaymentService::deletePayment($conn, (string)($input['pay_id'] ?? '')), 'Server error occurred.');
    }

    public static function handleChargeHistory(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
        try {
            $conn = Connection::getConnection();
            PaymentService::requirePaymentGateUnlocked($conn);
            $customerId = (int)($_GET['customer_id'] ?? 0);
            $payId = (int)($_GET['pay_id'] ?? 0);
            if ($customerId <= 0 && $payId <= 0) {
                self::jsonError('Valid customer_id or pay_id is required.', 400);
            }
            $data = PaymentService::getDetailedChargeHistory(
                $conn,
                $customerId,
                $payId,
                (string)($_GET['last4'] ?? ''),
                (string)($_GET['q'] ?? ''),
                (string)($_GET['status'] ?? 'All'),
                (string)($_GET['start_date'] ?? ''),
                (string)($_GET['end_date'] ?? ''),
                (string)($_GET['doc_type'] ?? 'All')
            );
            self::jsonRaw([
                'success'    => true,
                'data'       => $data,
                'history'    => $data['history'],
                'audit_logs' => $data['audit_logs'],
                'summary'    => $data['summary'],
            ]);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            self::jsonError($e->getMessage(), in_array($code, [400, 403, 404, 423, 429], true) ? $code : 500);
        } catch (\Throwable $e) {
            error_log('PaymentController::handleChargeHistory error: ' . $e->getMessage());
            self::jsonError('Error fetching charge history.', 500);
        }
    }

    public static function handleBulkPasswordReset(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
        self::requirePost();
        verify_csrf_token();

        $input = self::readJsonOrPost();
        $stepAction = trim((string)($input['action'] ?? ''));

        try {
            $conn = Connection::getConnection();
            $res = PaymentService::handleBulkPasswordReset($conn, $stepAction, $input);
            $code = (int)($res['code'] ?? 200);
            unset($res['code']);
            self::jsonRaw($res, $code);
        } catch (\Throwable $e) {
            error_log('PaymentController::handleBulkPasswordReset error: ' . $e->getMessage());
            self::jsonError('Server error during bulk password reset.', 500);
        }
    }

    private static function runGateProtectedPost(callable $fn, string $fallbackError): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
        self::requirePost();
        verify_csrf_token();

        $input = self::readJsonOrPost();
        try {
            $conn = Connection::getConnection();
            PaymentService::requirePaymentGateUnlocked($conn);
            self::jsonRaw($fn($conn, $input));
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpCode = in_array($code, [400, 403, 404, 409, 423, 429], true) ? $code : 500;
            if ($httpCode >= 500) {
                error_log('PaymentController error: ' . $e->getMessage());
            }
            self::jsonError($httpCode >= 500 ? $fallbackError : $e->getMessage(), $httpCode);
        } catch (\Throwable $e) {
            error_log('PaymentController error: ' . $e->getMessage());
            self::jsonError($fallbackError, 500);
        }
    }

    private static function streamPdf(string $binary, string $filename, bool $download): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        $safeName = str_replace(['"', "\r", "\n"], '', $filename);
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $safeName . '"');
        header('Content-Length: ' . strlen($binary));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $binary;
    }

    private static function runCardValidationAction(\mysqli $conn, array $input): array
    {
        $payId = (int)($input['pay_id'] ?? 0);
        $ccnum = trim((string)($input['ccnum'] ?? ''));
        $expiration = trim((string)($input['expiration'] ?? ''));
        $forceRefresh = !empty($input['force_refresh']);

        if ($ccnum !== '') {
            $customerId = (int)($input['customer_id'] ?? 0);
            if ($payId > 0 && $customerId <= 0) {
                $existing = Connection::fetchOne($conn, 'SELECT customer_id FROM payment WHERE pay_id = ? LIMIT 1', 'i', [$payId]);
                $customerId = (int)($existing['customer_id'] ?? 0);
            }
            return PaymentService::validateCard($conn, $ccnum, $expiration, [
                'pay_id'        => $payId,
                'customer_id'   => $customerId,
                'force_refresh' => $forceRefresh,
                'log_activity'  => true,
                'require_valid' => false,
            ]);
        }

        if ($payId <= 0) {
            throw new \InvalidArgumentException('Please enter a card number or select a saved card to validate.');
        }

        $row = Connection::fetchOne($conn, 'SELECT * FROM payment WHERE pay_id = ? LIMIT 1', 'i', [$payId]);
        if (!$row) {
            throw new \RuntimeException('Payment method not found.', 404);
        }
        if (strtoupper(trim((string)($row['customer_mop'] ?? ''))) !== 'CREDIT CARD') {
            throw new \InvalidArgumentException('Card Validator only applies to Credit Card payment methods.');
        }

        $res = PaymentService::validateStoredPaymentMethod($conn, $row, $expiration, [
            'force_refresh' => $forceRefresh,
            'log_activity'  => true,
            'require_valid' => false,
        ]);
        if ($res === null) {
            throw new \InvalidArgumentException('No full card number is stored for this legacy record. Enter the full card number to validate.');
        }
        return $res;
    }
}
