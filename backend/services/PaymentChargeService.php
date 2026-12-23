<?php

namespace Mdash\Services;

use DateTime;
use DateTimeZone;
use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';


/**
 * Payment Charge History, Customer Profiles, Manual Authorization & Receipts Service
 */
class PaymentChargeService
{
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
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);

        // If pay_id is supplied, resolve customer_id & last4 from payment table
        $resolvedLast4 = trim($last4);
        if ($payId > 0) {
            $payRow = Connection::fetchOne(
                $conn,
                'SELECT pay_id, customer_id, customer_cc_last4, customer_mop, card_name, bank_name FROM payment WHERE pay_id = ? LIMIT 1',
                'i',
                [$payId]
            );
            if ($payRow) {
                if ($customerId <= 0) {
                    $customerId = (int)$payRow['customer_id'];
                }
                if ($resolvedLast4 === '') {
                    $resolvedLast4 = trim((string)($payRow['customer_cc_last4'] ?? ''));
                }
            }
        }

        if ($customerId <= 0 && $payId <= 0) {
            throw new \InvalidArgumentException('Valid customer_id or pay_id is required.');
        }

        $hasPtExt = Connection::columnExists($conn, 'process_tracker', 'pay_id')
            && Connection::columnExists($conn, 'process_tracker', 'auth_code');
        $hasPtMethod = Connection::columnExists($conn, 'process_tracker', 'payment_method');
        $hasPtRevert = Connection::columnExists($conn, 'process_tracker', 'revert_reason');
        $hasPtErpId  = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');

        $where = [];
        $types = '';
        $params = [];

        if ($customerId > 0) {
            $where[] = 'pt.customer_id = ?';
            $params[] = $customerId;
            $types .= 'i';
        }
        if ($payId > 0) {
            if ($hasPtExt && $resolvedLast4 !== '') {
                $where[] = '(pt.pay_id = ? OR (pt.pay_id IS NULL AND RIGHT(TRIM(COALESCE(pt.ccdigit, "")), 4) = ?))';
                $params[] = $payId;
                $params[] = $resolvedLast4;
                $types .= 'is';
            } elseif ($hasPtExt) {
                $where[] = 'pt.pay_id = ?';
                $params[] = $payId;
                $types .= 'i';
            } elseif ($resolvedLast4 !== '') {
                $where[] = 'RIGHT(TRIM(COALESCE(pt.ccdigit, "")), 4) = ?';
                $params[] = $resolvedLast4;
                $types .= 's';
            }
        } elseif ($resolvedLast4 !== '') {
            $where[] = 'RIGHT(TRIM(COALESCE(pt.ccdigit, "")), 4) = ?';
            $params[] = $resolvedLast4;
            $types .= 's';
        }

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $qParts = ['pt.inv_number LIKE ?', 'pt.trans_number LIKE ?', 'pt.ccdigit LIKE ?', 'pt.notes LIKE ?', 'pt.authorization_form LIKE ?', 'pt.email LIKE ?'];
            array_push($params, $like, $like, $like, $like, $like, $like);
            $types .= 'ssssss';
            if ($hasPtExt) {
                $qParts[] = 'pt.auth_code LIKE ?';
                $params[] = $like;
                $types .= 's';
            }
            $where[] = '(' . implode(' OR ', $qParts) . ')';
        }

        $statusNorm = strtoupper(trim($status));
        if ($statusNorm !== '' && $statusNorm !== 'ALL') {
            if ($statusNorm === 'VOIDED') {
                $voidCond = 'UPPER(TRIM(COALESCE(pt.status, ""))) IN (\'VOIDED\', \'VOID\', \'CANCELLED\')';
                if ($hasPtRevert) {
                    $voidCond = '(' . $voidCond . ' OR COALESCE(TRIM(pt.revert_reason), \'\') <> \'\')';
                }
                $where[] = $voidCond;
            } elseif (in_array($statusNorm, ['PAID', 'PAID IN ONE UP'], true)) {
                $where[] = "UPPER(TRIM(COALESCE(pt.status, ''))) IN ('PAID', 'PAID IN ONE UP')";
            } else {
                $where[] = 'UPPER(TRIM(COALESCE(pt.status, ""))) = ?';
                $params[] = $statusNorm;
                $types .= 's';
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $where[] = 'pt.date >= ?';
            $params[] = $startDate;
            $types .= 's';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $where[] = 'pt.date <= ?';
            $params[] = $endDate;
            $types .= 's';
        }

        $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

        $extSelect = implode(', ', [
            $hasPtExt ? 'pt.pay_id, pt.auth_code, pt.charged_by_name, pt.receipt_emailed_to, pt.receipt_emailed_at' : 'NULL AS pay_id, NULL AS auth_code, NULL AS charged_by_name, NULL AS receipt_emailed_to, NULL AS receipt_emailed_at',
            $hasPtMethod ? 'pt.payment_method' : "'' AS payment_method",
            $hasPtRevert ? 'pt.revert_reason, pt.reverted_by, pt.reverted_at' : 'NULL AS revert_reason, NULL AS reverted_by, NULL AS reverted_at',
            $hasPtErpId ? 'pt.erp_invoice_id' : 'NULL AS erp_invoice_id',
        ]);

        $ptRows = Connection::fetchAll(
            $conn,
            "SELECT pt.proc_trackerid, pt.customer_id, pt.date, pt.ccdigit, pt.pharmacy_name,
                    pt.inv_number, pt.processed_amount, pt.authorization_form, pt.trans_number,
                    pt.status, pt.email, pt.notes, {$extSelect}
             FROM process_tracker pt
             {$whereSql}
             ORDER BY pt.date DESC, pt.proc_trackerid DESC
             LIMIT 200",
            $types,
            $params
        );

        // Fetch per-charge logs from process_tracker_logs
        $ptIds = array_values(array_filter(array_map(static fn($r) => (int)$r['proc_trackerid'], $ptRows)));
        $logsByPt = [];
        if (!empty($ptIds) && Connection::tableExists($conn, 'process_tracker_logs')) {
            $ph = implode(',', array_fill(0, count($ptIds), '?'));
            $ptLogRows = Connection::fetchAll(
                $conn,
                "SELECT log_id, proc_trackerid, description, log_date FROM process_tracker_logs WHERE proc_trackerid IN ({$ph}) ORDER BY log_date DESC, log_id DESC",
                str_repeat('i', count($ptIds)),
                $ptIds
            );
            foreach ($ptLogRows as $lr) {
                $pid = (int)$lr['proc_trackerid'];
                $logsByPt[$pid][] = [
                    'log_id'      => (int)$lr['log_id'],
                    'description' => (string)$lr['description'],
                    'date'        => self::formatEtTimestamp((string)($lr['log_date'] ?? '')),
                ];
            }
        }

        // Fetch linked transactions for matching customer / proc_trackerids
        $txByPt = [];
        $txByInv = [];
        if (Connection::tableExists($conn, 'transaction') && $customerId > 0) {
            $hasTxPt = Connection::columnExists($conn, 'transaction', 'proc_trackerid');
            $txCols = $hasTxPt
                ? 'trans_id, proc_trackerid, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, ar_comment'
                : 'trans_id, NULL AS proc_trackerid, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, ar_comment';
            $txRows = Connection::fetchAll(
                $conn,
                "SELECT {$txCols} FROM `transaction` WHERE customer_id = ? ORDER BY trans_date DESC, trans_id DESC LIMIT 200",
                'i',
                [$customerId]
            );
            foreach ($txRows as $tx) {
                if (!empty($tx['proc_trackerid'])) {
                    $txByPt[(int)$tx['proc_trackerid']] = $tx;
                }
                $invKey = strtoupper(trim((string)($tx['trans_invoice'] ?? '')));
                if ($invKey !== '' && !isset($txByInv[$invKey])) {
                    $txByInv[$invKey] = $tx;
                }
            }
        }

        $history = [];
        $totalCharged = 0.0;
        $paidCount = 0;
        $declinedCount = 0;
        $pendingCount = 0;
        $voidedCount = 0;
        $voidedAmount = 0.0;
        $lastChargeDate = null;
        $docTypeNorm = strtoupper(trim($docType));

        foreach ($ptRows as $r) {
            $pid = (int)$r['proc_trackerid'];
            $amt = round((float)($r['processed_amount'] ?? 0), 2);
            $invStr = (string)($r['inv_number'] ?? '');
            $erpInvId = !empty($r['erp_invoice_id']) ? (int)$r['erp_invoice_id'] : null;
            $notesStr = (string)($r['notes'] ?? '');
            $authFormStr = (string)($r['authorization_form'] ?? '');
            $docMeta = self::inferOneUpDocType($invStr, $erpInvId, $notesStr, $authFormStr);

            if ($docTypeNorm !== '' && $docTypeNorm !== 'ALL' && strtoupper($docMeta['type']) !== $docTypeNorm) {
                continue;
            }

            $stUpper = strtoupper(trim((string)($r['status'] ?? 'PENDING')));
            $revertReason = trim((string)($r['revert_reason'] ?? ''));
            $isVoided = in_array($stUpper, ['CANCELLED', 'VOIDED', 'VOID'], true) || $revertReason !== '';

            if ($isVoided) {
                $voidedCount++;
                $voidedAmount += $amt;
            } elseif (in_array($stUpper, InvoiceSyncService::COLLECTED_STATUSES, true)) {
                $totalCharged += $amt;
                $paidCount++;
            } elseif (strpos($stUpper, 'DECLIN') !== false) {
                $declinedCount++;
            } else {
                $pendingCount++;
            }
            if ($lastChargeDate === null && !empty($r['date'])) {
                $lastChargeDate = (string)$r['date'];
            }

            $invKey = strtoupper(trim($invStr));
            $linkedTx = $txByPt[$pid] ?? ($invKey !== '' ? ($txByInv[$invKey] ?? null) : null);

            $history[] = [
                'proc_trackerid'     => $pid,
                'pay_id'             => !empty($r['pay_id']) ? (int)$r['pay_id'] : null,
                'customer_id'        => (int)($r['customer_id'] ?? $customerId),
                'erp_invoice_id'     => $erpInvId,
                'doc_type'           => $docMeta['type'],
                'doc_type_label'     => $docMeta['label'],
                'date'               => $r['date'] ?? null,
                'ccdigit'            => (string)($r['ccdigit'] ?? ''),
                'pharmacy_name'      => (string)($r['pharmacy_name'] ?? ''),
                'inv_number'         => $invStr,
                'processed_amount'   => $amt,
                'authorization_form' => $authFormStr,
                'payment_method'     => (string)($r['payment_method'] ?? ''),
                'trans_number'       => (string)($r['trans_number'] ?? ''),
                'auth_code'          => (string)($r['auth_code'] ?? ''),
                'charged_by_name'    => (string)($r['charged_by_name'] ?? ''),
                'receipt_emailed_to' => (string)($r['receipt_emailed_to'] ?? ''),
                'receipt_emailed_at' => !empty($r['receipt_emailed_at']) ? self::formatEtTimestamp((string)$r['receipt_emailed_at']) : '',
                'status'             => InvoiceSyncService::canonicalizePaidAlias((string)($r['status'] ?? 'PENDING')) ?: 'PENDING',
                'is_voided'          => $isVoided,
                'email'              => (string)($r['email'] ?? ''),
                'notes'              => $notesStr,
                'revert_reason'      => $revertReason,
                'reverted_by'        => (string)($r['reverted_by'] ?? ''),
                'reverted_at'        => !empty($r['reverted_at']) ? self::formatEtTimestamp((string)$r['reverted_at']) : '',
                'transaction'        => $linkedTx,
                'logs'               => $logsByPt[$pid] ?? [],
                'receipt_pdf_url'    => '/api/payments?action=receipt_pdf&proc_trackerid=' . $pid,
            ];
        }

        // Combined chronological audit logs: payment_charge_logs + sensitive_access_logs + process_tracker_logs
        $auditLogs = [];
        if (Connection::tableExists($conn, 'payment_charge_logs')) {
            $resolvedCustomerId = $customerId;
            if ($resolvedCustomerId <= 0 && $payId > 0) {
                $payOwner = Connection::fetchOne($conn, 'SELECT customer_id FROM payment WHERE pay_id = ? LIMIT 1', 'i', [$payId]);
                $resolvedCustomerId = (int)($payOwner['customer_id'] ?? 0);
            }

            $pclWhere = [];
            $pclTypes = '';
            $pclParams = [];
            if ($payId > 0) {
                if ($resolvedCustomerId > 0 && $resolvedLast4 !== '') {
                    $pclWhere[] = '(pay_id = ? OR (card_last4 = ? AND customer_id = ?) OR (pay_id IS NULL AND customer_id = ?))';
                    array_push($pclParams, $payId, $resolvedLast4, $resolvedCustomerId, $resolvedCustomerId);
                    $pclTypes .= 'isii';
                } elseif ($resolvedCustomerId > 0) {
                    $pclWhere[] = '(pay_id = ? OR (pay_id IS NULL AND customer_id = ?))';
                    array_push($pclParams, $payId, $resolvedCustomerId);
                    $pclTypes .= 'ii';
                } else {
                    $pclWhere[] = 'pay_id = ?';
                    $pclParams[] = $payId;
                    $pclTypes .= 'i';
                }
            } else {
                $pclWhere[] = 'customer_id = ?';
                $pclParams[] = $resolvedCustomerId;
                $pclTypes .= 'i';
            }
            $pclRows = Connection::fetchAll(
                $conn,
                'SELECT * FROM payment_charge_logs WHERE ' . implode(' AND ', $pclWhere) . ' ORDER BY created_at DESC, charge_log_id DESC LIMIT 150',
                $pclTypes,
                $pclParams
            );
            foreach ($pclRows as $lr) {
                $auditLogs[] = [
                    'source'          => 'charge_log',
                    'id'              => 'pcl-' . $lr['charge_log_id'],
                    'action_type'     => (string)$lr['action_type'],
                    'status'          => InvoiceSyncService::canonicalizePaidAlias((string)($lr['status'] ?? '')),
                    'amount'          => (float)($lr['amount'] ?? 0),
                    'invoice_no'      => (string)($lr['invoice_no'] ?? ''),
                    'card_last4'      => (string)($lr['card_last4'] ?? ''),
                    'auth_code'       => (string)($lr['auth_code'] ?? ''),
                    'trans_number'    => (string)($lr['trans_number'] ?? ''),
                    'actor_name'      => (string)($lr['actor_name'] ?? ''),
                    'actor_role'      => (string)($lr['actor_role'] ?? ''),
                    'recipient_email' => (string)($lr['recipient_email'] ?? ''),
                    'details'         => (string)($lr['details'] ?? ''),
                    'ip_address'      => (string)($lr['ip_address'] ?? ''),
                    'created_at'      => (string)$lr['created_at'],
                    'formatted_date'  => self::formatEtTimestamp((string)$lr['created_at']),
                ];
            }
        }

        if (Connection::tableExists($conn, 'sensitive_access_logs') && ($customerId > 0 || $payId > 0)) {
            $salSql = $payId > 0
                ? 'SELECT * FROM sensitive_access_logs WHERE (reference_type = "payment" AND reference_id = ?) OR (customer_id = ? AND reference_type = "payment") ORDER BY created_at DESC LIMIT 80'
                : 'SELECT * FROM sensitive_access_logs WHERE customer_id = ? ORDER BY created_at DESC LIMIT 80';
            $salParams = $payId > 0 ? [$payId, $customerId] : [$customerId];
            $salTypes = $payId > 0 ? 'ii' : 'i';
            $salRows = Connection::fetchAll($conn, $salSql, $salTypes, $salParams);
            foreach ($salRows as $sr) {
                $auditLogs[] = [
                    'source'          => 'vault_access',
                    'id'              => 'sal-' . $sr['log_id'],
                    'action_type'     => (string)$sr['action'],
                    'status'          => (string)($sr['status'] ?? ''),
                    'amount'          => 0,
                    'invoice_no'      => '',
                    'card_last4'      => '',
                    'auth_code'       => '',
                    'trans_number'    => '',
                    'actor_name'      => (string)($sr['user_email'] ?? ''),
                    'actor_role'      => (string)($sr['user_role'] ?? ''),
                    'recipient_email' => '',
                    'details'         => (string)($sr['details'] ?? ''),
                    'ip_address'      => (string)($sr['ip_address'] ?? ''),
                    'created_at'      => (string)$sr['created_at'],
                    'formatted_date'  => self::formatEtTimestamp((string)$sr['created_at']),
                ];
            }
        }

        usort($auditLogs, static fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));

        // Fetch pending / unpaid registered invoices for this customer that aren't already in charge history
        $pendingInvoices = [];
        $pendingInvoicesAmount = 0.0;
        $includePendingInvoices = ($statusNorm === '' || $statusNorm === 'ALL' || $statusNorm === 'PENDING');
        if ($includePendingInvoices && $customerId > 0) {
            $registeredInvKeys = [];
            foreach ($history as $h) {
                $k = ErpService::normalizeInvoiceNoKey((string)($h['inv_number'] ?? ''));
                if ($k !== '') {
                    $registeredInvKeys[$k] = true;
                }
            }

            if (Connection::tableExists($conn, 'erp_invoices')) {
                $hasBalCols = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
                $balExpr = $hasBalCols
                    ? 'COALESCE(balance_due, GREATEST(0, total_amount - amount_paid - credit_applied))'
                    : 'total_amount';
                $erpOpen = Connection::fetchAll(
                    $conn,
                    "SELECT erp_invoice_id, invoice_no, invoice_date, due_date, total_amount, {$balExpr} AS balance_due, status
                     FROM erp_invoices
                     WHERE customer_id = ?
                       AND LOWER(COALESCE(status, '')) NOT IN ('paid', 'cancelled', 'draft')
                       AND {$balExpr} > 0.004
                     ORDER BY invoice_date DESC, erp_invoice_id DESC
                     LIMIT 100",
                    'i',
                    [$customerId]
                );
                foreach ($erpOpen as $er) {
                    $invNo = trim((string)($er['invoice_no'] ?? ''));
                    $k = ErpService::normalizeInvoiceNoKey($invNo);
                    if ($invNo === '' || isset($registeredInvKeys[$k])) {
                        continue;
                    }
                    $registeredInvKeys[$k] = true;
                    $bal = round((float)$er['balance_due'], 2);
                    $pendingInvoicesAmount += $bal;
                    $pendingInvoices[] = [
                        'source'         => 'erp',
                        'erp_invoice_id' => (int)$er['erp_invoice_id'],
                        'mgptracker_id'  => null,
                        'invoice_no'     => $invNo,
                        'invoice_date'   => (string)($er['invoice_date'] ?? ''),
                        'due_date'       => (string)($er['due_date'] ?? ''),
                        'total_amount'   => round((float)$er['total_amount'], 2),
                        'balance_due'    => $bal,
                        'status'         => (string)($er['status'] ?: 'PENDING'),
                    ];
                }
            }

            if (Connection::tableExists($conn, 'mgp_maintracker')) {
                $custNameRow = Connection::fetchOne($conn, 'SELECT customer_name FROM customer WHERE customer_id = ? LIMIT 1', 'i', [$customerId]);
                $custNameStr = trim((string)($custNameRow['customer_name'] ?? ''));
                $hasMtBal = Connection::columnExists($conn, 'mgp_maintracker', 'balance_due');
                $hasMtErp = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
                $mtBalExpr = $hasMtBal ? 'COALESCE(balance_due, total_amount)' : 'total_amount';
                $mtErpExpr = $hasMtErp ? 'erp_invoice_id' : 'NULL AS erp_invoice_id';

                $mtOpen = Connection::fetchAll(
                    $conn,
                    "SELECT mgptracker_id, {$mtErpExpr}, inv_no, date, due_date, total_amount, {$mtBalExpr} AS balance_due, payment_status
                     FROM mgp_maintracker
                     WHERE (customerID = ? " . ($custNameStr !== '' ? 'OR UPPER(TRIM(account_name)) = UPPER(TRIM(?))' : '') . ")
                       AND (is_deleted = 0 OR is_deleted IS NULL)
                       AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'CANCELLED', 'DECLINE')
                     ORDER BY date DESC, mgptracker_id DESC
                     LIMIT 100",
                    $custNameStr !== '' ? 'is' : 'i',
                    $custNameStr !== '' ? [$customerId, $custNameStr] : [$customerId]
                );
                foreach ($mtOpen as $mr) {
                    $invNo = trim((string)($mr['inv_no'] ?? ''));
                    $k = ErpService::normalizeInvoiceNoKey($invNo);
                    if ($invNo === '' || isset($registeredInvKeys[$k])) {
                        continue;
                    }
                    $registeredInvKeys[$k] = true;
                    $bal = round((float)preg_replace('/[^0-9.]/', '', (string)($mr['balance_due'] ?? $mr['total_amount'] ?? '0')), 2);
                    $pendingInvoicesAmount += $bal;
                    $pendingInvoices[] = [
                        'source'         => 'tracker',
                        'erp_invoice_id' => !empty($mr['erp_invoice_id']) ? (int)$mr['erp_invoice_id'] : null,
                        'mgptracker_id'  => (int)$mr['mgptracker_id'],
                        'invoice_no'     => $invNo,
                        'invoice_date'   => (string)($mr['date'] ?? ''),
                        'due_date'       => (string)($mr['due_date'] ?? ''),
                        'total_amount'   => round((float)preg_replace('/[^0-9.]/', '', (string)($mr['total_amount'] ?? '0')), 2),
                        'balance_due'    => $bal,
                        'status'         => InvoiceSyncService::canonicalizePaidAlias((string)($mr['payment_status'] ?? '')) ?: 'PENDING',
                    ];
                }
            }
        }

        return [
            'history'          => $history,
            'pending_invoices' => $pendingInvoices,
            'audit_logs'       => array_slice($auditLogs, 0, 200),
            'summary'          => [
                'total_charged'           => round($totalCharged, 2),
                'charge_count'            => count($history),
                'paid_count'              => $paidCount,
                'declined_count'          => $declinedCount,
                'pending_count'           => $pendingCount,
                'voided_count'            => $voidedCount,
                'voided_amount'           => round($voidedAmount, 2),
                'pending_invoices_count'  => count($pendingInvoices),
                'pending_invoices_amount' => round($pendingInvoicesAmount, 2),
                'last_charge_date'        => $lastChargeDate,
            ],
        ];
    }

    private static function inferOneUpDocType(string $invNumber, ?int $erpInvoiceId, string $notes, string $authForm): array
    {
        $inv = strtoupper(trim($invNumber));
        $ctx = strtoupper(trim($invNumber . ' ' . $notes . ' ' . $authForm));

        if (preg_match('/^(CM[-_\s#]?|CREDIT\s*MEMO)/i', $inv) || strpos($ctx, 'CREDIT MEMO') !== false) {
            return ['type' => 'CM', 'label' => 'Credit Memo'];
        }
        if (preg_match('/^(QT[-_\s#]?|Q-|QUOTE)/i', $inv) || strpos($ctx, 'QUOTE') !== false) {
            return ['type' => 'QUOTE', 'label' => 'Quote'];
        }
        if (preg_match('/^(SO[-_\s#]?|SALES\s*ORDER)/i', $inv) || strpos($ctx, 'SALES ORDER') !== false) {
            return ['type' => 'SO', 'label' => 'Sales Order'];
        }
        if (preg_match('/^(PO[-_\s#]?|PURCHASE\s*ORDER)/i', $inv) || strpos($ctx, 'PURCHASE ORDER') !== false) {
            return ['type' => 'PO', 'label' => 'Purchase Order'];
        }
        if (preg_match('/^(RN[-_\s#]?|RECEIVING)/i', $inv) || strpos($ctx, 'RECEIVING NOTE') !== false) {
            return ['type' => 'RN', 'label' => 'Receiving Note'];
        }
        if (preg_match('/^(STMT[-_\s#]?|STATEMENT)/i', $inv) || strpos($ctx, 'STATEMENT') !== false) {
            return ['type' => 'STMT', 'label' => 'Customer Statement'];
        }
        if (strpos($ctx, 'PAYMENT BREAKDOWN') !== false || strpos($ctx, 'INCOME BREAKDOWN') !== false || strpos($ctx, 'PAYABLE REPORT') !== false) {
            return ['type' => 'ACCT', 'label' => 'Accounting & Reports'];
        }
        if (($erpInvoiceId !== null && $erpInvoiceId > 0) || $inv !== '') {
            return ['type' => 'INV', 'label' => 'Invoice'];
        }
        return ['type' => 'GENERAL', 'label' => 'Direct Charge'];
    }

    private static function formatEtTimestamp(string $raw): string
    {
        $clean = trim($raw);
        if ($clean === '' || $clean === '0000-00-00 00:00:00') {
            return '';
        }
        try {
            $dt = new DateTime($clean, new DateTimeZone('UTC'));
            $dt->setTimezone(new DateTimeZone('America/New_York'));
            return $dt->format('M d, Y h:i A') . ' ET';
        } catch (\Throwable $e) {
            return $clean;
        }
    }

    // ------------------------------------------------------------------
    // Specific Customer Payment Profile Page
    // ------------------------------------------------------------------

    public static function getCustomerPaymentProfile(mysqli $conn, int $customerId): ?array
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        if ($customerId <= 0) {
            return null;
        }

        $customer = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_no, customer_name, dba, customer_phone, customer_email, customer_fax,
                    shipping_address, billing_address, customer_contact, pharmacy_status, payment_terms_label, sales_rep
             FROM customer
             WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL)
             LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$customer) {
            return null;
        }

        $paymentsList = PaymentVaultGateService::listPayments($conn, '', 'All', 'All', 1, 200, $customerId);
        $methods = $paymentsList['rows'];

        // Open / unpaid invoices from OneUp ERP + Main Tracker
        $openInvoices = [];
        $seenNos = [];
        if (Connection::tableExists($conn, 'erp_invoices')) {
            $hasBalCols = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
            $balExpr = $hasBalCols
                ? 'COALESCE(balance_due, GREATEST(0, total_amount - amount_paid - credit_applied))'
                : 'total_amount';
            $erpRows = Connection::fetchAll(
                $conn,
                "SELECT erp_invoice_id, invoice_no, invoice_date, due_date, total_amount, {$balExpr} AS balance_due, status
                 FROM erp_invoices
                 WHERE customer_id = ?
                   AND LOWER(COALESCE(status, '')) NOT IN ('paid', 'cancelled', 'draft')
                   AND {$balExpr} > 0.004
                 ORDER BY invoice_date DESC, erp_invoice_id DESC
                 LIMIT 100",
                'i',
                [$customerId]
            );
            foreach ($erpRows as $er) {
                $no = strtoupper(trim((string)$er['invoice_no']));
                $seenNos[$no] = true;
                $openInvoices[] = [
                    'source'         => 'erp',
                    'erp_invoice_id' => (int)$er['erp_invoice_id'],
                    'mgptracker_id'  => null,
                    'invoice_no'     => (string)$er['invoice_no'],
                    'invoice_date'   => (string)($er['invoice_date'] ?? ''),
                    'due_date'       => (string)($er['due_date'] ?? ''),
                    'total_amount'   => round((float)$er['total_amount'], 2),
                    'balance_due'    => round((float)$er['balance_due'], 2),
                    'status'         => (string)$er['status'],
                ];
            }
        }

        if (Connection::tableExists($conn, 'mgp_maintracker')) {
            $hasMtBal = Connection::columnExists($conn, 'mgp_maintracker', 'balance_due');
            $hasMtErp = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
            $mtBalExpr = $hasMtBal ? 'COALESCE(balance_due, total_amount)' : 'total_amount';
            $mtErpExpr = $hasMtErp ? 'erp_invoice_id' : 'NULL AS erp_invoice_id';
            $mtRows = Connection::fetchAll(
                $conn,
                "SELECT mgptracker_id, {$mtErpExpr}, inv_no, date, due_date, total_amount, {$mtBalExpr} AS balance_due, payment_status
                 FROM mgp_maintracker
                 WHERE (customerID = ? OR UPPER(TRIM(account_name)) = UPPER(TRIM(?)))
                   AND (is_deleted = 0 OR is_deleted IS NULL)
                   AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'CANCELLED', 'DECLINE')
                 ORDER BY date DESC, mgptracker_id DESC
                 LIMIT 100",
                'is',
                [$customerId, (string)$customer['customer_name']]
            );
            foreach ($mtRows as $mr) {
                $no = strtoupper(trim((string)($mr['inv_no'] ?? '')));
                if ($no === '' || isset($seenNos[$no])) {
                    continue;
                }
                $seenNos[$no] = true;
                $openInvoices[] = [
                    'source'         => 'tracker',
                    'erp_invoice_id' => !empty($mr['erp_invoice_id']) ? (int)$mr['erp_invoice_id'] : null,
                    'mgptracker_id'  => (int)$mr['mgptracker_id'],
                    'invoice_no'     => (string)$mr['inv_no'],
                    'invoice_date'   => (string)($mr['date'] ?? ''),
                    'due_date'       => (string)($mr['due_date'] ?? ''),
                    'total_amount'   => round((float)($mr['total_amount'] ?? 0), 2),
                    'balance_due'    => round((float)($mr['balance_due'] ?? 0), 2),
                    'status'         => InvoiceSyncService::canonicalizePaidAlias((string)($mr['payment_status'] ?? '')) ?: 'PENDING',
                ];
            }
        }

        $chargeData = self::getDetailedChargeHistory($conn, $customerId);
        $openBalance = array_reduce($openInvoices, static fn($acc, $inv) => $acc + (float)$inv['balance_due'], 0.0);
        $activeMethods = count(array_filter($methods, static fn($m) => strtoupper((string)($m['customer_status'] ?? '')) === 'AVAILABLE'));

        return [
            'customer'       => $customer,
            'payments'       => $methods,
            'open_invoices'  => $openInvoices,
            'charge_history' => $chargeData['history'],
            'audit_logs'     => $chargeData['audit_logs'],
            'summary'        => [
                'total_charged'       => $chargeData['summary']['total_charged'],
                'charge_count'        => $chargeData['summary']['charge_count'],
                'open_balance'        => round($openBalance, 2),
                'open_invoices_count' => count($openInvoices),
                'active_methods'      => $activeMethods,
                'total_methods'       => count($methods),
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Manual Authorization (Charge Card + Sync + Auto-Email CC/Invoice)
    // ------------------------------------------------------------------

    public static function processManualAuthorization(mysqli $conn, array $input): array
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        InvoiceSyncService::ensureAccountingSchema($conn);

        $customerId = (int)($input['customer_id'] ?? 0);
        $payId      = (int)($input['pay_id'] ?? 0);
        $amount     = round((float)($input['amount'] ?? 0), 2);
        $chargeDate = trim((string)($input['charge_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $chargeDate)) {
            $chargeDate = date('Y-m-d');
        }

        $invNumber    = normalize_upper($input['inv_number'] ?? '');
        $erpInvoiceId = (int)($input['erp_invoice_id'] ?? 0);
        $status       = strtoupper(InvoiceSyncService::canonicalizePaidAlias(normalize_upper($input['status'] ?? 'PAID')));
        $allowedStatuses = ['PAID', 'PENDING', 'DECLINED', 'TO PROCESS'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = 'PAID';
        }

        $idempotencyKey = trim((string)($input['idempotency_key'] ?? $_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? ''));
        $idempotencyKey = preg_replace('/[^A-Za-z0-9._:-]/', '', $idempotencyKey) ?? '';
        if (strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 80) {
            throw new \InvalidArgumentException('A valid idempotency_key (8–80 characters) is required for manual authorization.');
        }

        $authCode = normalize_upper($input['auth_code'] ?? '');
        if ($authCode === '') {
            $authCode = 'AUTH-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        }

        $transNumberRaw = trim((string)($input['trans_number'] ?? ''));
        if ($transNumberRaw === '' || $transNumberRaw === '0') {
            $transNumberRaw = date('ymdHis') . random_int(10, 99);
        }

        $actorId   = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Accounting');
        $actorRole = (string)($_SESSION['user_type'] ?? '');
        $authorizedBy = normalize_upper($input['authorized_by'] ?? $actorName);
        $notes        = normalize_note($input['notes'] ?? '');

        $sendEmail      = filter_var($input['send_email'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $recipientEmail = normalize_email($input['recipient_email'] ?? '');
        $ccEmails       = trim((string)($input['cc_emails'] ?? ''));
        $emailSubject   = trim((string)($input['email_subject'] ?? ''));
        $emailMessage   = trim((string)($input['email_message'] ?? ''));

        if ($customerId <= 0 || $payId <= 0) {
            throw new \InvalidArgumentException('Customer and payment card are required.');
        }
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Charge amount must be greater than $0.00.');
        }

        $customer = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_no, customer_name, customer_email, billing_address FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$customer) {
            throw new \RuntimeException('Customer not found.', 404);
        }

        $payment = Connection::fetchOne(
            $conn,
            'SELECT * FROM payment WHERE pay_id = ? AND customer_id = ? LIMIT 1',
            'ii',
            [$payId, $customerId]
        );
        if (!$payment) {
            throw new \RuntimeException('Selected payment card does not belong to this customer.', 404);
        }

        if ($recipientEmail === '') {
            $recipientEmail = normalize_email((string)($customer['customer_email'] ?? ''));
        }

        $last4 = trim((string)($payment['customer_cc_last4'] ?? ''));
        $mop   = normalize_upper($payment['customer_mop'] ?? 'CREDIT CARD');
        $pharmName = normalize_upper((string)$customer['customer_name']);

        // Validate credit card number & expiration locally before authorizing
        $cardValidation = null;
        if ($mop === 'CREDIT CARD') {
            $requireValidCard = ($status !== 'DECLINED');
            $cardValidation = CardValidatorService::validateStoredPaymentMethod(
                $conn,
                $payment,
                '',
                [
                    'require_valid' => $requireValidCard,
                    'allow_expired' => !$requireValidCard,
                    'log_activity'  => false,
                ]
            );
            if ($cardValidation === null && $requireValidCard) {
                $expYmFallback = PaymentMethodMutationService::parseExpYm((string)($payment['customer_exp'] ?? $payment['expiration'] ?? ''));
                if ($expYmFallback !== null && PaymentMethodMutationService::isExpYmPast($expYmFallback)) {
                    throw new \InvalidArgumentException('Card expiration date is expired. Please update the card before charging.');
                }
            }
        }

        // Auto-resolve erp_invoice_id by invoice number if not passed
        if ($erpInvoiceId <= 0 && $invNumber !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            $invMatch = Connection::fetchOne(
                $conn,
                'SELECT erp_invoice_id FROM erp_invoices WHERE customer_id = ? AND UPPER(TRIM(invoice_no)) = ? LIMIT 1',
                'is',
                [$customerId, $invNumber]
            );
            if ($invMatch) {
                $erpInvoiceId = (int)$invMatch['erp_invoice_id'];
            }
        }
        $erpInvParam = $erpInvoiceId > 0 ? $erpInvoiceId : null;
        $transNumDigits = preg_replace('/\D+/', '', $transNumberRaw);
        $transNumDb = $transNumDigits !== '' ? $transNumDigits : (string)time();

        $hasIdempCol = Connection::columnExists($conn, 'process_tracker', 'idempotency_key');
        $hasErpInvTable = Connection::tableExists($conn, 'erp_invoices');
        $conn->begin_transaction();
        try {
            if ($erpInvoiceId > 0 && $hasErpInvTable) {
                $lockedInv = Connection::fetchOne(
                    $conn,
                    'SELECT erp_invoice_id, invoice_no, status, total_amount, amount_paid, credit_applied FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1 FOR UPDATE',
                    'i',
                    [$erpInvoiceId]
                );
                if (!$lockedInv) {
                    throw new \RuntimeException('Target invoice not found.', 404);
                }
                $invStatUpper = strtoupper(trim((string)($lockedInv['status'] ?? '')));
                if ($invStatUpper === 'CANCELLED') {
                    throw new \RuntimeException('Cannot authorize payment on a Cancelled invoice.', 409);
                }
                if ($status !== 'DECLINED') {
                    $invTotal = round((float)($lockedInv['total_amount'] ?? 0), 2);
                    $invPaid = round((float)($lockedInv['amount_paid'] ?? 0), 2);
                    $invCredit = round((float)($lockedInv['credit_applied'] ?? 0), 2);
                    $invBalDue = max(0.0, round($invTotal - $invPaid - $invCredit, 2));
                    if ($invStatUpper === 'PAID' || ($invTotal > 0.004 && $invBalDue <= 0.004)) {
                        throw new \RuntimeException('This invoice is already fully paid.', 409);
                    }
                    if ($status === 'PAID' && $invTotal > 0.004 && $amount > ($invBalDue + 0.004)) {
                        throw new \RuntimeException(
                            'Charge amount ($' . number_format($amount, 2) . ') exceeds remaining invoice balance ($' . number_format($invBalDue, 2) . ').',
                            409
                        );
                    }
                }
            }
            if ($hasIdempCol) {
                $existingCharge = Connection::fetchOne(
                    $conn,
                    'SELECT proc_trackerid FROM process_tracker WHERE idempotency_key = ? LIMIT 1 FOR UPDATE',
                    's',
                    [$idempotencyKey]
                );
                if ($existingCharge) {
                    throw new \RuntimeException('Duplicate manual authorization request (idempotency key already used).', 409);
                }
                $procTrackerId = Connection::insert(
                    $conn,
                    "INSERT INTO process_tracker
                        (customer_id, pay_id, erp_invoice_id, idempotency_key, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, payment_method, trans_number, auth_code, charged_by, charged_by_name, status, email, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    'iiisssssdssssissss',
                    [
                        $customerId,
                        $payId,
                        $erpInvParam,
                        $idempotencyKey,
                        $chargeDate,
                        $last4,
                        $pharmName,
                        $invNumber,
                        $amount,
                        $authorizedBy,
                        $mop,
                        $transNumDb,
                        $authCode,
                        $actorId,
                        $actorName,
                        $status,
                        $recipientEmail,
                        $notes,
                    ]
                );
            } else {
                $procTrackerId = Connection::insert(
                    $conn,
                    "INSERT INTO process_tracker
                        (customer_id, pay_id, erp_invoice_id, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, payment_method, trans_number, auth_code, charged_by, charged_by_name, status, email, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    'iiissssdssssissss',
                    [
                        $customerId,
                        $payId,
                        $erpInvParam,
                        $chargeDate,
                        $last4,
                        $pharmName,
                        $invNumber,
                        $amount,
                        $authorizedBy,
                        $mop,
                        $transNumDb,
                        $authCode,
                        $actorId,
                        $actorName,
                        $status,
                        $recipientEmail,
                        $notes,
                    ]
                );
            }

            $valSummary = is_array($cardValidation)
                ? (' | Validator: ' . ($cardValidation['brand'] ?: 'Card') . ' (' . ($cardValidation['is_valid'] ? 'VALID' : 'INVALID') . ($cardValidation['risk_level'] ? ', Risk: ' . $cardValidation['risk_level'] : '') . ')')
                : '';
            $ptLogDesc = strtoupper($actorName) . " processed Manual Authorization ({$mop} •••• {$last4}) for {$pharmName}: $" . number_format($amount, 2)
                . ($invNumber !== '' ? " | Inv: {$invNumber}" : '')
                . " | Auth: {$authCode} | Trans #: {$transNumDb} | Status: {$status}{$valSummary}";
            if (Connection::tableExists($conn, 'process_tracker_logs')) {
                Connection::execute(
                    $conn,
                    'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                    'is',
                    [$procTrackerId, $ptLogDesc]
                );
            }

            $transId = null;
            $isPaidStatus = in_array($status, InvoiceSyncService::PAID_TRIGGER_STATUSES, true);
            if ($isPaidStatus) {
                $cardLabel = trim((string)($payment['card_name'] ?: $mop));
                $txAmtStr = number_format($amount, 2, '.', '');
                $transId = self::insertLedgerTransactionRow($conn, [
                    'customer_id'    => $customerId,
                    'proc_trackerid' => $procTrackerId,
                    'erp_invoice_id' => $erpInvParam,
                    'trans_date'     => $chargeDate,
                    'trans_invoice'  => $invNumber,
                    'trans_sales'    => $txAmtStr,
                    'trans_no'       => $transNumDb,
                    'trans_status'   => 'SUCCESS',
                    'trans_cc'       => $last4,
                    'trans_user'     => strtoupper($actorName),
                    'card_used'      => $cardLabel,
                    'customer_name'  => $pharmName,
                    'ar_comment'     => $notes,
                ]);
            }

            if ($invNumber !== '' || $erpInvoiceId > 0) {
                InvoiceSyncService::recalculateInvoiceSettlement(
                    $conn,
                    $erpInvParam,
                    null,
                    $invNumber,
                    $customerId,
                    $mop,
                    $chargeDate
                );
            }

            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'         => $payId,
                'customer_id'    => $customerId,
                'proc_trackerid' => $procTrackerId,
                'trans_id'       => $transId,
                'erp_invoice_id' => $erpInvParam,
                'invoice_no'     => $invNumber,
                'card_last4'     => $last4,
                'action_type'    => 'MANUAL_CHARGE',
                'amount'         => $amount,
                'auth_code'      => $authCode,
                'trans_number'   => $transNumDb,
                'status'         => $status,
                'actor_id'       => $actorId,
                'actor_name'     => $actorName,
                'actor_role'     => $actorRole,
                'details'        => $ptLogDesc,
            ]);

            AuditLogService::writeActivity($conn, $ptLogDesc, 'Payment');

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            if ($e instanceof \RuntimeException && str_contains($e->getMessage(), 'Duplicate entry')) {
                throw new \RuntimeException('Duplicate manual authorization request detected.', 409, $e);
            }
            throw $e;
        }

        // Send Receipt + Invoice Email after commit (so SMTP issues never roll back a recorded charge)
        $emailSent = false;
        $emailTo = $recipientEmail;
        $emailError = '';
        if ($sendEmail) {
            if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                $emailError = 'No valid registered pharmacy email address provided.';
                PaymentVaultGateService::logChargeActivity($conn, [
                    'pay_id'          => $payId,
                    'customer_id'     => $customerId,
                    'proc_trackerid'  => $procTrackerId,
                    'erp_invoice_id'  => $erpInvParam,
                    'invoice_no'      => $invNumber,
                    'card_last4'      => $last4,
                    'action_type'     => 'EMAIL_SKIPPED',
                    'amount'          => $amount,
                    'auth_code'       => $authCode,
                    'trans_number'    => $transNumDb,
                    'status'          => 'SKIPPED',
                    'recipient_email' => $recipientEmail,
                    'details'         => $emailError,
                ]);
            } else {
                try {
                    $mailRes = self::sendChargeReceiptEmail($conn, $procTrackerId, $recipientEmail, $ccEmails, $emailSubject, $emailMessage);
                    $emailSent = true;
                    $emailTo = $mailRes['sent_to'];
                } catch (\Throwable $mailEx) {
                    $emailError = $mailEx->getMessage();
                    error_log('Manual Auth receipt email failed: ' . $emailError);
                }
            }
        }

        return [
            'proc_trackerid'  => $procTrackerId,
            'trans_id'        => $transId,
            'trans_number'    => $transNumDb,
            'auth_code'       => $authCode,
            'amount'          => $amount,
            'status'          => $status,
            'card_validation' => $cardValidation,
            'email_sent'      => $emailSent,
            'email_to'        => $emailTo,
            'email_error'     => $emailError,
            'receipt_pdf_url' => '/api/payments?action=receipt_pdf&proc_trackerid=' . $procTrackerId,
        ];
    }

    /**
     * Extract up to 18 numeric digits safe for BIGINT process_tracker.trans_number.
     */
    public static function extractTrackerNumericId(string $raw, bool $fallbackToTime = false): string
    {
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits !== '') {
            return substr($digits, 0, 18);
        }
        return $fallbackToTime ? (string)time() : '0';
    }

    /**
     * Maps transaction.trans_status values to process_tracker status strings.
     */
    public static function normalizeTransactionStatusForProcessTracker(string $status): string
    {
        $upper = strtoupper(trim($status));
        if ($upper === 'SUCCESS' || $upper === 'PAID IN ONE UP') {
            return 'PAID';
        }
        return $upper !== '' ? $upper : 'PENDING';
    }

    /**
     * Resolves matching erp_invoice_id and mgp_maintracker ID for a customer & invoice number.
     *
     * @return array{erp_invoice_id:?int,main_tracker_id:?int,invoice_no:string}
     */
    public static function resolveInvoiceMatchForCustomer(
        mysqli $conn,
        int $customerId,
        string $invNumber,
        int $explicitErpInvoiceId = 0
    ): array {
        $cleanInv = normalize_upper($invNumber);
        $normKey = strtoupper(preg_replace('/[\s#]+/', '', trim($invNumber)) ?? '');
        $erpInvoiceId = null;
        $trackerId = null;

        if ($explicitErpInvoiceId > 0 && Connection::tableExists($conn, 'erp_invoices')) {
            $row = Connection::fetchOne(
                $conn,
                'SELECT erp_invoice_id, main_tracker_id, invoice_no FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1',
                'i',
                [$explicitErpInvoiceId]
            );
            if ($row) {
                $erpInvoiceId = (int)$row['erp_invoice_id'];
                if (!empty($row['main_tracker_id'])) {
                    $trackerId = (int)$row['main_tracker_id'];
                }
                if ($cleanInv === '' && !empty($row['invoice_no'])) {
                    $cleanInv = normalize_upper((string)$row['invoice_no']);
                }
            }
        }

        if ($erpInvoiceId === null && $cleanInv !== '' && $cleanInv !== 'N/A' && Connection::tableExists($conn, 'erp_invoices')) {
            $invMatch = $customerId > 0
                ? Connection::fetchOne(
                    $conn,
                    'SELECT erp_invoice_id, main_tracker_id FROM erp_invoices WHERE customer_id = ? AND UPPER(TRIM(invoice_no)) = ? LIMIT 1',
                    'is',
                    [$customerId, $cleanInv]
                )
                : null;
            if (!$invMatch && $customerId > 0 && $normKey !== '') {
                $invMatch = Connection::fetchOne(
                    $conn,
                    "SELECT erp_invoice_id, main_tracker_id FROM erp_invoices WHERE customer_id = ? AND REPLACE(REPLACE(UPPER(TRIM(invoice_no)), '#', ''), ' ', '') = ? LIMIT 1",
                    'is',
                    [$customerId, $normKey]
                );
            }
            if ($invMatch) {
                $erpInvoiceId = (int)$invMatch['erp_invoice_id'];
                if (!empty($invMatch['main_tracker_id'])) {
                    $trackerId = (int)$invMatch['main_tracker_id'];
                }
            }
        }

        if ($trackerId === null && Connection::tableExists($conn, 'mgp_maintracker')) {
            $mtRow = null;
            if ($erpInvoiceId !== null && Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')) {
                $mtRow = Connection::fetchOne(
                    $conn,
                    'SELECT mgptracker_id FROM mgp_maintracker WHERE erp_invoice_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                    'i',
                    [$erpInvoiceId]
                );
            }
            if (!$mtRow && $cleanInv !== '' && $cleanInv !== 'N/A' && $customerId > 0) {
                $mtRow = Connection::fetchOne(
                    $conn,
                    'SELECT mgptracker_id FROM mgp_maintracker WHERE customerID = ? AND UPPER(TRIM(inv_no)) = ? AND (is_deleted = 0 OR is_deleted IS NULL) ORDER BY mgptracker_id DESC LIMIT 1',
                    'is',
                    [$customerId, $cleanInv]
                );
                if (!$mtRow && $normKey !== '') {
                    $mtRow = Connection::fetchOne(
                        $conn,
                        "SELECT mgptracker_id FROM mgp_maintracker WHERE customerID = ? AND REPLACE(REPLACE(UPPER(TRIM(inv_no)), '#', ''), ' ', '') = ? AND (is_deleted = 0 OR is_deleted IS NULL) ORDER BY mgptracker_id DESC LIMIT 1",
                        'is',
                        [$customerId, $normKey]
                    );
                }
            }
            if ($mtRow) {
                $trackerId = (int)$mtRow['mgptracker_id'];
            }
        }

        return [
            'erp_invoice_id'  => $erpInvoiceId,
            'main_tracker_id' => $trackerId,
            'invoice_no'      => $cleanInv,
        ];
    }

    /**
     * Inserts a row into `transaction` supporting both modern linked and legacy column sets.
     */
    public static function insertLedgerTransactionRow(mysqli $conn, array $tx): int
    {
        $customerId   = (int)($tx['customer_id'] ?? 0);
        $procTrackerId = !empty($tx['proc_trackerid']) ? (int)$tx['proc_trackerid'] : null;
        $erpInvoiceId = !empty($tx['erp_invoice_id']) ? (int)$tx['erp_invoice_id'] : null;
        $transDate    = (string)($tx['trans_date'] ?? date('Y-m-d'));
        $transInvoice = (string)($tx['trans_invoice'] ?? '');
        $transSales   = (string)($tx['trans_sales'] ?? '0.00');
        $transNo      = (string)($tx['trans_no'] ?? '');
        $transStatus  = mb_substr((string)($tx['trans_status'] ?? 'SUCCESS'), 0, 50);
        $transCc      = (string)($tx['trans_cc'] ?? '');
        $transUser    = (string)($tx['trans_user'] ?? '');
        $cardUsed     = mb_substr((string)($tx['card_used'] ?? 'N/A'), 0, 50);
        $customerName = mb_substr((string)($tx['customer_name'] ?? ''), 0, 50);
        $arComment    = mb_substr((string)($tx['ar_comment'] ?? ''), 0, 255);

        $hasTxExt = Connection::columnExists($conn, 'transaction', 'proc_trackerid');
        if ($hasTxExt) {
            return Connection::insert(
                $conn,
                'INSERT INTO `transaction`
                    (customer_id, proc_trackerid, erp_invoice_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, customer_name, ar_comment)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiissssssssss',
                [
                    $customerId,
                    $procTrackerId,
                    $erpInvoiceId,
                    $transDate,
                    $transInvoice,
                    $transSales,
                    $transNo,
                    $transStatus,
                    $transCc,
                    $transUser,
                    $cardUsed,
                    $customerName,
                    $arComment,
                ]
            );
        }

        return Connection::insert(
            $conn,
            'INSERT INTO `transaction`
                (customer_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, customer_name, ar_comment)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'issssssssss',
            [
                $customerId,
                $transDate,
                $transInvoice,
                $transSales,
                $transNo,
                $transStatus,
                $transCc,
                $transUser,
                $cardUsed,
                $customerName,
                $arComment,
            ]
        );
    }

    /**
     * Creates a collected/attempted `process_tracker` row, or updates an open queue placeholder when eligible,
     * and writes a `process_tracker_logs` audit entry.
     */
    public static function recordProcessTrackerPaymentRow(mysqli $conn, array $opts): ?int
    {
        if (!Connection::tableExists($conn, 'process_tracker')) {
            return null;
        }

        $customerId      = (int)($opts['customer_id'] ?? 0);
        $erpInvParam     = !empty($opts['erp_invoice_id']) ? (int)$opts['erp_invoice_id'] : null;
        $date            = (string)($opts['date'] ?? date('Y-m-d'));
        $ccdigit         = (string)($opts['ccdigit'] ?? '');
        $pharmacyName    = (string)($opts['pharmacy_name'] ?? '');
        $invNumber       = (string)($opts['inv_number'] ?? '');
        $amount          = round((float)($opts['processed_amount'] ?? 0), 2);
        $authForm        = (string)($opts['authorization_form'] ?? '');
        $paymentMethod   = (string)($opts['payment_method'] ?? '');
        $transNumberDb   = (string)($opts['trans_number'] ?? '0');
        $chargedBy       = (int)($opts['charged_by'] ?? 0);
        $chargedByName   = (string)($opts['charged_by_name'] ?? '');
        $status          = (string)($opts['status'] ?? 'PENDING');
        $email           = (string)($opts['email'] ?? '');
        $notes           = (string)($opts['notes'] ?? '');
        $attachQueueMode = (string)($opts['attach_queue_mode'] ?? 'none'); // 'full_unnumbered' | 'any_open' | 'none'
        $logDescription  = trim((string)($opts['log_description'] ?? ''));

        $hasPtExt = Connection::columnExists($conn, 'process_tracker', 'pay_id')
            && Connection::columnExists($conn, 'process_tracker', 'auth_code');
        $hasPtMethod = Connection::columnExists($conn, 'process_tracker', 'payment_method');
        $hasPtErpId  = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');

        $procTrackerId = null;
        if ($attachQueueMode !== 'none' && ($erpInvParam !== null || ($invNumber !== '' && $invNumber !== 'N/A'))) {
            $unnumberedSql = $attachQueueMode === 'full_unnumbered' ? ' AND (trans_number IS NULL OR trans_number = 0)' : '';
            $qRow = null;
            if ($erpInvParam !== null && $hasPtErpId) {
                $qRow = Connection::fetchOne(
                    $conn,
                    "SELECT proc_trackerid, processed_amount FROM process_tracker
                     WHERE erp_invoice_id = ?
                       AND UPPER(TRIM(COALESCE(status, ''))) IN ('', 'PENDING', 'TO PROCESS', 'UNPAID'){$unnumberedSql}
                     ORDER BY proc_trackerid ASC LIMIT 1",
                    'i',
                    [$erpInvParam]
                );
            }
            if (!$qRow && $invNumber !== '' && $invNumber !== 'N/A' && $customerId > 0) {
                $qRow = Connection::fetchOne(
                    $conn,
                    "SELECT proc_trackerid, processed_amount FROM process_tracker
                     WHERE customer_id = ?
                       AND UPPER(TRIM(inv_number)) = ?
                       AND UPPER(TRIM(COALESCE(status, ''))) IN ('', 'PENDING', 'TO PROCESS', 'UNPAID'){$unnumberedSql}
                     ORDER BY proc_trackerid ASC LIMIT 1",
                    'is',
                    [$customerId, $invNumber]
                );
            }

            $eligible = $qRow && (
                $attachQueueMode === 'any_open'
                || $amount >= round((float)($qRow['processed_amount'] ?? 0), 2) - 0.009
            );
            if ($eligible) {
                $procTrackerId = (int)$qRow['proc_trackerid'];
                if ($hasPtExt && $hasPtMethod && $hasPtErpId) {
                    Connection::execute(
                        $conn,
                        'UPDATE process_tracker
                         SET date = ?, ccdigit = ?, pharmacy_name = ?, erp_invoice_id = ?, inv_number = ?, processed_amount = ?, authorization_form = ?, payment_method = ?, trans_number = ?, charged_by = ?, charged_by_name = ?, status = ?, email = ?, notes = ?
                         WHERE proc_trackerid = ?',
                        'sssisdsssissssi',
                        [
                            $date,
                            $ccdigit,
                            $pharmacyName,
                            $erpInvParam,
                            $invNumber,
                            $amount,
                            $authForm,
                            $paymentMethod,
                            $transNumberDb,
                            $chargedBy,
                            $chargedByName,
                            $status,
                            $email,
                            $notes,
                            $procTrackerId,
                        ]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        'UPDATE process_tracker
                         SET date = ?, ccdigit = ?, pharmacy_name = ?, inv_number = ?, processed_amount = ?, authorization_form = ?, trans_number = ?, status = ?, email = ?, notes = ?
                         WHERE proc_trackerid = ?',
                        'ssssdsssssi',
                        [
                            $date,
                            $ccdigit,
                            $pharmacyName,
                            $invNumber,
                            $amount,
                            $authForm,
                            $transNumberDb,
                            $status,
                            $email,
                            $notes,
                            $procTrackerId,
                        ]
                    );
                }
            }
        }

        if ($procTrackerId === null) {
            if ($hasPtExt && $hasPtMethod && $hasPtErpId) {
                $procTrackerId = Connection::insert(
                    $conn,
                    'INSERT INTO process_tracker
                        (customer_id, erp_invoice_id, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, payment_method, trans_number, charged_by, charged_by_name, status, email, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'iissssdsssissss',
                    [
                        $customerId,
                        $erpInvParam,
                        $date,
                        $ccdigit,
                        $pharmacyName,
                        $invNumber,
                        $amount,
                        $authForm,
                        $paymentMethod,
                        $transNumberDb,
                        $chargedBy,
                        $chargedByName,
                        $status,
                        $email,
                        $notes,
                    ]
                );
            } else {
                $procTrackerId = Connection::insert(
                    $conn,
                    'INSERT INTO process_tracker
                        (customer_id, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, trans_number, status, email, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'issssdsssss',
                    [
                        $customerId,
                        $date,
                        $ccdigit,
                        $pharmacyName,
                        $invNumber,
                        $amount,
                        $authForm,
                        $transNumberDb,
                        $status,
                        $email,
                        $notes,
                    ]
                );
            }
        }

        if ($procTrackerId > 0 && $logDescription !== '' && Connection::tableExists($conn, 'process_tracker_logs')) {
            Connection::execute(
                $conn,
                'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                'is',
                [$procTrackerId, $logDescription]
            );
        }

        return $procTrackerId;
    }

    /**
     * Unified Manual Transaction Entry Pipeline:
     * Validates transaction payload, links/creates `process_tracker`, inserts `transaction`,
     * logs charge activity, and recalculates invoice/tracker/Aging settlement when linked.
     */
    public static function recordManualTransaction(mysqli $conn, array $input): array
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        InvoiceSyncService::ensureAccountingSchema($conn);

        $customerId        = (int)($input['customer_pay_id'] ?? $input['customer_id'] ?? 0);
        $transactionDate   = trim((string)($input['transactionDate'] ?? $input['trans_date'] ?? ''));
        $invoiceRaw        = normalize_upper($input['invoice'] ?? $input['inv_number'] ?? '');
        $totalSalesRaw     = trim((string)($input['totalSales'] ?? $input['amount'] ?? ''));
        $transactionNumber = normalize_upper($input['transactionNumber'] ?? $input['trans_no'] ?? '');
        $status            = normalize_upper($input['status'] ?? '');
        $cardUsedRaw       = normalize_upper($input['cardUsed'] ?? '');
        $cardUsed          = $cardUsedRaw !== '' ? $cardUsedRaw : 'N/A';
        $transCc           = normalize_upper($input['trans_cc'] ?? '');
        $sign              = normalize_upper($input['sign'] ?? '');
        $arCommentInput    = normalize_note($input['ar_comment'] ?? $input['notes'] ?? '');
        $explicitErpInvId  = (int)($input['erp_invoice_id'] ?? 0);

        $errors = [];
        if ($customerId <= 0) {
            $errors[] = 'Invalid customer ID.';
        }
        if ($transactionDate === '') {
            $errors[] = 'Transaction date is required.';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $transactionDate)) {
            $errors[] = 'Invalid transaction date format.';
        }
        if ($transactionNumber === '') {
            $errors[] = 'Transaction number is required.';
        } elseif (strlen($transactionNumber) < 3) {
            $errors[] = 'Transaction number must be at least 3 characters.';
        }
        if ($status === '') {
            $errors[] = 'Transaction status is required.';
        } elseif (!in_array($status, ['SUCCESS', 'DECLINED', 'REFUND', 'CARD INVALID', 'PENDING'], true)) {
            $errors[] = 'Invalid transaction status.';
        }
        if (strlen($cardUsed) > 50) {
            $errors[] = 'Card used value is too long.';
        }
        if ($transCc !== '' && $transCc !== 'N/A' && !preg_match('/^\d{4}$/', $transCc)) {
            $errors[] = 'Card last 4 digits (trans_cc) must be exactly 4 digits.';
        }
        if (!empty($errors)) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        if ($totalSalesRaw === '') {
            throw new \InvalidArgumentException('Sales amount is required and must be greater than $0.00.');
        }
        $rawAmtCheck = preg_replace('/[\s$,]+/', '', $totalSalesRaw) ?? '';
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $rawAmtCheck)) {
            throw new \InvalidArgumentException('Sales amount must be a valid non-negative number (up to 2 decimal places).');
        }
        $salesValue = round((float)$rawAmtCheck, 2);
        if ($salesValue <= 0.0) {
            throw new \InvalidArgumentException('Sales amount must be greater than $0.00.');
        }
        if ($salesValue > 99999999.99) {
            throw new \InvalidArgumentException('Sales amount is too large.');
        }
        $formattedSales = number_format($salesValue, 2, '.', '');

        $dup = Connection::fetchOne(
            $conn,
            'SELECT trans_id FROM `transaction` WHERE customer_id = ? AND UPPER(TRIM(trans_no)) = ? LIMIT 1',
            'is',
            [$customerId, $transactionNumber]
        );
        if ($dup) {
            throw new \InvalidArgumentException('Transaction number already exists for this customer.');
        }

        $custRow = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_name, customer_email FROM customer WHERE customer_id = ? LIMIT 1',
            'i',
            [$customerId]
        );
        $customerName = !empty($custRow['customer_name']) ? normalize_upper((string)$custRow['customer_name']) : 'UNKNOWN CUSTOMER';
        $customerEmail = !empty($custRow['customer_email']) ? normalize_email((string)$custRow['customer_email']) : '';

        $actorId   = (int)($_SESSION['user_id'] ?? 0);
        $actorName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User')) ?: 'Unknown User';
        $actorRole = (string)($_SESSION['user_type'] ?? '');
        $transUser = normalize_upper($actorName);
        $arComment = mb_substr($arCommentInput, 0, 255);

        $invMatch = self::resolveInvoiceMatchForCustomer($conn, $customerId, $invoiceRaw, $explicitErpInvId);
        $erpInvParam = $invMatch['erp_invoice_id'];
        $trackerIdParam = $invMatch['main_tracker_id'];
        $invoiceClean = $invMatch['invoice_no'];

        $ptStatus = self::normalizeTransactionStatusForProcessTracker($status);
        $ptTransNumDb = self::extractTrackerNumericId($transactionNumber, false);
        $ptNote = $arComment !== '' ? $arComment : "Transaction {$transactionNumber} ({$status})";

        $ptLogDesc = strtoupper($actorName) . " recorded Manual Transaction ({$cardUsed}" . ($transCc !== '' ? " •••• {$transCc}" : '') . ") for {$customerName}: \${$formattedSales}"
            . ($invoiceClean !== '' ? " | Inv: {$invoiceClean}" : '')
            . " | Trans #: {$transactionNumber} | Status: {$status}";

        $conn->begin_transaction();
        try {
            $procTrackerId = self::recordProcessTrackerPaymentRow($conn, [
                'customer_id'        => $customerId,
                'erp_invoice_id'     => $erpInvParam,
                'date'               => $transactionDate,
                'ccdigit'            => $transCc,
                'pharmacy_name'      => $customerName,
                'inv_number'         => $invoiceClean,
                'processed_amount'   => $salesValue,
                'authorization_form' => $transUser,
                'payment_method'     => $cardUsed,
                'trans_number'       => $ptTransNumDb,
                'charged_by'         => $actorId,
                'charged_by_name'    => $actorName,
                'status'             => $ptStatus,
                'email'              => $customerEmail,
                'notes'              => $ptNote,
                'attach_queue_mode'  => ($ptStatus === 'PAID' && $salesValue > 0.004) ? 'full_unnumbered' : 'none',
                'log_description'    => $ptLogDesc,
            ]);

            $newTransactionId = self::insertLedgerTransactionRow($conn, [
                'customer_id'    => $customerId,
                'proc_trackerid' => $procTrackerId,
                'erp_invoice_id' => $erpInvParam,
                'trans_date'     => $transactionDate,
                'trans_invoice'  => $invoiceClean,
                'trans_sales'    => $formattedSales,
                'trans_no'       => $transactionNumber,
                'trans_status'   => $status,
                'trans_cc'       => $transCc,
                'trans_user'     => $transUser,
                'card_used'      => $cardUsed,
                'customer_name'  => $customerName,
                'ar_comment'     => $arComment,
            ]);
            if ($newTransactionId <= 0) {
                throw new \RuntimeException('No transaction ID returned after insert.');
            }

            $settlement = null;
            if (($invoiceClean !== '' && $invoiceClean !== 'N/A') || $erpInvParam !== null || $trackerIdParam !== null) {
                $settlement = InvoiceSyncService::recalculateInvoiceSettlement(
                    $conn,
                    $erpInvParam,
                    $trackerIdParam,
                    $invoiceClean,
                    $customerId,
                    $cardUsed,
                    $transactionDate
                );
            }

            $logDesc = "{$actorName} added new transaction for {$customerName}, Transaction #: {$transactionNumber}, Invoice: {$invoiceClean}, Date: {$transactionDate}, Amount: \${$formattedSales}, Card Used: {$cardUsed}, Status: {$status}";
            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'         => null,
                'customer_id'    => $customerId,
                'proc_trackerid' => $procTrackerId,
                'trans_id'       => $newTransactionId,
                'erp_invoice_id' => $erpInvParam,
                'invoice_no'     => $invoiceClean,
                'card_last4'     => $transCc !== 'N/A' ? $transCc : null,
                'action_type'    => 'MANUAL_TRANSACTION',
                'amount'         => $salesValue,
                'trans_number'   => $transactionNumber,
                'status'         => $ptStatus,
                'actor_id'       => $actorId,
                'actor_name'     => $actorName,
                'actor_role'     => $actorRole,
                'details'        => $logDesc,
            ]);

            AuditLogService::writeActivity($conn, $logDesc, 'Transaction');

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            if ($e instanceof \RuntimeException && str_contains($e->getMessage(), 'Duplicate entry')) {
                throw new \RuntimeException('Duplicate manual authorization request detected.', 409, $e);
            }
            throw $e;
        }

        return [
            'status'         => 'success',
            'success'        => true,
            'message'        => 'Transaction added successfully.',
            'transaction_id' => $newTransactionId,
            'proc_trackerid' => $procTrackerId,
            'erp_invoice_id' => $erpInvParam,
            'settlement'     => $settlement,
        ];
    }

    public static function buildReceiptPdfForProcessTracker(mysqli $conn, int $procTrackerId): array
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        if ($procTrackerId <= 0) {
            throw new \InvalidArgumentException('Invalid charge record ID.');
        }

        return self::buildReceiptPdfFromLoadedRow($conn, $procTrackerId);
    }

    private static function buildReceiptPdfFromLoadedRow(mysqli $conn, int $procTrackerId): array
    {
        $expExpr = PaymentVaultGateService::paymentExpSelectExpr($conn, 'p');
        $hasExt = Connection::columnExists($conn, 'process_tracker', 'pay_id');
        $joinPay = $hasExt ? 'LEFT JOIN payment p ON p.pay_id = pt.pay_id' : 'LEFT JOIN payment p ON p.customer_id = pt.customer_id';

        $row = Connection::fetchOne(
            $conn,
            "SELECT pt.*,
                    c.customer_no, c.customer_name AS c_name, c.customer_email, c.billing_address,
                    p.customer_mop, p.card_name, p.customer_cc_last4, p.cc_billing_address, {$expExpr}
             FROM process_tracker pt
             LEFT JOIN customer c ON c.customer_id = pt.customer_id
             {$joinPay}
             WHERE pt.proc_trackerid = ?
             LIMIT 1",
            'i',
            [$procTrackerId]
        );
        if (!$row) {
            throw new \RuntimeException('Charge record not found.', 404);
        }

        $expRaw = trim((string)($row['expiration'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})/', $expRaw, $m)) {
            $expRaw = $m[2] . '/' . $m[1];
        }

        $last4 = trim((string)($row['ccdigit'] ?? $row['customer_cc_last4'] ?? ''));
        $invNo = trim((string)($row['inv_number'] ?? ''));
        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $binary = PdfGeneratorService::buildManualAuthReceiptPdf([
            'proc_trackerid'  => $procTrackerId,
            'date'            => (string)($row['date'] ?? date('Y-m-d')),
            'status'          => (string)($row['status'] ?? 'PAID'),
            'customer_name'   => (string)($row['c_name'] ?: $row['pharmacy_name'] ?: 'Customer'),
            'customer_no'     => (string)($row['customer_no'] ?? ''),
            'customer_email'  => (string)($row['email'] ?: $row['customer_email'] ?: ''),
            'billing_address' => (string)($row['cc_billing_address'] ?: $row['billing_address'] ?: ''),
            'payment_method'  => (string)($row['payment_method'] ?? $row['customer_mop'] ?? 'CREDIT CARD'),
            'card_name'       => (string)($row['card_name'] ?? ''),
            'card_last4'      => $last4,
            'expiration'      => $expRaw,
            'inv_number'      => $invNo !== '' ? $invNo : 'MANUAL',
            'auth_code'       => (string)($row['auth_code'] ?? ''),
            'trans_number'    => (string)($row['trans_number'] ?? ''),
            'authorized_by'   => (string)($row['authorization_form'] ?? ''),
            'processed_by'    => (string)($row['charged_by_name'] ?? $row['authorization_form'] ?? 'Accounting'),
            'amount'          => (float)($row['processed_amount'] ?? 0),
            'notes'           => (string)($row['notes'] ?? ''),
            'company'         => $company,
        ]);

        $safeInv = preg_replace('/[^A-Za-z0-9_-]/', '_', $invNo !== '' ? $invNo : (string)$procTrackerId);
        $methodNorm = strtoupper(trim((string)($row['payment_method'] ?? $row['customer_mop'] ?? 'CREDIT CARD')));
        $receiptPrefix = ($methodNorm === 'CREDIT CARD') ? 'CC' : 'ACH';
        return [
            'binary'   => $binary,
            'filename' => "{$receiptPrefix}_Authorization_Receipt_{$safeInv}.pdf",
            'row'      => $row,
        ];
    }

    public static function sendChargeReceiptEmail(
        mysqli $conn,
        int $procTrackerId,
        string $toEmail = '',
        string $ccEmails = '',
        string $subject = '',
        string $message = ''
    ): array {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        $receipt = self::buildReceiptPdfFromLoadedRow($conn, $procTrackerId);
        $row = $receipt['row'];

        $cleanTo = normalize_email($toEmail !== '' ? $toEmail : (string)($row['email'] ?: $row['customer_email'] ?: ''));
        if ($cleanTo === '' || !filter_var($cleanTo, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid registered pharmacy email address.');
        }

        $emailCfg = function_exists('mdash_email_config')
            ? mdash_email_config()
            : ['host' => '', 'port' => 587, 'username' => '', 'password' => ''];
        if (empty($emailCfg['username']) || empty($emailCfg['password'])) {
            throw new \RuntimeException('SMTP email credentials are not configured on the server.');
        }
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            throw new \RuntimeException('PHPMailer library is not available.');
        }

        $pharmName = (string)($row['c_name'] ?: $row['pharmacy_name'] ?: 'Customer');
        $invNo     = trim((string)($row['inv_number'] ?? ''));
        $amtStr    = '$' . number_format((float)($row['processed_amount'] ?? 0), 2);
        $last4     = trim((string)($row['ccdigit'] ?? $row['customer_cc_last4'] ?? ''));
        $authCode  = trim((string)($row['auth_code'] ?? ''));
        $transNo   = trim((string)($row['trans_number'] ?? ''));

        // Resolve attached Invoice PDF (ERP invoice -> legacy uploaded invoice -> summary fallback)
        $invoiceAttachment = null;
        $erpInvId = (int)($row['erp_invoice_id'] ?? 0);
        if ($erpInvId <= 0 && $invNo !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            $mInv = Connection::fetchOne(
                $conn,
                'SELECT erp_invoice_id FROM erp_invoices WHERE customer_id = ? AND UPPER(TRIM(invoice_no)) = ? LIMIT 1',
                'is',
                [(int)$row['customer_id'], strtoupper($invNo)]
            );
            if ($mInv) {
                $erpInvId = (int)$mInv['erp_invoice_id'];
            }
        }
        if ($erpInvId > 0) {
            try {
                $invoiceAttachment = ErpService::generateDocumentPdf($conn, 'inv', $erpInvId, false);
            } catch (\Throwable $e) {
                error_log('Auto-attach ERP invoice PDF skipped: ' . $e->getMessage());
            }
        }
        if ($invoiceAttachment === null && $invNo !== '' && Connection::tableExists($conn, 'invoice')) {
            $legInv = Connection::fetchOne(
                $conn,
                "SELECT invoice_file FROM invoice WHERE customerID = ? AND (is_deleted = 0 OR is_deleted IS NULL) AND invoice_file != '' AND UPPER(TRIM(invoice_no)) = ? ORDER BY invoice_id DESC LIMIT 1",
                'is',
                [(int)($row['customer_id'] ?? 0), strtoupper($invNo)]
            );
            if ($legInv && !empty($legInv['invoice_file'])) {
                $safeFile = mdash_resolve_storage_file('invoices', (string)$legInv['invoice_file'], ['uploads/invoices', 'uploads', 'invoices']);
                if ($safeFile !== null && is_file($safeFile)) {
                    $invoiceAttachment = [
                        'filename' => basename($safeFile),
                        'binary'   => (string)file_get_contents($safeFile),
                    ];
                }
            }
        }
        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';

        if ($invoiceAttachment === null && $invNo !== '') {
            $fallbackBinary = PdfGeneratorService::buildSimpleDocumentPdf(
                'INVOICE #' . $invNo,
                [
                    'Pharmacy: ' . $pharmName,
                    'Date: ' . (string)($row['date'] ?? date('Y-m-d')),
                    'Payment Status: ' . (string)($row['status'] ?? 'PAID'),
                    'Card Charged: **** ' . ($last4 ?: 'N/A'),
                ],
                ['Invoice #', 'Amount Charged', 'Status'],
                [[$invNo, $amtStr, (string)($row['status'] ?? 'PAID')]],
                ['Total Paid: ' . $amtStr],
                $company
            );
            $safeInvFile = preg_replace('/[^A-Za-z0-9_-]/', '_', $invNo);
            $invoiceAttachment = [
                'filename' => "Invoice_{$safeInvFile}.pdf",
                'binary'   => $fallbackBinary,
            ];
        }

        $cleanSubject = str_replace(
            ["\r", "\n"],
            ' ',
            mb_substr(
                trim($subject) ?: ("Payment Receipt & Invoice" . ($invNo !== '' ? " #{$invNo}" : '') . " - {$companyName}"),
                0,
                200
            )
        );
        $defaultBody = "Hello {$pharmName},\n\n"
            . "Your credit card ending in " . ($last4 ?: 'XXXX') . " has been charged {$amtStr}"
            . ($invNo !== '' ? " for Invoice #{$invNo}" : '') . ".\n"
            . ($authCode !== '' ? "Authorization Code: {$authCode}\n" : '')
            . ($transNo !== '' ? "Transaction #: {$transNo}\n" : '')
            . "\nPlease find the attached Credit Card Charge Receipt"
            . ($invoiceAttachment !== null ? ' and Invoice PDF' : '')
            . ".\n\nThank you for your business,\n{$companyName}";
        $bodyText = trim($message) ?: $defaultBody;

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = (string)$emailCfg['host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = (string)$emailCfg['username'];
            $mail->Password   = (string)$emailCfg['password'];
            $mail->SMTPSecure = ((int)($emailCfg['port'] ?? 587) === 465)
                ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = (int)($emailCfg['port'] ?? 587);
            $mail->Timeout    = 20;
            $mail->setFrom((string)$emailCfg['username'], $companyName);
            $mail->addAddress($cleanTo);

            if ($ccEmails !== '') {
                foreach (preg_split('/[,;\s]+/', $ccEmails) ?: [] as $cc) {
                    $cleanCc = trim($cc);
                    if ($cleanCc !== '' && filter_var($cleanCc, FILTER_VALIDATE_EMAIL)) {
                        $mail->addCC($cleanCc);
                    }
                }
            }

            $mail->isHTML(true);
            $mail->Subject = $cleanSubject;
            $mail->Body    = nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));
            $mail->AltBody = $bodyText;
            $mail->addStringAttachment((string)$receipt['binary'], (string)$receipt['filename'], 'base64', 'application/pdf');
            if ($invoiceAttachment !== null && !empty($invoiceAttachment['binary'])) {
                $mail->addStringAttachment((string)$invoiceAttachment['binary'], (string)$invoiceAttachment['filename'], 'base64', 'application/pdf');
            }
            $mail->send();
        } catch (\Throwable $e) {
            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'          => !empty($row['pay_id']) ? (int)$row['pay_id'] : null,
                'customer_id'     => (int)$row['customer_id'],
                'proc_trackerid'  => $procTrackerId,
                'erp_invoice_id'  => $erpInvId ?: null,
                'invoice_no'      => $invNo,
                'card_last4'      => $last4,
                'action_type'     => 'EMAIL_FAILED',
                'amount'          => (float)($row['processed_amount'] ?? 0),
                'auth_code'       => $authCode,
                'trans_number'    => $transNo,
                'status'          => 'FAILED',
                'recipient_email' => $cleanTo,
                'details'         => 'Failed sending CC/Invoice email: ' . $e->getMessage(),
            ]);
            throw new \RuntimeException('Failed to send email: ' . $e->getMessage());
        }

        if (Connection::columnExists($conn, 'process_tracker', 'receipt_emailed_to')) {
            Connection::execute(
                $conn,
                'UPDATE process_tracker SET receipt_emailed_to = ?, receipt_emailed_at = NOW() WHERE proc_trackerid = ?',
                'si',
                [$cleanTo, $procTrackerId]
            );
        }

        $attachedNames = [$receipt['filename']];
        if ($invoiceAttachment !== null) {
            $attachedNames[] = $invoiceAttachment['filename'];
        }
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $logDetail = "{$actor} emailed " . implode(' + ', $attachedNames) . " to {$cleanTo}.";

        if (Connection::tableExists($conn, 'process_tracker_logs')) {
            Connection::execute(
                $conn,
                'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                'is',
                [$procTrackerId, $logDetail]
            );
        }
        PaymentVaultGateService::logChargeActivity($conn, [
            'pay_id'          => !empty($row['pay_id']) ? (int)$row['pay_id'] : null,
            'customer_id'     => (int)$row['customer_id'],
            'proc_trackerid'  => $procTrackerId,
            'erp_invoice_id'  => $erpInvId ?: null,
            'invoice_no'      => $invNo,
            'card_last4'      => $last4,
            'action_type'     => 'RECEIPT_EMAILED',
            'amount'          => (float)($row['processed_amount'] ?? 0),
            'auth_code'       => $authCode,
            'trans_number'    => $transNo,
            'status'          => 'SENT',
            'recipient_email' => $cleanTo,
            'details'         => $logDetail,
        ]);
        AuditLogService::writeActivity($conn, $logDetail, 'Payment');

        return [
            'sent_to'     => $cleanTo,
            'attachments' => $attachedNames,
        ];
    }

}
