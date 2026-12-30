<?php

namespace Mdash\Services;

use DateTimeImmutable;
use DateTimeZone;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';

/**
 * Payment Method CRUD, Notes, and Bulk Vault Password Reset Service
 */
class PaymentMethodMutationService
{
    private const ALLOWED_MODES = ['ACH', 'CHEQUE', 'CREDIT CARD', 'ACH CHEQUE', 'COD'];
    private const ALLOWED_STATUSES = [
        'AVAILABLE', 'ON-HOLD', 'CANCELLED', 'TEMPORARY', 'ONE-TIME PAYMENT', 'EXPIRED', 'DECLINED', 'INACTIVE',
    ];
    private const ALLOWED_TERMS = [
        'NET 30', 'NET 15', 'NET 10', 'NET 7', 'NET 60', 'AUTOPAY ON DUE', 'AUTOPAY COD', 'CC', 'ACH', 'COD', 'PREPAID',
    ];

    public static function listNotes(mysqli $conn, int $payId): array
    {
        if ($payId <= 0) {
            throw new \InvalidArgumentException('Payment ID required');
        }

        $rows = Connection::fetchAll(
            $conn,
            "SELECT pn.notes_id, pn.pay_id, pn.user_id, pn.notes, pn.date,
                    u.emp_name AS user_name, u.photo AS user_photo
             FROM payment_notes pn
             LEFT JOIN user u ON pn.user_id = u.emp_id
             WHERE pn.pay_id = ?
             ORDER BY pn.date ASC",
            'i',
            [$payId]
        );

        $currentUserId = (int)($_SESSION['user_id'] ?? 0);
        $notes = [];
        foreach ($rows as $row) {
            $notes[] = [
                'notes_id'   => $row['notes_id'],
                'pay_id'     => $row['pay_id'],
                'user_id'    => $row['user_id'],
                'notes'      => $row['notes'],
                'date'       => $row['date'],
                'user_name'  => $row['user_name'] ?? 'Unknown User',
                'user_photo' => $row['user_photo'] ?? 'default.png',
                'is_mine'    => ((int)$row['user_id'] === $currentUserId),
            ];
        }
        return $notes;
    }

    public static function addNote(mysqli $conn, int $payId, int $userId, string $noteText): void
    {
        if ($payId <= 0) {
            throw new \InvalidArgumentException('Payment ID required');
        }
        $clean = trim($noteText);
        if ($clean === '') {
            throw new \InvalidArgumentException('Note cannot be empty');
        }

        Connection::execute(
            $conn,
            'INSERT INTO payment_notes (pay_id, user_id, notes, date) VALUES (?, ?, ?, NOW())',
            'iis',
            [$payId, $userId, $clean]
        );
    }

    public static function addPayments(mysqli $conn, array $input): array
    {
        $customerId = filter_var($input['customer_pay_id'] ?? null, FILTER_VALIDATE_INT);
        $globalMop = normalize_upper((string)($input['modeofpayment'] ?? ''));
        $status = normalize_upper((string)($input['status'] ?? ''));
        $paymentTerms = normalize_upper((string)($input['payment_terms'] ?? ''));

        if (!$customerId || $customerId <= 0) {
            throw new \InvalidArgumentException('Customer ID is required.');
        }
        if ($globalMop === '' || !in_array($globalMop, self::ALLOWED_MODES, true)) {
            throw new \InvalidArgumentException('Invalid mode of payment.');
        }
        if ($paymentTerms === '' || !in_array($paymentTerms, self::ALLOWED_TERMS, true)) {
            throw new \InvalidArgumentException('Invalid payment terms.');
        }
        if ($status === '' || !in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid payment status.');
        }

        $ccnums = self::toArray($input['ccnum'] ?? []);
        $expirations = self::toArray($input['expiration'] ?? []);
        $cardNames = self::toArray($input['card_name'] ?? []);
        $ccDates = self::toArray($input['cc_date'] ?? []);
        $ccBillingAddrs = self::toArray($input['cc_billing_address'] ?? []);

        $accNums = self::toArray($input['acc_num'] ?? []);
        $routingNums = self::toArray($input['routing_number'] ?? []);
        $bankNames = self::toArray($input['bank_name'] ?? []);
        $achDates = self::toArray($input['ach_date'] ?? []);
        $nameOnBanks = self::toArray($input['name_on_bank'] ?? []);
        $bankBillingAddrs = self::toArray($input['bank_billing_address'] ?? []);

        $paymentsToProcess = [];

        $ccCount = max(count($ccnums), 1);
        for ($i = 0; $i < $ccCount; $i++) {
            $cc = trim((string)($ccnums[$i] ?? ''));
            if ($cc !== '') {
                $paymentsToProcess[] = [
                    'type'                 => 'CREDIT CARD',
                    'mop'                  => 'CREDIT CARD',
                    'cc_num'               => $cc,
                    'expiration'           => trim((string)($expirations[$i] ?? '')),
                    'card_name'            => normalize_upper((string)($cardNames[$i] ?? '')),
                    'cc_billing_address'   => normalize_upper((string)($ccBillingAddrs[$i] ?? '')),
                    'payment_date'         => trim((string)($ccDates[$i] ?? '')),
                    'acc_num'              => '',
                    'routing_number'       => '',
                    'bank_name'            => '',
                    'name_on_bank'         => '',
                    'bank_billing_address' => '',
                ];
            }
        }

        $bankMop = in_array($globalMop, ['ACH', 'CHEQUE', 'ACH CHEQUE', 'COD'], true) ? $globalMop : 'ACH';
        $achCount = max(count($accNums), count($routingNums), 1);
        for ($i = 0; $i < $achCount; $i++) {
            $acc = trim((string)($accNums[$i] ?? ''));
            $route = trim((string)($routingNums[$i] ?? ''));
            $bname = normalize_upper((string)($bankNames[$i] ?? ''));
            if ($acc !== '' || $route !== '' || $bname !== '' || ($i === 0 && $bankMop === 'COD')) {
                $paymentsToProcess[] = [
                    'type'                 => 'BANK',
                    'mop'                  => $bankMop,
                    'cc_num'               => '',
                    'expiration'           => '',
                    'card_name'            => '',
                    'cc_billing_address'   => '',
                    'payment_date'         => trim((string)($achDates[$i] ?? '')),
                    'acc_num'              => $acc,
                    'routing_number'       => $route,
                    'bank_name'            => $bname,
                    'name_on_bank'         => normalize_upper((string)($nameOnBanks[$i] ?? '')),
                    'bank_billing_address' => normalize_upper((string)($bankBillingAddrs[$i] ?? '')),
                ];
            }
        }

        if (empty($paymentsToProcess)) {
            throw new \InvalidArgumentException('No valid payment details provided.');
        }
        if (!function_exists('encrypt_sensitive_value')) {
            throw new \RuntimeException('Encryption function is not loaded.');
        }

        $existingCcPassword = PaymentVaultGateService::resolveNewMethodVaultPasswordHash($conn, (string)($input['cc_password'] ?? ''));

        $customer = Connection::fetchOne(
            $conn,
            'SELECT customer_name FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [(int)$customerId]
        );
        if (!$customer) {
            throw new \RuntimeException('Customer not found.', 404);
        }

        // Validate all inputs and run Card Validator API checks before opening a DB transaction
        $preparedPayments = [];
        foreach ($paymentsToProcess as $payment) {
            $expiration = null;
            $expYm = null;
            if ($payment['expiration'] !== '') {
                $expYm = self::parseExpYm($payment['expiration']);
                if ($expYm === null) {
                    throw new \InvalidArgumentException('Invalid expiration date. Use MM/YY or YYYY-MM format.');
                }
                if ($payment['type'] === 'CREDIT CARD' && self::isExpYmPast($expYm)) {
                    throw new \InvalidArgumentException('Card expiration date is expired. Please enter a current or future date.');
                }
                $expiration = $expYm . '-01';
            } elseif ($payment['type'] === 'CREDIT CARD') {
                throw new \InvalidArgumentException('Expiration date is required for Credit Card payments.');
            }

            $ccNum = '';
            $cardValidation = null;

            if ($payment['type'] === 'CREDIT CARD') {
                $ccClean = (string)preg_replace('/[\s-]+/', '', $payment['cc_num']);
                if (!ctype_digit($ccClean) || strlen($ccClean) < 12 || strlen($ccClean) > 19) {
                    throw new \InvalidArgumentException('Invalid credit card number format.');
                }
                if (trim((string)$payment['cc_billing_address']) === '') {
                    throw new \InvalidArgumentException('Billing address is required.');
                }
                if (self::isDuplicateCustomerAccount($conn, (int)$customerId, $ccClean)) {
                    throw new \InvalidArgumentException('Duplicate Credit Card or Account Number found for this pharmacy.');
                }
                $cardValidation = CardValidatorService::validateCard($conn, $ccClean, (string)$expYm, [
                    'require_valid' => true,
                    'allow_expired' => false,
                ]);
                $ccNum = $ccClean;
            } else {
                $isCod = ($payment['mop'] === 'COD');
                if ($payment['acc_num'] !== '') {
                    $accClean = (string)preg_replace('/[\s-]+/', '', $payment['acc_num']);
                    if (!ctype_digit($accClean) || (!$isCod && strlen($accClean) < 4)) {
                        throw new \InvalidArgumentException('Invalid account number format.');
                    }
                    $ccNum = $accClean;
                } elseif (!$isCod) {
                    throw new \InvalidArgumentException('Account number is required for ACH/CHEQUE payments.');
                }

                if (!$isCod) {
                    if (trim((string)$payment['name_on_bank']) === '') {
                        throw new \InvalidArgumentException('Name on bank is required for ACH/CHEQUE payments.');
                    }
                    if ($payment['bank_name'] === '') {
                        throw new \InvalidArgumentException('Bank name is required for ACH/CHEQUE payments.');
                    }
                    $cleanRoute = (string)preg_replace('/\D+/', '', (string)$payment['routing_number']);
                    if ($cleanRoute === '' || !self::isValidAbaRouting($cleanRoute)) {
                        throw new \InvalidArgumentException('Valid 9-digit ABA routing number is required for ACH/CHEQUE payments.');
                    }
                    $payment['routing_number'] = $cleanRoute;
                    if (trim((string)$payment['bank_billing_address']) === '') {
                        throw new \InvalidArgumentException('Billing address is required.');
                    }
                }
            }

            $payment['_expiration'] = $expiration;
            $payment['_ccNum'] = $ccNum;
            $payment['_validation'] = $cardValidation;
            $preparedPayments[] = $payment;
        }

        $conn->begin_transaction();
        try {
            $lastPayId = null;
            $successCount = 0;

            foreach ($preparedPayments as $payment) {
                $expiration = $payment['_expiration'];
                $ccNum = $payment['_ccNum'];
                $cardValidation = $payment['_validation'];
                $encryptedValue = null;
                $last4 = null;
                $encryptedFlag = 0;
                $securityCodeNull = null;
                $securityCodeFlag = 0;

                if ($ccNum !== '') {
                    if (self::isDuplicateCustomerAccount($conn, (int)$customerId, $ccNum)) {
                        throw new \InvalidArgumentException('Duplicate Credit Card or Account Number found for this pharmacy.');
                    }

                    $encryptedValue = encrypt_sensitive_value($ccNum);
                    $last4 = substr($ccNum, -4);
                    $encryptedFlag = 1;
                }

                $paymentDate = $payment['payment_date'] !== '' ? $payment['payment_date'] : null;

                $lastPayId = Connection::insert(
                    $conn,
                    "INSERT INTO payment
                        (customer_id, bank_name, routing_number, customer_mop,
                         customer_cc, customer_cc_last4, customer_cc_encrypted,
                         customer_exp, customer_status, card_name, payment_terms,
                         security_code, security_code_encrypted, cc_password,
                         cc_billing_address, name_on_bank, bank_billing_address, payment_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    'isssssisssssisssss',
                    [
                        (int)$customerId,
                        $payment['bank_name'],
                        $payment['routing_number'],
                        $payment['mop'],
                        $encryptedValue,
                        $last4,
                        $encryptedFlag,
                        $expiration,
                        $status,
                        $payment['card_name'],
                        $paymentTerms,
                        $securityCodeNull,
                        $securityCodeFlag,
                        $existingCcPassword,
                        $payment['cc_billing_address'],
                        $payment['name_on_bank'],
                        $payment['bank_billing_address'],
                        $paymentDate,
                    ]
                );

                if (is_array($cardValidation)) {
                    CardValidatorService::persistValidationResult($conn, $lastPayId, $cardValidation);
                }

                $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User');
                $valNote = is_array($cardValidation)
                    ? (' [' . ($cardValidation['brand'] ?: 'Card') . ' | Risk: ' . ($cardValidation['risk_level'] ?: 'n/a') . ']')
                    : '';
                $logDescription = "{$actor} registered payment for {$customer['customer_name']} (Inherited security password). Last 4: " . ($last4 ?: 'N/A') . $valNote;
                AuditLogService::writeActivity($conn, $logDescription, 'Payment Vault');

                PaymentVaultGateService::logChargeActivity($conn, [
                    'pay_id'      => $lastPayId,
                    'customer_id' => (int)$customerId,
                    'card_last4'  => $last4 ?: '',
                    'action_type' => 'METHOD_ADDED',
                    'status'      => $status,
                    'details'     => $logDescription,
                ]);

                $successCount++;
            }

            $conn->commit();

            return [
                'success' => true,
                'status'  => 'success',
                'message' => "Successfully registered {$successCount} payment method(s).",
                'pay_id'  => $lastPayId,
            ];
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    public static function updatePayment(mysqli $conn, array $input): array
    {
        foreach (['pay_id', 'modeofpayment', 'payment_terms', 'status'] as $field) {
            if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
                throw new \InvalidArgumentException("Missing required field: {$field}");
            }
        }

        $payIdRaw = (string)($input['pay_id'] ?? '');
        if ($payIdRaw === '' || !ctype_digit($payIdRaw)) {
            throw new \InvalidArgumentException('Invalid payment ID.');
        }
        $payId = (int)$payIdRaw;

        $modeOfPayment = normalize_upper((string)$input['modeofpayment']);
        $paymentTerms = normalize_upper((string)$input['payment_terms']);
        $status = normalize_upper((string)$input['status']);
        $cardName = normalize_upper((string)($input['card_name'] ?? ''));
        $expiration = trim((string)($input['expiration'] ?? ''));
        $bankName = normalize_upper((string)($input['bank_name'] ?? ''));
        $routingNumber = trim((string)($input['routing_number'] ?? ''));
        $ccnum = trim((string)($input['ccnum'] ?? ''));
        $ccBillingAddress = normalize_upper((string)($input['cc_billing_address'] ?? ''));
        $nameOnBank = normalize_upper((string)($input['name_on_bank'] ?? ''));
        $bankBillingAddress = normalize_upper((string)($input['bank_billing_address'] ?? ''));
        $paymentDate = trim((string)($input['payment_date'] ?? ''));

        $expirationValue = null;
        $expirationYmInput = null;
        if ($expiration !== '') {
            $expirationYmInput = self::parseExpYm($expiration);
            if ($expirationYmInput === null) {
                throw new \InvalidArgumentException('Invalid expiration format. Use MM/YY or YYYY-MM.');
            }
            $expirationValue = $expirationYmInput . '-01';
        }

        if ($modeOfPayment !== 'COD') {
            $effectiveBill = $modeOfPayment === 'CREDIT CARD' ? $ccBillingAddress : $bankBillingAddress;
            if ($effectiveBill === '') {
                throw new \InvalidArgumentException('Billing address is required.');
            }
        }

        if (!in_array($modeOfPayment, ['CREDIT CARD', 'COD'], true)) {
            $cleanRoute = (string)preg_replace('/\D+/', '', $routingNumber);
            if (!self::isValidAbaRouting($cleanRoute)) {
                throw new \InvalidArgumentException('Valid 9-digit ABA routing number is required for ACH/CHEQUE payments.');
            }
            $routingNumber = $cleanRoute;
            if ($bankName === '') {
                throw new \InvalidArgumentException('Bank name is required for ACH/CHEQUE payments.');
            }
        }

        $paymentDateVal = null;
        if ($paymentDate !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
                throw new \InvalidArgumentException('Invalid payment date format.');
            }
            $paymentDateVal = $paymentDate;
        }

        $ccDigitsOnly = '';
        if ($ccnum !== '') {
            $ccDigitsOnly = (string)preg_replace('/[\s-]+/', '', $ccnum);
            if (!ctype_digit($ccDigitsOnly) || strlen($ccDigitsOnly) < 4 || strlen($ccDigitsOnly) > 25) {
                throw new \InvalidArgumentException('Invalid card/account number format.');
            }
            if ($modeOfPayment === 'CREDIT CARD' && (strlen($ccDigitsOnly) < 12 || strlen($ccDigitsOnly) > 19)) {
                throw new \InvalidArgumentException('Credit card number must be 12 to 19 digits.');
            }
        }

        $oldPayment = Connection::fetchOne(
            $conn,
            'SELECT * FROM payment WHERE pay_id = ? LIMIT 1',
            'i',
            [$payId]
        );
        if (!$oldPayment) {
            throw new \RuntimeException('Payment record not found.', 404);
        }

        if ($paymentDateVal === null) {
            $paymentDateVal = !empty($oldPayment['payment_date']) ? (string)$oldPayment['payment_date'] : null;
        }

        if ($expirationValue === null) {
            $expirationValue = $oldPayment['customer_exp'] ?? null;
        }
        $oldExpYm = self::parseExpYm((string)($oldPayment['customer_exp'] ?? '')) ?? '';
        $effectiveExpYm = $expirationYmInput ?? $oldExpYm;
        $isActiveStatus = in_array($status, ['AVAILABLE', 'TEMPORARY', 'ONE-TIME PAYMENT'], true);

        if ($modeOfPayment === 'CREDIT CARD' && $expirationYmInput !== null) {
            if (self::isExpYmPast($expirationYmInput) && ($expirationYmInput !== $oldExpYm || $isActiveStatus)) {
                throw new \InvalidArgumentException('Card expiration date is expired. Please enter a current or future date.');
            }
        }

        // Run Card Validator API outside the DB transaction whenever a credit card number or active card expiry is updated/validated
        $cardValidation = null;
        if ($modeOfPayment === 'CREDIT CARD') {
            $allowExpired = !$isActiveStatus && ($expirationYmInput === null || $expirationYmInput === $oldExpYm);
            if ($ccDigitsOnly !== '') {
                $cardValidation = CardValidatorService::validateCard($conn, $ccDigitsOnly, $effectiveExpYm, [
                    'require_valid' => true,
                    'allow_expired' => $allowExpired,
                ]);
            } else {
                $wasDifferentMop = strtoupper(trim((string)($oldPayment['customer_mop'] ?? ''))) !== 'CREDIT CARD';
                $expChanged = ($expirationYmInput !== null && $expirationYmInput !== $oldExpYm);
                $needsInitialValidation = $isActiveStatus && empty($oldPayment['card_validated_at']);
                if ($wasDifferentMop || $expChanged || $needsInitialValidation) {
                    $cardValidation = CardValidatorService::validateStoredPaymentMethod(
                        $conn,
                        array_merge($oldPayment, ['customer_mop' => 'CREDIT CARD']),
                        $effectiveExpYm,
                        [
                            'require_valid' => $isActiveStatus,
                            'allow_expired' => $allowExpired,
                        ]
                    );
                }
            }
        }

        $conn->begin_transaction();
        try {
            $securityCodeNull = null;
            $securityCodeFlag = 0;

            if ($ccDigitsOnly !== '') {
                $encryptedVal = encrypt_sensitive_value($ccDigitsOnly);
                $last4 = substr($ccDigitsOnly, -4);
                $encryptedFlag = 1;

                Connection::execute(
                    $conn,
                    "UPDATE payment
                     SET bank_name = ?, routing_number = ?, customer_mop = ?, payment_terms = ?,
                         customer_cc = ?, customer_cc_last4 = ?, customer_cc_encrypted = ?,
                         card_name = ?, customer_exp = ?, customer_status = ?,
                         security_code = ?, security_code_encrypted = ?,
                         cc_billing_address = ?, name_on_bank = ?, bank_billing_address = ?, payment_date = ?
                     WHERE pay_id = ?",
                    'ssssssissssissssi',
                    [
                        $bankName,
                        $routingNumber,
                        $modeOfPayment,
                        $paymentTerms,
                        $encryptedVal,
                        $last4,
                        $encryptedFlag,
                        $cardName,
                        $expirationValue,
                        $status,
                        $securityCodeNull,
                        $securityCodeFlag,
                        $ccBillingAddress,
                        $nameOnBank,
                        $bankBillingAddress,
                        $paymentDateVal,
                        $payId,
                    ]
                );
            } else {
                Connection::execute(
                    $conn,
                    "UPDATE payment
                     SET bank_name = ?, routing_number = ?, customer_mop = ?, payment_terms = ?,
                         card_name = ?, customer_exp = ?, customer_status = ?,
                         security_code = ?, security_code_encrypted = ?,
                         cc_billing_address = ?, name_on_bank = ?, bank_billing_address = ?, payment_date = ?
                     WHERE pay_id = ?",
                    'ssssssssissssi',
                    [
                        $bankName,
                        $routingNumber,
                        $modeOfPayment,
                        $paymentTerms,
                        $cardName,
                        $expirationValue,
                        $status,
                        $securityCodeNull,
                        $securityCodeFlag,
                        $ccBillingAddress,
                        $nameOnBank,
                        $bankBillingAddress,
                        $paymentDateVal,
                        $payId,
                    ]
                );
            }

            if ($modeOfPayment === 'CREDIT CARD' && is_array($cardValidation)) {
                CardValidatorService::persistValidationResult($conn, $payId, $cardValidation);
            } elseif ($modeOfPayment !== 'CREDIT CARD' && CardValidatorService::hasValidatorColumns($conn)) {
                Connection::execute(
                    $conn,
                    'UPDATE payment SET card_brand = NULL, card_type = NULL, card_level = NULL, card_issuer = NULL, card_country = NULL, card_bin = NULL, card_is_valid = NULL, card_is_test = 0, card_risk_level = NULL, card_risk_score = NULL, card_validated_at = NULL WHERE pay_id = ?',
                    'i',
                    [$payId]
                );
            }

            $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User');
            $valNote = is_array($cardValidation)
                ? (' [' . ($cardValidation['brand'] ?: 'Card') . ' | Risk: ' . ($cardValidation['risk_level'] ?: 'n/a') . ']')
                : '';
            $logDescription = "{$actor} updated payment ID {$payId}. Mode: {$modeOfPayment}, Terms: {$paymentTerms}, Status: {$status}.{$valNote}";
            AuditLogService::writeActivity($conn, $logDescription, 'Payment Vault');

            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'      => $payId,
                'customer_id' => (int)($oldPayment['customer_id'] ?? 0),
                'card_last4'  => $ccDigitsOnly !== '' ? substr($ccDigitsOnly, -4) : (string)($oldPayment['customer_cc_last4'] ?? ''),
                'action_type' => 'METHOD_UPDATED',
                'status'      => $status,
                'details'     => $logDescription,
            ]);

            $conn->commit();
            return ['success' => true, 'message' => 'Payment updated successfully.'];
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    public static function deletePayment(mysqli $conn, string $payIdRaw): array
    {
        if ($payIdRaw === '' || !ctype_digit($payIdRaw)) {
            throw new \InvalidArgumentException('Invalid payment ID.');
        }
        $payId = (int)$payIdRaw;

        RecycleBinService::ensureSchema($conn);
        $conn->begin_transaction();
        try {
            $paymentData = Connection::fetchOne(
                $conn,
                'SELECT p.pay_id, p.customer_id, c.customer_name, p.customer_cc_last4, p.customer_mop, p.payment_terms, p.customer_status
                 FROM payment p
                 LEFT JOIN customer c ON p.customer_id = c.customer_id
                 WHERE p.pay_id = ? LIMIT 1',
                'i',
                [$payId]
            );
            if (!$paymentData) {
                $conn->rollback();
                throw new \RuntimeException('Payment method not found.', 404);
            }

            $affected = Connection::execute($conn, 'DELETE FROM payment WHERE pay_id = ?', 'i', [$payId]);
            if ($affected <= 0) {
                $conn->rollback();
                throw new \RuntimeException('Payment method not found or already deleted.', 404);
            }

            // PCI-safe: store masked metadata ONLY (no card numbers, encrypted PAN, CVV, or vault hashes).
            $last4 = trim((string)($paymentData['customer_cc_last4'] ?? ''));
            $custLabel = trim((string)($paymentData['customer_name'] ?? '')) ?: ('Customer #' . (int)($paymentData['customer_id'] ?? 0));
            $mopLabel = trim((string)($paymentData['customer_mop'] ?? 'Payment Method'));
            RecycleBinService::recordDeletion(
                $conn,
                'payment',
                $payId,
                "{$mopLabel}" . ($last4 !== '' ? " •••• {$last4}" : '') . " — {$custLabel}",
                [
                    'Customer' => $custLabel,
                    'Method'   => $mopLabel,
                    'Last 4'   => $last4 !== '' ? "•••• {$last4}" : 'N/A',
                    'Terms'    => $paymentData['payment_terms'] ?? 'N/A',
                    'Status'   => $paymentData['customer_status'] ?? 'N/A',
                    'Security' => 'Metadata only (PCI protected — non-restorable)',
                ],
                null,
                'PCI-safe masked metadata log'
            );

            $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User');
            $logDescription = sprintf(
                '%s deleted payment method ID %d. Mode: %s, Terms: %s, Status: %s.',
                $actor,
                $payId,
                $paymentData['customer_mop'] ?? 'N/A',
                $paymentData['payment_terms'] ?? 'N/A',
                $paymentData['customer_status'] ?? 'N/A'
            );
            AuditLogService::writeActivity($conn, $logDescription, 'Payment Vault');

            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'      => $payId,
                'customer_id' => (int)($paymentData['customer_id'] ?? 0),
                'card_last4'  => (string)($paymentData['customer_cc_last4'] ?? ''),
                'action_type' => 'METHOD_DELETED',
                'status'      => 'DELETED',
                'details'     => $logDescription,
            ]);

            $conn->commit();
            return ['success' => true, 'message' => 'Payment method deleted successfully.'];
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    public static function handleBulkPasswordReset(mysqli $conn, string $action, array $input): array
    {
        $currentUserId = (int)($_SESSION['user_id'] ?? 0);
        $currentUserType = strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User');

        if ($currentUserId <= 0 || !in_array($currentUserType, ['ADMIN', 'ACCOUNTING'], true)) {
            $msg = "Unauthorized Access Attempt: {$actor} tried to access bulk payment password reset.";
            AuditLogService::writeActivity($conn, $msg, 'Security');
            AuditLogService::notifyRoles($conn, ['ADMIN', 'ACCOUNTING'], 'SECURITY_ALERT', 'Security Alert', $msg, NotificationService::buildSafeLink('/logs', ['source' => 'activity', 'category' => 'failed', 'highlight_q' => 'bulk payment password reset']), '0');
            return ['success' => false, 'code' => 403, 'message' => 'Unauthorized.'];
        }

        switch (trim($action)) {
            case 'send_otp':
            case 'request_otp':
                $rlSend = mdash_rate_limit_check($conn, 'bulk_reset_otp_req', (string)$currentUserId);
                if ($rlSend['blocked']) {
                    $mins = max(1, (int)ceil($rlSend['retry_after'] / 60));
                    return ['success' => false, 'code' => 429, 'message' => "Too many OTP requests. Please try again in {$mins} minute(s)."];
                }

                $otp = (string)random_int(100000, 999999);
                $_SESSION['reset_otp_hash'] = password_hash($otp, PASSWORD_DEFAULT);
                unset($_SESSION['reset_otp_code']);
                $_SESSION['reset_otp_expiry'] = time() + 600;
                $_SESSION['reset_otp_attempts'] = 0;
                $_SESSION['otp_verified'] = false;
                $_SESSION['login_verified'] = false;

                $emailConfig = mdash_email_config();
                $to = CompanySettingsService::getAdminSecurityEmail($conn);
                if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                    return ['success' => false, 'code' => 500, 'message' => 'Admin / OTP email is not configured. Please set it in Company Settings or server config.'];
                }
                if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
                    return ['success' => false, 'code' => 500, 'message' => 'Email mailer dependency is not installed. Please run composer install in backend/.'];
                }
                if (($emailConfig['username'] ?? '') === '' || ($emailConfig['password'] ?? '') === '') {
                    return ['success' => false, 'code' => 500, 'message' => 'SMTP email credentials are not configured.'];
                }

                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                try {
                    $mail->isSMTP();
                    $mail->Host = $emailConfig['host'];
                    $mail->SMTPAuth = true;
                    $mail->Username = $emailConfig['username'];
                    $mail->Password = $emailConfig['password'];
                    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                    $mail->Port = (int)$emailConfig['port'];

                    $mail->setFrom($emailConfig['username'], 'MDash Portal Security');
                    $mail->addAddress($to);
                    $mail->isHTML(true);
                    $mail->Subject = 'MDASH - Password Reset Code';

                    $safeActor = htmlspecialchars($actor, ENT_QUOTES, 'UTF-8');
                    $mail->Body = "
                    <div style='background-color: #f4f7f6; padding: 40px 10px; font-family: Helvetica, Arial, sans-serif;'>
                        <div style='max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; border: 1px solid #e1e4e8; overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.1);'>
                            <div style='background-color: #16476A; padding: 25px; text-align: center;'>
                                <h1 style='color: #ffffff; margin: 0; font-size: 24px; letter-spacing: 1px;'>MDash Portal</h1>
                            </div>
                            <div style='padding: 40px 30px;'>
                                <h2 style='color: #333333; margin-top: 0;'>Authorization Required</h2>
                                <p style='color: #555555; line-height: 1.6; font-size: 16px;'>Hello Admin,</p>
                                <p style='color: #555555; line-height: 1.6; font-size: 16px;'>
                                    A request has been initiated by <strong>{$safeActor}</strong> to perform a password reset of all customer payment method passwords.
                                </p>
                                <div style='background-color: #f0f4f8; border: 1px dashed #16476A; padding: 20px; text-align: center; border-radius: 4px;'>
                                    <span style='font-size: 32px; font-weight: bold; color: #16476A; letter-spacing: 8px;'>{$otp}</span>
                                </div>
                                <p style='color: #888888; font-size: 14px; text-align: center; margin-top: 30px;'>
                                    This code will expire in <strong>10 minutes</strong>.
                                </p>
                            </div>
                        </div>
                    </div>";
                    $mail->AltBody = "Authorization Code: {$otp}. Requested by {$actor}. This code expires in 10 minutes.";
                    $mail->send();

                    $sendHits = mdash_rate_limit_hit($conn, 'bulk_reset_otp_req', (string)$currentUserId, 0, 900);
                    if ($sendHits >= 5) {
                        mdash_rate_limit_set_lock($conn, 'bulk_reset_otp_req', (string)$currentUserId, 900);
                    }
                    AuditLogService::writeActivity($conn, "{$actor} requested an OTP for bulk payment password reset.", 'Security');
                    AuditLogService::notifyRoles($conn, ['ADMIN', 'ACCOUNTING'], 'SECURITY_ALERT', 'OTP Requested', "{$actor} requested an authorization code for a payment password reset.", NotificationService::buildSafeLink('/logs', ['source' => 'activity', 'category' => 'security', 'highlight_q' => 'requested an OTP']), (string)$currentUserId);
                    return ['success' => true, 'code' => 200, 'message' => 'OTP sent.'];
                } catch (\Throwable $e) {
                    error_log('set_all_passwords Mailer Error: ' . ($mail->ErrorInfo ?: $e->getMessage()));
                    AuditLogService::writeActivity($conn, "{$actor} failed to send OTP for bulk payment password reset.", 'Security');
                    return ['success' => false, 'code' => 500, 'message' => 'Failed to send email.'];
                }

            case 'verify_otp':
                $userOtp = trim((string)($input['otp'] ?? ''));
                $rlCheck = mdash_rate_limit_check($conn, 'bulk_reset_otp', (string)$currentUserId);
                if ($rlCheck['blocked']) {
                    $mins = max(1, (int)ceil($rlCheck['retry_after'] / 60));
                    return ['success' => false, 'code' => 429, 'message' => "Too many failed OTP attempts. Try again in {$mins} minute(s)."];
                }
                $storedOtpHash = (string)($_SESSION['reset_otp_hash'] ?? '');
                if ($storedOtpHash === '' || time() > (int)($_SESSION['reset_otp_expiry'] ?? 0)) {
                    AuditLogService::writeActivity($conn, "{$actor} bulk-reset OTP attempt failed: OTP expired.", 'Security');
                    return ['success' => false, 'code' => 200, 'message' => 'OTP has expired. Please request a new code.'];
                }

                if (preg_match('/^\d{6}$/', $userOtp) && password_verify($userOtp, $storedOtpHash)) {
                    $_SESSION['otp_verified'] = true;
                    unset($_SESSION['reset_otp_hash'], $_SESSION['reset_otp_code'], $_SESSION['reset_otp_expiry'], $_SESSION['reset_otp_attempts']);
                    mdash_rate_limit_reset($conn, 'bulk_reset_otp', (string)$currentUserId);
                    mdash_rate_limit_reset($conn, 'bulk_reset_otp_req', (string)$currentUserId);
                    AuditLogService::writeActivity($conn, "{$actor} successfully verified the bulk-reset authorization OTP.", 'Security');
                    return ['success' => true, 'code' => 200];
                }

                $attempts = mdash_rate_limit_hit($conn, 'bulk_reset_otp', (string)$currentUserId, 0, 900);
                $_SESSION['reset_otp_attempts'] = (int)($_SESSION['reset_otp_attempts'] ?? 0) + 1;
                if ($attempts >= 5 || $_SESSION['reset_otp_attempts'] >= 5) {
                    mdash_rate_limit_set_lock($conn, 'bulk_reset_otp', (string)$currentUserId, 900);
                    unset($_SESSION['reset_otp_hash'], $_SESSION['reset_otp_code'], $_SESSION['reset_otp_expiry']);
                    AuditLogService::writeActivity($conn, "{$actor} LOCKED OUT after 5 failed bulk-reset OTP attempts.", 'Security');
                    AuditLogService::notifyRoles($conn, ['ADMIN', 'ACCOUNTING'], 'SECURITY_ALERT', 'Security Alert: Bulk Reset OTP Lockout', "{$actor} failed bulk-reset OTP 5 times and was locked out.", NotificationService::buildSafeLink('/logs', ['source' => 'activity', 'category' => 'failed', 'highlight_q' => 'LOCKED OUT']), (string)$currentUserId);
                    return ['success' => false, 'code' => 429, 'message' => 'Too many failed attempts. OTP invalidated; please try again in 15 minutes.'];
                }
                AuditLogService::writeActivity($conn, "{$actor} failed bulk-reset OTP verification (Attempt #{$attempts}).", 'Security');
                AuditLogService::notifyRoles($conn, ['ADMIN', 'ACCOUNTING'], 'SECURITY_ALERT', 'Failed OTP Attempt', "{$actor} entered an incorrect OTP during password reset authorization.", NotificationService::buildSafeLink('/logs', ['source' => 'activity', 'category' => 'failed', 'highlight_q' => 'failed bulk-reset OTP']), (string)$currentUserId);
                return ['success' => false, 'code' => 200, 'message' => 'Incorrect verification code.'];

            case 'verify_login':
                if (empty($_SESSION['otp_verified']) || $_SESSION['otp_verified'] !== true) {
                    return ['success' => false, 'code' => 200, 'message' => 'OTP verification required first.'];
                }
                $rlLogin = mdash_rate_limit_check($conn, 'bulk_reset_login', (string)$currentUserId);
                if ($rlLogin['blocked']) {
                    $mins = max(1, (int)ceil($rlLogin['retry_after'] / 60));
                    return ['success' => false, 'code' => 429, 'message' => "Too many failed attempts. Try again in {$mins} minute(s)."];
                }

                $password = (string)($input['login_password'] ?? '');
                $currentUser = Connection::fetchOne($conn, 'SELECT emp_pass FROM user WHERE emp_id = ? LIMIT 1', 'i', [$currentUserId]);
                if ($currentUser && password_verify($password, (string)$currentUser['emp_pass'])) {
                    $_SESSION['login_verified'] = true;
                    mdash_rate_limit_reset($conn, 'bulk_reset_login', (string)$currentUserId);
                    AuditLogService::writeActivity($conn, "{$actor} successfully verified login credentials for bulk payment password reset.", 'Security');
                    return ['success' => true, 'code' => 200];
                }

                $attempts = mdash_rate_limit_hit($conn, 'bulk_reset_login', (string)$currentUserId, 0, 900);
                if ($attempts >= 5) {
                    mdash_rate_limit_set_lock($conn, 'bulk_reset_login', (string)$currentUserId, 900);
                    unset($_SESSION['otp_verified']);
                }
                AuditLogService::writeActivity($conn, "{$actor} failed login verification during bulk payment password reset (Attempt #{$attempts}).", 'Security');
                AuditLogService::notifyRoles($conn, ['ADMIN', 'ACCOUNTING'], 'SECURITY_ALERT', 'Security Alert: Verification Failed', "{$actor} passed OTP but failed login password confirmation.", NotificationService::buildSafeLink('/logs', ['source' => 'activity', 'category' => 'failed', 'highlight_q' => 'failed login verification']), (string)$currentUserId);
                return ['success' => false, 'code' => 200, 'message' => 'Incorrect MDASH login password.'];

            case 'reset_password':
                if (
                    empty($_SESSION['otp_verified']) || $_SESSION['otp_verified'] !== true ||
                    empty($_SESSION['login_verified']) || $_SESSION['login_verified'] !== true
                ) {
                    return ['success' => false, 'code' => 403, 'message' => 'Security sequence incomplete.'];
                }

                $newPassword = (string)($input['password'] ?? '');
                if (!preg_match(AuthService::PASSWORD_POLICY_REGEX, $newPassword)) {
                    return ['success' => false, 'code' => 400, 'message' => 'Password must be 8–128 non-space chars with uppercase, lowercase, digit, and special character.'];
                }

                $conn->begin_transaction();
                try {
                    $hashed = password_hash($newPassword, PASSWORD_DEFAULT);
                    $colInfoRes = @$conn->query("SHOW COLUMNS FROM payment LIKE 'date_password_change'");
                    $colType = '';
                    if ($colInfoRes && ($colRow = $colInfoRes->fetch_assoc())) {
                        $colType = strtolower((string)($colRow['Type'] ?? ''));
                    }
                    if (strpos($colType, 'varchar(7)') !== false) {
                        $dateStamp = date('Y-m');
                        $affectedRows = Connection::execute(
                            $conn,
                            'UPDATE payment SET cc_password = ?, date_password_change = ?',
                            'ss',
                            [$hashed, $dateStamp]
                        );
                    } else {
                        $affectedRows = Connection::execute(
                            $conn,
                            'UPDATE payment SET cc_password = ?, date_password_change = NOW()',
                            's',
                            [$hashed]
                        );
                    }
                    if (Connection::tableExists($conn, 'system_settings')) {
                        Connection::execute(
                            $conn,
                            "INSERT INTO system_settings (setting_key, setting_value) VALUES ('payment_default_cc_password_hash', ?)
                             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                            's',
                            [$hashed]
                        );
                    }

                    AuditLogService::writeActivity($conn, "{$actor} performed a bulk password reset of payment passwords. Rows updated: {$affectedRows}.", 'Security');
                    $conn->commit();

                    AuditLogService::notifyRoles($conn, ['ADMIN', 'ACCOUNTING'], 'SECURITY_ALERT', 'Password Reset Success', "Payment passwords have been updated by {$actor} ({$affectedRows} records).", NotificationService::buildSafeLink('/logs', ['source' => 'activity', 'category' => 'security', 'highlight_q' => 'bulk password reset']), (string)$currentUserId);
                    unset($_SESSION['reset_otp_hash'], $_SESSION['reset_otp_code'], $_SESSION['reset_otp_expiry'], $_SESSION['reset_otp_attempts'], $_SESSION['otp_verified'], $_SESSION['login_verified']);

                    return ['success' => true, 'code' => 200, 'message' => 'All customer payment passwords updated successfully.'];
                } catch (\Throwable $e) {
                    $conn->rollback();
                    error_log('set_all_passwords reset error: ' . $e->getMessage());
                    AuditLogService::writeActivity($conn, "{$actor} failed final bulk payment password reset update.", 'Security');
                    AuditLogService::notifyRoles($conn, ['ADMIN', 'ACCOUNTING'], 'SECURITY_ALERT', 'Password Reset ERROR', "System failed to update payment passwords during {$actor}'s request.", NotificationService::buildSafeLink('/logs', ['source' => 'activity', 'category' => 'failed', 'highlight_q' => 'failed final bulk payment']), (string)$currentUserId);
                    return ['success' => false, 'code' => 500, 'message' => 'Database error while updating passwords.'];
                }

            default:
                return ['success' => false, 'code' => 400, 'message' => 'Invalid action.'];
        }
    }

    public static function parseExpYm(string $raw): ?string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])(?:-\d{2})?$/', $clean, $m)) {
            return $m[1] . '-' . $m[2];
        }
        if (preg_match('/^(0?[1-9]|1[0-2])\/(\d{2,4})$/', $clean, $m)) {
            $yr = strlen($m[2]) === 2 ? ('20' . $m[2]) : $m[2];
            $mo = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            return $yr . '-' . $mo;
        }
        return null;
    }

    public static function isExpYmPast(string $ym): bool
    {
        $curYm = (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format('Y-m');
        return $ym < $curYm;
    }

    public static function isValidAbaRouting(string $raw): bool
    {
        $d = (string)preg_replace('/\D+/', '', $raw);
        if (strlen($d) !== 9) {
            return false;
        }
        $sum = 3 * ((int)$d[0] + (int)$d[3] + (int)$d[6])
             + 7 * ((int)$d[1] + (int)$d[4] + (int)$d[7])
             + ((int)$d[2] + (int)$d[5] + (int)$d[8]);
        return $sum > 0 && ($sum % 10) === 0;
    }

    public static function isDuplicateCustomerAccount(mysqli $conn, int $customerId, string $accountNumber): bool
    {
        $cleanNew = (string)preg_replace('/\D+/', '', $accountNumber);
        if ($customerId <= 0 || $cleanNew === '') {
            return false;
        }
        $existingRows = Connection::fetchAll(
            $conn,
            "SELECT customer_cc, customer_cc_encrypted FROM payment WHERE customer_id = ? AND customer_status != 'CANCELLED'",
            'i',
            [$customerId]
        );
        foreach ($existingRows as $existing) {
            $existingVal = PaymentVaultGateService::safeDecryptField(
                (string)($existing['customer_cc'] ?? ''),
                !empty($existing['customer_cc_encrypted']) ? 1 : 0
            );
            if ((string)preg_replace('/\D+/', '', $existingVal) === $cleanNew) {
                return true;
            }
        }
        return false;
    }

    private static function toArray($val): array
    {
        if (is_array($val)) {
            return $val;
        }
        return $val !== null ? [$val] : [];
    }
}
