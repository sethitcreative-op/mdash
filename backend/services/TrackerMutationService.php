<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP Main Tracker & Process Tracker Mutation / Legacy Helper Service
 */
class TrackerMutationService
{
    public static function fetchMainTrackerHistory(mysqli $conn, int $id): array
    {
        if ($id <= 0) {
            throw new \InvalidArgumentException('Record ID missing.');
        }

        $rows = Connection::fetchAll(
            $conn,
            "SELECT DATE_FORMAT(date, '%b %d, %Y %h:%i %p') AS formatted_date, description
             FROM mgptracker_logs
             WHERE mgptracker_id = ?
             ORDER BY date DESC",
            'i',
            [$id]
        );

        $logs = [];
        foreach ($rows as $row) {
            $logs[] = [
                'date'        => $row['formatted_date'],
                'description' => $row['description'],
            ];
        }

        return ['status' => 'success', 'data' => $logs];
    }

    public static function addMainTrackerEntry(mysqli $conn, array $input): array
    {
        $date = trim((string)($input['date'] ?? ''));
        $accountName = trim((string)($input['account_name'] ?? ''));
        $invNo = trim((string)($input['inv_no'] ?? ''));
        $totalAmount = (float)str_replace([',', '$', ' '], '', (string)($input['total_amount'] ?? '0'));
        $paymentStatus = trim((string)($input['payment_status'] ?? ''));
        $deliveryStatus = trim((string)($input['delivery_status'] ?? ''));
        $trackingNumber = trim((string)($input['tracking_number'] ?? ''));
        $notes = trim((string)($input['notes'] ?? ''));
        $uploadedBy = (string)($_SESSION['username'] ?? '');

        if ($date === '' || $accountName === '' || $invNo === '') {
            throw new \InvalidArgumentException('Missing required fields.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new \InvalidArgumentException('Date must use YYYY-MM-DD format.');
        }
        if ($totalAmount < 0) {
            throw new \InvalidArgumentException('Total amount cannot be negative.');
        }
        if (mb_strlen($invNo, 'UTF-8') > 100 || mb_strlen($accountName, 'UTF-8') > 255) {
            throw new \InvalidArgumentException('Invoice or account name exceeds maximum length.');
        }

        $canManagePaymentStatus = RoleGuard::hasRole(RoleGuard::ACCOUNTING_MANAGERS);
        $canVerifyPaid = RoleGuard::canVerifyInvoicePayment();
        $paymentStatus = InvoiceSyncService::canonicalizePaidAlias($paymentStatus);
        $payStatUpper = strtoupper($paymentStatus);
        if (!$canManagePaymentStatus && $payStatUpper !== '' && $payStatUpper !== 'PENDING') {
            throw new \RuntimeException('Only Accounting and Admin can set or change Payment Status.', 403);
        }
        if (!$canManagePaymentStatus && $payStatUpper === '') {
            $paymentStatus = 'PENDING';
        }

        ErpService::ensureTrackerLinkSchema($conn);

        $custRow = Connection::fetchOne(
            $conn,
            'SELECT customer_id FROM customer WHERE UPPER(TRIM(customer_name)) = UPPER(TRIM(?)) AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            's',
            [$accountName]
        );
        $resolvedCustomerId = $custRow ? (int)$custRow['customer_id'] : 0;

        $newId = Connection::insert(
            $conn,
            'INSERT INTO mgp_maintracker
                (customerID, date, account_name, inv_no, total_amount, payment_status, delivery_status, tracking_number, notes, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'isssdsssss',
            [
                $resolvedCustomerId,
                $date,
                $accountName,
                $invNo,
                $totalAmount,
                $paymentStatus,
                $deliveryStatus,
                $trackingNumber,
                $notes,
                $uploadedBy,
            ]
        );

        try {
            $syncedErpId = InvoiceSyncService::syncTrackerRowToErp($conn, $newId);
            if (in_array(strtoupper($paymentStatus), ['CANCELLED', 'CANCELED'], true) && $syncedErpId > 0) {
                ErpService::syncInvoiceStatusFromTracker($conn, $invNo, $paymentStatus, $resolvedCustomerId, $syncedErpId, $newId);
            } elseif (
                $canVerifyPaid
                && InvoiceSyncService::isTrackerPaidStatus($paymentStatus)
                && $syncedErpId > 0
            ) {
                if (Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by')) {
                    self::stampVerifiedPayment($conn, $syncedErpId);
                }
                InvoiceSyncService::ensurePaidProcessTrackerCoverage($conn, $syncedErpId, [
                    'source' => 'Main Tracker',
                ]);
            }
        } catch (\Throwable $e) {
            error_log('TrackerMutationService::addMainTrackerEntry ERP sync skipped: ' . $e->getMessage());
        }

        $uName = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
        $logDesc = "{$uName} CREATED NEW ENTRY FOR " . strtoupper($accountName) . ": INV# {$invNo}";
        self::writeMainTrackerLogs($conn, $newId, $logDesc, $uploadedBy);

        return ['status' => 'success', 'message' => 'Entry added successfully.'];
    }

    public static function updateMainTrackerEntry(mysqli $conn, array $input): array
    {
        $id = isset($input['id']) ? (int)$input['id'] : 0;
        $date = trim((string)($input['date'] ?? ''));
        $accountName = trim((string)($input['account_name'] ?? ''));
        $invNo = trim((string)($input['inv_no'] ?? ''));
        $totalAmount = (float)str_replace([',', '$', ' '], '', (string)($input['total_amount'] ?? '0'));
        $paymentStatus = trim((string)($input['payment_status'] ?? ''));
        $deliveryStatus = trim((string)($input['delivery_status'] ?? ''));
        $notes = trim((string)($input['notes'] ?? ''));

        if ($id <= 0 || $date === '' || $accountName === '' || $invNo === '') {
            throw new \InvalidArgumentException('Missing required fields.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new \InvalidArgumentException('Date must use YYYY-MM-DD format.');
        }
        if ($totalAmount < 0) {
            throw new \InvalidArgumentException('Total amount cannot be negative.');
        }

        $old = Connection::fetchOne($conn, 'SELECT * FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1', 'i', [$id]);
        if (!$old) {
            throw new \RuntimeException('Record not found.', 404);
        }

        $canManagePaymentStatus = RoleGuard::hasRole(RoleGuard::ACCOUNTING_MANAGERS);
        $canVerifyPaid = RoleGuard::canVerifyInvoicePayment();
        $hasPayStatInput = array_key_exists('payment_status', $input);
        $oldPayStatUpper = strtoupper(trim((string)($old['payment_status'] ?? '')));
        if (!$canManagePaymentStatus && !$hasPayStatInput) {
            $paymentStatus = (string)($old['payment_status'] ?? '');
        }
        $newPayStatUpper = strtoupper(trim($paymentStatus));
        if ($newPayStatUpper === 'PAID IN ONE UP' && $oldPayStatUpper !== 'PAID IN ONE UP') {
            $paymentStatus = 'PAID';
            $newPayStatUpper = 'PAID';
        }
        $oldIsPaid = InvoiceSyncService::isTrackerPaidStatus($oldPayStatUpper);
        $newIsPaid = InvoiceSyncService::isTrackerPaidStatus($newPayStatUpper);
        $linkedErpPaid = self::isLinkedErpInvoicePaid($conn, (int)($old['erp_invoice_id'] ?? 0), (string)($old['inv_no'] ?? ''), false);

        if (!$canManagePaymentStatus) {
            if ($hasPayStatInput && $newPayStatUpper !== $oldPayStatUpper) {
                throw new \RuntimeException('Only Accounting and Admin can set or change Payment Status.', 403);
            }
            if ($oldIsPaid || $linkedErpPaid) {
                if (
                    round((float)($old['total_amount'] ?? 0), 2) !== round($totalAmount, 2) ||
                    strtoupper(trim((string)($old['inv_no'] ?? ''))) !== strtoupper($invNo)
                ) {
                    throw new \RuntimeException('Only Accounting and Admin can change the invoice number or total amount on a Paid invoice.', 403);
                }
            }
        }

        $isCancelling = in_array($newPayStatUpper, ['CANCELLED', 'CANCELED'], true);
        $isLeavingPaid = ($oldIsPaid || $linkedErpPaid) && !$newIsPaid && !$isCancelling && $oldPayStatUpper !== $newPayStatUpper;
        if ($isLeavingPaid && $canVerifyPaid) {
            $linkedErpCheckId = (int)($old['erp_invoice_id'] ?? 0);
            $oldInvNoUpper = strtoupper(trim((string)($old['inv_no'] ?? $invNo)));
            $oldCustId = (int)($old['customerID'] ?? 0);
            if (Connection::tableExists($conn, 'process_tracker')) {
                $hasPtErpId = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');
                $ptWhere = [];
                $ptTypes = '';
                $ptParams = [];
                if ($hasPtErpId && $linkedErpCheckId > 0) {
                    $ptWhere[] = 'erp_invoice_id = ?';
                    $ptTypes .= 'i';
                    $ptParams[] = $linkedErpCheckId;
                }
                if ($oldInvNoUpper !== '') {
                    if ($oldCustId > 0) {
                        $ptWhere[] = '(customer_id = ? AND UPPER(TRIM(inv_number)) = ?)';
                        $ptTypes .= 'is';
                        array_push($ptParams, $oldCustId, $oldInvNoUpper);
                    } else {
                        $ptWhere[] = 'UPPER(TRIM(inv_number)) = ?';
                        $ptTypes .= 's';
                        $ptParams[] = $oldInvNoUpper;
                    }
                }
                if (!empty($ptWhere)) {
                    $ptRows = Connection::fetchAll(
                        $conn,
                        'SELECT status, processed_amount FROM process_tracker WHERE (' . implode(' OR ', $ptWhere) . ')',
                        $ptTypes,
                        $ptParams
                    );
                    foreach ($ptRows as $ptRow) {
                        if (InvoiceSyncService::isPaidOrCollectedStatus((string)($ptRow['status'] ?? '')) && (float)($ptRow['processed_amount'] ?? 0) > 0) {
                            throw new \RuntimeException('This invoice has collected payment entries in Process Tracker. Revert the payment in Process Tracker first.', 409);
                        }
                    }
                }
            }
            if ($linkedErpCheckId > 0 && Connection::tableExists($conn, 'erp_invoices') && Connection::columnExists($conn, 'erp_invoices', 'credit_applied')) {
                $credRow = Connection::fetchOne(
                    $conn,
                    'SELECT total_amount, credit_applied FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1',
                    'i',
                    [$linkedErpCheckId]
                );
                if ($credRow && (float)($credRow['total_amount'] ?? 0) > 0.004 && (float)($credRow['credit_applied'] ?? 0) >= ((float)$credRow['total_amount'] - 0.004)) {
                    throw new \RuntimeException('This invoice is covered by applied Credit Memo(s). Reverse the Credit Memo first.', 409);
                }
            }
        }

        $trackingNumber = array_key_exists('tracking_number', $input)
            ? trim((string)$input['tracking_number'])
            : trim((string)($old['tracking_number'] ?? ''));

        $diffs = [];
        $labels = [
            'date'            => 'Date',
            'account_name'    => 'Pharmacy Name',
            'inv_no'          => 'Invoice No',
            'total_amount'    => 'Total Amount',
            'payment_status'  => 'Payment Status',
            'delivery_status' => 'Delivery Status',
            'tracking_number' => 'Tracking Number',
            'notes'           => 'Notes',
        ];
        $newValues = [
            'date'            => $date,
            'account_name'    => $accountName,
            'inv_no'          => $invNo,
            'total_amount'    => (string)$totalAmount,
            'payment_status'  => $paymentStatus,
            'delivery_status' => $deliveryStatus,
            'tracking_number' => $trackingNumber,
            'notes'           => $notes,
        ];
        foreach ($labels as $key => $label) {
            $oldVal = trim((string)($old[$key] ?? ''));
            $newVal = trim((string)($newValues[$key] ?? ''));
            if ($oldVal !== $newVal) {
                $diffs[] = $label . ' from ' . ($oldVal === '' ? 'N/A' : $oldVal) . ' to ' . ($newVal === '' ? 'N/A' : $newVal);
            }
        }

        if ($isLeavingPaid && $canVerifyPaid && Connection::columnExists($conn, 'mgp_maintracker', 'amount_paid')) {
            $oldCred = round((float)($old['credit_applied'] ?? 0), 2);
            $nextBal = max(0.0, round($totalAmount - $oldCred, 2));
            Connection::execute(
                $conn,
                "UPDATE mgp_maintracker
                 SET date = ?, account_name = ?, inv_no = ?, total_amount = ?,
                     amount_paid = 0.00, balance_due = ?,
                     payment_status = ?, delivery_status = ?, tracking_number = ?, notes = ?
                 WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL)",
                'sssddssssi',
                [$date, $accountName, $invNo, $totalAmount, $nextBal, $paymentStatus, $deliveryStatus, $trackingNumber, $notes, $id]
            );
        } else {
            Connection::execute(
                $conn,
                "UPDATE mgp_maintracker
                 SET date = ?, account_name = ?, inv_no = ?, total_amount = ?,
                     payment_status = ?, delivery_status = ?, tracking_number = ?, notes = ?
                 WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL)",
                'sssdssssi',
                [$date, $accountName, $invNo, $totalAmount, $paymentStatus, $deliveryStatus, $trackingNumber, $notes, $id]
            );
        }

        $erpSync = null;
        try {
            $syncedErpId = InvoiceSyncService::syncTrackerRowToErp($conn, $id);
            if ($syncedErpId > 0) {
                $erpSync = ['changed' => true];
            }
            if ($oldPayStatUpper !== $newPayStatUpper) {
                if ($isCancelling) {
                    $erpSync = ErpService::syncInvoiceStatusFromTracker(
                        $conn,
                        $invNo,
                        $paymentStatus,
                        (int)($old['customerID'] ?? 0),
                        $syncedErpId > 0 ? $syncedErpId : (int)($old['erp_invoice_id'] ?? 0),
                        $id
                    );
                } elseif ($syncedErpId > 0 && $canVerifyPaid) {
                    $erpRowCheck = Connection::fetchOne(
                        $conn,
                        'SELECT source_so_id, total_amount, amount_paid, credit_applied, status FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1',
                        'i',
                        [$syncedErpId]
                    );
                    $hasBalCols = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
                    $hasPayVerified = Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by');
                    if ($erpRowCheck && $isLeavingPaid && strcasecmp((string)($erpRowCheck['status'] ?? ''), 'Paid') === 0) {
                        $erpTotal = round((float)($erpRowCheck['total_amount'] ?? $totalAmount), 2);
                        $erpCred = round((float)($erpRowCheck['credit_applied'] ?? 0), 2);
                        $erpNextBal = max(0.0, round($erpTotal - $erpCred, 2));
                        if ($hasBalCols && $hasPayVerified) {
                            Connection::execute(
                                $conn,
                                "UPDATE erp_invoices SET status = 'Unpaid', amount_paid = 0.00, balance_due = ?, payment_method = NULL, paid_at = NULL, payment_verified_by = NULL, payment_verified_by_name = NULL, payment_verified_at = NULL WHERE erp_invoice_id = ?",
                                'di',
                                [$erpNextBal, $syncedErpId]
                            );
                        } elseif ($hasBalCols) {
                            Connection::execute(
                                $conn,
                                "UPDATE erp_invoices SET status = 'Unpaid', amount_paid = 0.00, balance_due = ?, payment_method = NULL, paid_at = NULL WHERE erp_invoice_id = ?",
                                'di',
                                [$erpNextBal, $syncedErpId]
                            );
                        } else {
                            Connection::execute(
                                $conn,
                                "UPDATE erp_invoices SET status = 'Unpaid' WHERE erp_invoice_id = ?",
                                'i',
                                [$syncedErpId]
                            );
                        }
                        $erpSync = ['changed' => true];
                    } elseif ($erpRowCheck && $isLeavingPaid && $hasPayVerified) {
                        Connection::execute(
                            $conn,
                            'UPDATE erp_invoices SET payment_method = NULL, paid_at = NULL, payment_verified_by = NULL, payment_verified_by_name = NULL, payment_verified_at = NULL WHERE erp_invoice_id = ?',
                            'i',
                            [$syncedErpId]
                        );
                    } elseif ($erpRowCheck && $newIsPaid) {
                        if (!empty($erpRowCheck['source_so_id'])) {
                            $erpTotal = round((float)($erpRowCheck['total_amount'] ?? $totalAmount), 2);
                            $erpCred = round((float)($erpRowCheck['credit_applied'] ?? 0), 2);
                            $erpPaid = round((float)($erpRowCheck['amount_paid'] ?? 0), 2);
                            if ($erpTotal > 0.004 && ($erpPaid + $erpCred) < ($erpTotal - 0.004)) {
                                $erpPaid = max(0.0, round($erpTotal - $erpCred, 2));
                            }
                            if ($hasBalCols) {
                                Connection::execute(
                                    $conn,
                                    "UPDATE erp_invoices SET status = 'Paid', amount_paid = ?, balance_due = 0.00, paid_at = COALESCE(paid_at, NOW()) WHERE erp_invoice_id = ?",
                                    'di',
                                    [$erpPaid, $syncedErpId]
                                );
                            } else {
                                Connection::execute(
                                    $conn,
                                    "UPDATE erp_invoices SET status = 'Paid' WHERE erp_invoice_id = ?",
                                    'i',
                                    [$syncedErpId]
                                );
                            }
                            if (Connection::columnExists($conn, 'mgp_maintracker', 'amount_paid')) {
                                Connection::execute(
                                    $conn,
                                    'UPDATE mgp_maintracker SET amount_paid = ?, balance_due = 0.00 WHERE mgptracker_id = ?',
                                    'di',
                                    [$erpPaid, $id]
                                );
                            }
                            $erpSync = ['changed' => true];
                        }
                        if ($hasPayVerified) {
                            self::stampVerifiedPayment($conn, $syncedErpId);
                        }
                        InvoiceSyncService::ensurePaidProcessTrackerCoverage($conn, $syncedErpId, [
                            'source' => 'Main Tracker',
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('TrackerMutationService::updateMainTrackerEntry ERP sync skipped: ' . $e->getMessage());
        }

        if (!empty($diffs)) {
            $uName = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
            $actorUser = (string)($_SESSION['username'] ?? '');
            $pName = strtoupper((string)($old['account_name'] ?? ''));
            $invoice = strtoupper((string)($old['inv_no'] ?? ''));
            $logDesc = "{$uName} UPDATED invoice {$invoice} for {$pName} - " . implode(', ', $diffs);
            self::writeMainTrackerLogs($conn, $id, $logDesc, $actorUser);
        }

        return [
            'status'     => 'success',
            'message'    => 'Record updated successfully.',
            'erp_synced' => !empty($erpSync['changed']),
        ];
    }

    public static function deleteMainTrackerEntry(mysqli $conn, int $trackerId): array
    {
        if (!RoleGuard::hasRole(RoleGuard::INVOICE_MANAGERS)) {
            throw new \RuntimeException('You do not have permission to delete tracker entries.', 403);
        }
        if ($trackerId <= 0) {
            return ['success' => false, 'message' => 'Invalid tracker ID'];
        }

        $debugLog = [];
        RecycleBinService::ensureSchema($conn);
        $conn->begin_transaction();
        try {
            $debugLog[] = '=== Transaction started ===';

            $trackerData = Connection::fetchOne(
                $conn,
                'SELECT mgptracker_id, customerID, account_name, inv_no, date, total_amount, payment_status, uploaded_by, notes
                 FROM mgp_maintracker
                 WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL)
                 LIMIT 1',
                'i',
                [$trackerId]
            );
            if (!$trackerData) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Tracker entry not found'];
            }

            $isPaidTracker = InvoiceSyncService::isTrackerPaidStatus((string)($trackerData['payment_status'] ?? ''));
            $linkedErpPaid = self::isLinkedErpInvoicePaid($conn, $trackerId, (string)($trackerData['inv_no'] ?? ''), true);
            if (($isPaidTracker || $linkedErpPaid) && !RoleGuard::canVerifyInvoicePayment()) {
                $conn->rollback();
                throw new \RuntimeException('Only Accounting and Admin can delete a Paid invoice entry.', 403);
            }

            $tCustomerId = $trackerData['customerID'];
            $tInvNo = trim((string)($trackerData['inv_no'] ?? ''));
            $tDate = (string)($trackerData['date'] ?? '');
            $tStatus = trim(strtoupper((string)($trackerData['payment_status'] ?? '')));
            $tAssigned = trim(strtoupper((string)($trackerData['uploaded_by'] ?? '')));
            $tNotes = trim((string)($trackerData['notes'] ?? ''));

            $debugLog[] = 'TRACKER DATA:';
            $debugLog[] = "  CustomerID: {$tCustomerId}";
            $debugLog[] = "  Invoice: {$tInvNo}";
            $debugLog[] = "  Date: {$tDate}";
            $debugLog[] = "  Status: '{$tStatus}'";
            $debugLog[] = "  Assigned: '{$tAssigned}'";
            $debugLog[] = "  Notes: '" . ($tNotes !== '' ? $tNotes : 'EMPTY') . "'";

            $affectedTracker = Connection::execute($conn, 'UPDATE mgp_maintracker SET is_deleted = 1 WHERE mgptracker_id = ?', 'i', [$trackerId]);
            $debugLog[] = "\n✅ Tracker deleted: {$affectedTracker} row(s)";
            if ($affectedTracker > 0) {
                $tLabel = ($tInvNo !== '' ? "INV {$tInvNo}" : "Tracker #{$trackerId}")
                    . (trim((string)($trackerData['account_name'] ?? '')) !== '' ? ' — ' . trim((string)$trackerData['account_name']) : '');
                RecycleBinService::recordDeletion(
                    $conn,
                    'main_tracker',
                    $trackerId,
                    $tLabel,
                    [
                        'Invoice No'     => $tInvNo,
                        'Account'        => $trackerData['account_name'] ?? '',
                        'Amount'         => isset($trackerData['total_amount']) ? '$' . number_format((float)$trackerData['total_amount'], 2) : '',
                        'Date'           => $tDate,
                        'Payment Status' => $tStatus,
                    ]
                );
            }

            if (Connection::tableExists($conn, 'erp_invoices') && Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')) {
                $linkedErp = Connection::fetchOne(
                    $conn,
                    'SELECT * FROM erp_invoices WHERE main_tracker_id = ? LIMIT 1',
                    'i',
                    [$trackerId]
                );
                if ($linkedErp) {
                    $eid = (int)$linkedErp['erp_invoice_id'];
                    $hasSo = !empty($linkedErp['source_so_id']);
                    $hasPaid = ((float)($linkedErp['amount_paid'] ?? 0) > 0.004) || ((float)($linkedErp['credit_applied'] ?? 0) > 0.004);
                    $hasItems = Connection::tableExists($conn, 'erp_invoice_items')
                        && (bool)Connection::fetchOne($conn, 'SELECT 1 FROM erp_invoice_items WHERE erp_invoice_id = ? LIMIT 1', 'i', [$eid]);
                    if (!$hasSo && !$hasPaid && !$hasItems) {
                        Connection::execute($conn, 'DELETE FROM erp_invoices WHERE erp_invoice_id = ?', 'i', [$eid]);
                        $erpInvLabel = trim((string)($linkedErp['invoice_no'] ?? '')) ?: ("ERP Invoice #{$eid}");
                        RecycleBinService::recordDeletion(
                            $conn,
                            'erp_invoice',
                            $eid,
                            $erpInvLabel,
                            [
                                'Invoice No' => $linkedErp['invoice_no'] ?? '',
                                'Customer'   => $linkedErp['customer_name'] ?? '',
                                'Total'      => isset($linkedErp['total_amount']) ? '$' . number_format((float)$linkedErp['total_amount'], 2) : '',
                                'Status'     => $linkedErp['status'] ?? '',
                            ],
                            $linkedErp,
                            "Unlinked & removed with tracker INV {$tInvNo}"
                        );
                    } else {
                        Connection::execute($conn, 'UPDATE erp_invoices SET main_tracker_id = NULL WHERE erp_invoice_id = ?', 'i', [$eid]);
                    }
                }
            }

            $invoices = Connection::fetchAll(
                $conn,
                'SELECT invoice_id, invoice_no, status, assigned_to, date_uploaded, Notes
                 FROM invoice
                 WHERE customerID = ? AND invoice_no = ? AND (is_deleted = 0 OR is_deleted IS NULL)',
                'is',
                [(int)$tCustomerId, $tInvNo]
            );

            $deletedCount = 0;
            $skippedCount = 0;
            foreach ($invoices as $inv) {
                $invId = (int)$inv['invoice_id'];
                $iStatus = trim(strtoupper((string)($inv['status'] ?? '')));
                $iAssigned = trim(strtoupper((string)($inv['assigned_to'] ?? '')));
                $iNotes = trim((string)($inv['Notes'] ?? ''));
                $iDate = date('Y-m-d', strtotime((string)$inv['date_uploaded']));

                $mismatches = [];
                if ($tDate !== $iDate) {
                    $mismatches[] = "Date ('{$tDate}' != '{$iDate}')";
                }
                if ($tStatus !== $iStatus) {
                    $mismatches[] = "Status ('{$tStatus}' != '{$iStatus}')";
                }
                if ($tAssigned !== $iAssigned) {
                    $mismatches[] = "Assigned ('{$tAssigned}' != '{$iAssigned}')";
                }
                if ($tNotes !== $iNotes) {
                    $mismatches[] = 'Notes';
                }

                if (empty($mismatches)) {
                    $affInv = Connection::execute($conn, 'UPDATE invoice SET is_deleted = 1 WHERE invoice_id = ?', 'i', [$invId]);
                    if ($affInv > 0) {
                        $deletedCount++;
                        $debugLog[] = '    ✅ DELETED (exact match)';
                        RecycleBinService::recordDeletion(
                            $conn,
                            'invoice',
                            $invId,
                            trim((string)($inv['invoice_no'] ?? '')) !== '' ? 'Invoice ' . trim((string)$inv['invoice_no']) : "Invoice #{$invId}",
                            [
                                'Invoice ID' => $invId,
                                'Invoice No' => $inv['invoice_no'] ?? '',
                                'Status'     => $inv['status'] ?? '',
                                'Date'       => $inv['date_uploaded'] ?? '',
                            ],
                            null,
                            "Deleted alongside tracker INV {$tInvNo}"
                        );
                    } else {
                        $debugLog[] = '    ⚠️ Delete failed';
                    }
                } else {
                    $skippedCount++;
                    $debugLog[] = '    ❌ SKIPPED - Mismatches: ' . implode(', ', $mismatches);
                }
            }

            $conn->commit();
            error_log("Tracker {$trackerId} deleted by " . ($_SESSION['username'] ?? 'User') . " | Invoices deleted: {$deletedCount}, skipped: {$skippedCount}");

            $message = 'Tracker entry deleted successfully';
            if ($deletedCount > 0) {
                $message .= " (Also deleted {$deletedCount} matching invoice(s))";
            }
            if ($skippedCount > 0) {
                $message .= " ({$skippedCount} invoice(s) skipped - data mismatch)";
            }

            return ['success' => true, 'message' => $message];
        } catch (\Throwable $e) {
            $conn->rollback();
            if ($e instanceof \RuntimeException && $e->getCode() === 403) {
                throw $e;
            }
            error_log('TrackerMutationService::deleteMainTrackerEntry error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to delete tracker entry.'];
        }
    }

    public static function handleProcessTrackerAction(mysqli $conn, string $action, array $input): array
    {
        $table = 'process_tracker';
        $primaryKey = 'proc_trackerid';

        switch ($action) {
            case 'get_pharmacies':
                $rows = Connection::fetchAll(
                    $conn,
                    "SELECT DISTINCT UPPER(TRIM(customer_name)) AS clean_name
                     FROM customer
                     WHERE (is_deleted = 0 OR is_deleted IS NULL)
                       AND customer_name IS NOT NULL
                       AND TRIM(customer_name) != ''
                     ORDER BY clean_name ASC"
                );
                $data = [];
                foreach ($rows as $row) {
                    $norm = normalize_upper((string)($row['clean_name'] ?? ''));
                    if ($norm !== '') {
                        $data[] = $norm;
                    }
                }
                return ['success' => true, 'pharmacies' => array_values(array_unique($data))];

            case 'get_unpaid_invoices':
                $name = trim((string)($input['pharmacy_name'] ?? ''));
                if ($name === '') {
                    return ['success' => false, 'message' => 'Name required'];
                }
                $cust = Connection::fetchOne(
                    $conn,
                    'SELECT customer_id FROM customer WHERE TRIM(LOWER(customer_name)) = TRIM(LOWER(?)) AND is_deleted = 0 LIMIT 1',
                    's',
                    [$name]
                );
                if (!$cust) {
                    return ['success' => true, 'invoices' => []];
                }
                $rows = Connection::fetchAll(
                    $conn,
                    "SELECT inv_no, date, total_amount
                     FROM mgp_maintracker
                     WHERE TRIM(LOWER(account_name)) = TRIM(LOWER(?))
                       AND (is_deleted = 0 OR is_deleted IS NULL)
                       AND (
                           payment_status IS NULL
                           OR TRIM(payment_status) = ''
                           OR UPPER(TRIM(payment_status)) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE', 'WEBSITE PAID', 'WEBSITE ORDER', 'PAYLINK', 'PAYLINK PAID')
                       )
                     ORDER BY date DESC",
                    's',
                    [$name]
                );
                $data = [];
                $seen = [];
                foreach ($rows as $row) {
                    if (in_array($row['inv_no'], $seen, true)) {
                        continue;
                    }
                    $seen[] = $row['inv_no'];
                    $cleanAmount = (string)preg_replace('/[^0-9.]/', '', (string)($row['total_amount'] ?? ''));
                    $data[] = [
                        'inv_no'           => $row['inv_no'],
                        'total_amount'     => $cleanAmount,
                        'formatted_amount' => number_format((float)$cleanAmount, 2),
                    ];
                }
                return ['success' => true, 'invoices' => $data];

            case 'fetch_single':
                $id = (int)($input['id'] ?? 0);
                $row = Connection::fetchOne($conn, "SELECT * FROM {$table} WHERE {$primaryKey} = ?", 'i', [$id]);
                return $row ?: [];

            case 'delete':
                if (!RoleGuard::hasRole(RoleGuard::ACCOUNTING_MANAGERS)) {
                    throw new \RuntimeException('Only Accounting and Admin can delete payment records.', 403);
                }
                $id = (int)($input['id'] ?? 0);
                $oldDel = Connection::fetchOne($conn, "SELECT * FROM {$table} WHERE {$primaryKey} = ? LIMIT 1", 'i', [$id]);
                if ($oldDel && InvoiceSyncService::isPaidOrCollectedStatus((string)($oldDel['status'] ?? '')) && !RoleGuard::canVerifyInvoicePayment()) {
                    throw new \RuntimeException('Only Accounting and Admin can delete or modify Paid payment records.', 403);
                }
                if ($oldDel && in_array(strtoupper(trim((string)($oldDel['status'] ?? ''))), InvoiceSyncService::PAID_TRIGGER_STATUSES, true)) {
                    throw new \RuntimeException('Cannot delete a Paid record directly. Revert its status to Unpaid with a reason first so Transactions and Invoices remain auditable.', 409);
                }
                $stmt = $conn->prepare("DELETE FROM {$table} WHERE {$primaryKey} = ?");
                $stmt->bind_param('i', $id);
                $ok = $stmt->execute();
                $stmt->close();
                if ($ok && $oldDel) {
                    $ptLabel = trim(
                        (trim((string)($oldDel['inv_number'] ?? '')) !== '' ? 'INV ' . trim((string)$oldDel['inv_number']) : "Payment #{$id}")
                        . (trim((string)($oldDel['pharmacy_name'] ?? '')) !== '' ? ' — ' . trim((string)$oldDel['pharmacy_name']) : '')
                    );
                    RecycleBinService::recordDeletion(
                        $conn,
                        'process_tracker',
                        $id,
                        $ptLabel,
                        [
                            'Pharmacy' => $oldDel['pharmacy_name'] ?? '',
                            'Invoice'  => $oldDel['inv_number'] ?? '',
                            'Amount'   => isset($oldDel['processed_amount']) ? '$' . number_format((float)$oldDel['processed_amount'], 2) : '',
                            'Status'   => $oldDel['status'] ?? '',
                            'Date'     => $oldDel['date'] ?? '',
                        ],
                        $oldDel
                    );
                    $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
                    AuditLogService::writeActivity(
                        $conn,
                        "{$actor} deleted pending Process Tracker entry #{$id} ({$oldDel['pharmacy_name']} / {$oldDel['inv_number']}).",
                        'Process Tracker'
                    );
                }
                return ['success' => $ok];

            case 'save':
                return self::saveProcessTracker($conn, $input);

            case 'fetch_history':
                $id = (int)($input['id'] ?? 0);
                $rows = Connection::fetchAll($conn, 'SELECT description, log_date FROM process_tracker_logs WHERE proc_trackerid = ? ORDER BY log_date DESC', 'i', [$id]);
                $history = [];
                foreach ($rows as $row) {
                    $history[] = [
                        'desc' => $row['description'],
                        'date' => date('M d, Y h:i A', strtotime((string)$row['log_date'])),
                    ];
                }
                return ['success' => true, 'history' => $history];

            case 'get_pharmacy_invoices':
            case 'get_all_invoices':
                $name = trim((string)($input['pharmacy_name'] ?? ''));
                if ($name === '') {
                    return ['success' => false, 'message' => 'Pharmacy name required', 'invoices' => []];
                }
                return self::fetchPharmacyAllInvoices($conn, $name);

            case 'get_pharmacy_cards':
                RoleGuard::requireRole(RoleGuard::ACCOUNTING_MANAGERS, true);
                $name = trim((string)($input['pharmacy_name'] ?? ''));
                if ($name === '') {
                    return ['success' => true, 'cards' => [], 'unavailable_count' => 0];
                }
                $cust = Connection::fetchOne(
                    $conn,
                    'SELECT customer_id FROM customer WHERE TRIM(LOWER(customer_name)) = TRIM(LOWER(?)) AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                    's',
                    [$name]
                );
                if (!$cust) {
                    return ['success' => true, 'cards' => [], 'unavailable_count' => 0];
                }
                $cid = (int)$cust['customer_id'];
                $expExpr = PaymentVaultGateService::paymentExpSelectExpr($conn, 'p');
                $hasBrand = Connection::columnExists($conn, 'payment', 'card_brand');
                $brandSel = $hasBrand ? 'p.card_brand' : 'NULL AS card_brand';

                $rows = Connection::fetchAll(
                    $conn,
                    "SELECT p.pay_id, p.customer_cc_last4, p.customer_mop, p.card_name, p.customer_status, {$expExpr}, {$brandSel}
                     FROM payment p
                     WHERE p.customer_id = ?
                       AND UPPER(TRIM(COALESCE(p.customer_status, ''))) = 'AVAILABLE'
                       AND UPPER(TRIM(COALESCE(p.customer_mop, ''))) LIKE '%CARD%'
                     ORDER BY p.pay_id DESC",
                    'i',
                    [$cid]
                );
                $unavailRow = Connection::fetchOne(
                    $conn,
                    "SELECT COUNT(*) AS cnt
                     FROM payment
                     WHERE customer_id = ?
                       AND UPPER(TRIM(COALESCE(customer_mop, ''))) LIKE '%CARD%'
                       AND UPPER(TRIM(COALESCE(customer_status, ''))) != 'AVAILABLE'",
                    'i',
                    [$cid]
                );

                $cards = [];
                foreach ($rows as $row) {
                    $expRaw = trim((string)($row['expiration'] ?? ''));
                    $expDisp = $expRaw;
                    if (preg_match('/^(\d{4})-(\d{2})/', $expRaw, $m)) {
                        $expDisp = $m[2] . '/' . $m[1];
                    }
                    $cards[] = [
                        'pay_id'     => (int)$row['pay_id'],
                        'last4'      => trim((string)($row['customer_cc_last4'] ?? '')),
                        'mop'        => (string)($row['customer_mop'] ?? 'CREDIT CARD'),
                        'card_name'  => trim((string)($row['card_name'] ?? '')) ?: 'Unnamed Card',
                        'card_brand' => trim((string)($row['card_brand'] ?? '')),
                        'expiration' => $expDisp,
                        'status'     => 'AVAILABLE',
                    ];
                }
                return [
                    'success'           => true,
                    'cards'             => $cards,
                    'unavailable_count' => (int)($unavailRow['cnt'] ?? 0),
                ];

            default:
                throw new \InvalidArgumentException('Unsupported process tracker action.');
        }
    }

    public static function fetchProcessTrackerDataTable(mysqli $conn, array $req): array
    {
        $table = 'process_tracker';
        $primaryKey = 'proc_trackerid';
        $colMap = [
            'date'               => 'date',
            'ccdigit'            => 'ccdigit',
            'pharmacy_name'      => 'pharmacy_name',
            'inv_number'         => 'inv_number',
            'processed_amount'   => 'processed_amount',
            'authorization_form' => 'authorization_form',
            'trans_number'       => 'trans_number',
            'status'             => 'status',
            'email'              => 'email',
            'notes'              => 'notes',
            'id'                 => 'proc_trackerid',
        ];
        $dbColumns = [
            'proc_trackerid', 'customer_id', 'date', 'ccdigit', 'pharmacy_name',
            'inv_number', 'processed_amount', 'authorization_form', 'trans_number',
            'status', 'email', 'notes',
        ];

        $reqFilter = (string)($req['filter_status'] ?? '');
        $statusFilterSql = '';
        if ($reqFilter === 'pending') {
            $statusFilterSql = " AND (status = 'Pending' OR status = 'pending' OR LOWER(TRIM(COALESCE(status, ''))) = 'unpaid' OR status = '' OR status IS NULL) ";
        } elseif ($reqFilter === 'processed') {
            $statusFilterSql = " AND UPPER(TRIM(COALESCE(status, ''))) IN ('COMPLETED', 'CANCELLED', 'PAID', 'PAID IN ONE UP', 'DECLINED', 'WEBSITE', 'TO PROCESS', 'PAST DUE', 'WEBSITE ORDER', 'WEBSITE PAID', 'PAYLINK', 'PAYLINK PAID', 'SENT') ";
        }

        $startDate = trim((string)($req['start_date'] ?? ''));
        $endDate = trim((string)($req['end_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $startDate = '';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $endDate = '';
        }
        $dateFilterSql = '';
        if ($startDate !== '' && $endDate !== '') {
            $dateFilterSql = " AND date BETWEEN '{$startDate}' AND '{$endDate}' ";
        } elseif ($startDate !== '') {
            $dateFilterSql = " AND date >= '{$startDate}' ";
        } elseif ($endDate !== '') {
            $dateFilterSql = " AND date <= '{$endDate}' ";
        }

        $finalFilterSql = $statusFilterSql . $dateFilterSql;
        $sqlBase = 'SELECT ' . implode(', ', $dbColumns) . " FROM {$table}";
        $sqlTotal = "SELECT COUNT({$primaryKey}) FROM {$table}" . ($statusFilterSql !== '' ? " WHERE 1=1 {$statusFilterSql}" : '');

        $whereSql = '';
        $params = [];
        $types = '';
        if (!empty($req['search']['value'])) {
            $term = '%' . (string)$req['search']['value'] . '%';
            $whereSql = ' WHERE (pharmacy_name LIKE ? OR inv_number LIKE ? OR notes LIKE ? OR status LIKE ? OR email LIKE ? OR ccdigit LIKE ? OR authorization_form LIKE ? OR trans_number LIKE ?)';
            $params = [$term, $term, $term, $term, $term, $term, $term, $term];
            $types = 'ssssssss';
        }
        if (isset($req['columns']) && is_array($req['columns'])) {
            foreach ($req['columns'] as $col) {
                $searchVal = (string)($col['search']['value'] ?? '');
                $dataKey = (string)($col['data'] ?? '');
                if ($searchVal !== '' && isset($colMap[$dataKey])) {
                    $whereSql .= ($whereSql === '' ? ' WHERE ' : ' AND ') . "{$colMap[$dataKey]} LIKE ? ";
                    $params[] = "%{$searchVal}%";
                    $types .= 's';
                }
            }
        }
        if ($whereSql !== '') {
            if ($finalFilterSql !== '') {
                $whereSql .= $finalFilterSql;
            }
        } elseif ($finalFilterSql !== '') {
            $whereSql = " WHERE 1=1 {$finalFilterSql}";
        }

        $sqlFinal = $sqlBase . $whereSql . ' ORDER BY date DESC';
        $start = max(0, (int)($req['start'] ?? 0));
        $reqLength = isset($req['length']) ? (int)$req['length'] : 25;
        if ($reqLength > 0) {
            $limit = min(500, $reqLength);
            $sqlFinal .= ' LIMIT ' . $start . ', ' . $limit;
        } elseif ($reqLength === 0) {
            $sqlFinal .= ' LIMIT ' . $start . ', 25';
        }

        $totalRow = Connection::fetchOne($conn, "SELECT COUNT({$primaryKey}) AS cnt FROM {$table}" . ($statusFilterSql !== '' ? " WHERE 1=1 {$statusFilterSql}" : ''));
        $filtRow = Connection::fetchOne($conn, "SELECT COUNT({$primaryKey}) AS cnt FROM {$table} {$whereSql}", $types, $params);
        $rows = Connection::fetchAll($conn, $sqlFinal, $types, $params);

        foreach ($rows as &$row) {
            $row['id'] = $row['proc_trackerid'];
            $row['processed_amount'] = '$' . number_format((float)$row['processed_amount'], 2);
            if (empty($row['customer_id']) || (int)$row['customer_id'] === 0) {
                $f = Connection::fetchOne($conn, 'SELECT customer_id FROM customer WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?)) LIMIT 1', 's', [trim((string)($row['pharmacy_name'] ?? ''))]);
                if ($f) {
                    $row['customer_id'] = $f['customer_id'];
                    Connection::execute($conn, 'UPDATE process_tracker SET customer_id = ? WHERE proc_trackerid = ?', 'ii', [(int)$f['customer_id'], (int)$row['id']]);
                }
            }
        }
        unset($row);

        return [
            'draw'            => (int)($req['draw'] ?? 0),
            'recordsTotal'    => (int)($totalRow['cnt'] ?? 0),
            'recordsFiltered' => (int)($filtRow['cnt'] ?? 0),
            'data'            => $rows,
        ];
    }

    private static function saveProcessTracker(mysqli $conn, array $input): array
    {
        if (!RoleGuard::hasRole(RoleGuard::ACCOUNTING_MANAGERS)) {
            throw new \RuntimeException('Only Accounting and Admin can add or modify payment records.', 403);
        }
        InvoiceSyncService::ensureAccountingSchema($conn);
        $table = 'process_tracker';
        $primaryKey = 'proc_trackerid';
        $id = isset($input['id']) && is_numeric($input['id']) ? (int)$input['id'] : 0;
        $userName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System');

        $new = [
            'date'               => trim((string)($input['date'] ?? '')),
            'ccdigit'            => normalize_upper((string)($input['ccdigit'] ?? '')),
            'pharmacy_name'      => normalize_upper((string)($input['pharmacy_name'] ?? '')),
            'inv_number'         => normalize_upper((string)($input['inv_number'] ?? '')),
            'processed_amount'   => trim((string)($input['processed_amount'] ?? '')),
            'authorization_form' => normalize_upper((string)($input['authorization_form'] ?? '')),
            'trans_number'       => normalize_upper((string)($input['trans_number'] ?? '0')),
            'status'             => trim((string)($input['status'] ?? '')),
            'email'              => normalize_email((string)($input['email'] ?? '')),
            'notes'              => normalize_note((string)($input['notes'] ?? '')),
        ];
        $paymentMethod = normalize_upper((string)($input['payment_method'] ?? ''));
        $revertReason = trim((string)($input['revert_reason'] ?? ''));
        $reqErpInvId = isset($input['erp_invoice_id']) && is_numeric($input['erp_invoice_id']) ? (int)$input['erp_invoice_id'] : 0;
        $reqPayId = isset($input['pay_id']) && is_numeric($input['pay_id']) ? (int)$input['pay_id'] : 0;

        $old = $id > 0
            ? Connection::fetchOne($conn, "SELECT * FROM {$table} WHERE {$primaryKey} = ?", 'i', [$id])
            : null;
        if ($id > 0 && !$old) {
            throw new \RuntimeException('Process tracker record not found.', 404);
        }
        $procAmtRaw = str_replace([',', '$', ' '], '', $new['processed_amount']);
        if ($procAmtRaw !== '' && (!is_numeric($procAmtRaw) || (float)$procAmtRaw < 0)) {
            throw new \InvalidArgumentException('Processed amount must be a valid non-negative number.');
        }
        if ($new['date'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $new['date'])) {
            throw new \InvalidArgumentException('Date must use YYYY-MM-DD format.');
        }

        $oldStatusUpper = strtoupper(trim((string)($old['status'] ?? '')));
        $newStatusUpper = strtoupper(trim((string)$new['status']));
        if ($newStatusUpper === 'PAID IN ONE UP' && $oldStatusUpper !== 'PAID IN ONE UP') {
            $new['status'] = 'PAID';
            $newStatusUpper = 'PAID';
        }
        $oldStatusWasPaid = ($old !== null) && in_array($oldStatusUpper, InvoiceSyncService::PAID_TRIGGER_STATUSES, true);
        $newStatusIsPaid = in_array($newStatusUpper, InvoiceSyncService::PAID_TRIGGER_STATUSES, true);
        $isReversal = $oldStatusWasPaid && !$newStatusIsPaid;

        $oldPaidOrCollected = ($old !== null) && InvoiceSyncService::isPaidOrCollectedStatus((string)($old['status'] ?? ''));
        $newPaidOrCollected = InvoiceSyncService::isPaidOrCollectedStatus((string)$new['status']);
        if (($oldPaidOrCollected || $newPaidOrCollected) && !RoleGuard::canVerifyInvoicePayment()) {
            throw new \RuntimeException('Only Accounting and Admin can verify, mark, modify, or revert Paid invoice payments.', 403);
        }
        if ($isReversal && $revertReason === '') {
            throw new \InvalidArgumentException('A reversal reason is required when reverting a Paid payment back to ' . ($new['status'] ?: 'Unpaid') . '.');
        }

        if ($id > 0 && $old) {
            $diffs = [];
            $labels = [
                'date'               => 'Date',
                'ccdigit'            => 'CC Digits',
                'pharmacy_name'      => 'Pharmacy Name',
                'inv_number'         => 'Invoice Number',
                'processed_amount'   => 'Processed Amount',
                'authorization_form' => 'Authorized By',
                'trans_number'       => 'Transaction Number',
                'status'             => 'Status',
                'email'              => 'Email Address',
                'notes'              => 'Notes',
            ];
            foreach ($new as $key => $newVal) {
                $oldVal = $old[$key] ?? '';
                if (trim((string)$oldVal) !== trim((string)$newVal)) {
                    $diffs[] = $labels[$key] . ' from ' . (($oldVal === '' || $oldVal === null) ? 'N/A' : $oldVal) . ' to ' . ($newVal === '' ? 'N/A' : $newVal);
                }
            }
            $uName = strtoupper($userName);
            $pName = strtoupper((string)($old['pharmacy_name'] ?? $new['pharmacy_name']));
            $description = !empty($diffs) ? "{$uName} updated {$pName}: " . implode(', ', $diffs) : "{$uName} saved {$pName} without changes.";
            if ($isReversal) {
                $description .= " | REVERT REASON: {$revertReason}";
            }
        } else {
            $uName = strtoupper($userName);
            $pName = strtoupper($new['pharmacy_name']);
            $description = "{$uName} created record for {$pName} (Inv: {$new['inv_number']})";
        }

        $custRow = Connection::fetchOne(
            $conn,
            'SELECT customer_id FROM customer WHERE UPPER(TRIM(customer_name)) = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            's',
            [$new['pharmacy_name']]
        );
        $custId = $custRow ? (int)$custRow['customer_id'] : null;

        $erpInvId = $reqErpInvId > 0 ? $reqErpInvId : (int)($old['erp_invoice_id'] ?? 0);
        if ($erpInvId <= 0 && $new['inv_number'] !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            $invRow = $custId
                ? Connection::fetchOne($conn, 'SELECT erp_invoice_id FROM erp_invoices WHERE customer_id = ? AND UPPER(TRIM(invoice_no)) = ? LIMIT 1', 'is', [$custId, $new['inv_number']])
                : Connection::fetchOne($conn, 'SELECT erp_invoice_id FROM erp_invoices WHERE UPPER(TRIM(invoice_no)) = ? LIMIT 1', 's', [$new['inv_number']]);
            if ($invRow) {
                $erpInvId = (int)$invRow['erp_invoice_id'];
            }
        }
        $erpInvParam = $erpInvId > 0 ? $erpInvId : null;

        $hasPtExt = Connection::columnExists($conn, $table, 'payment_method') && Connection::columnExists($conn, $table, 'revert_reason');
        $hasPtPayId = Connection::columnExists($conn, $table, 'pay_id');

        // Auto-register stored payment method into Credit Cards module (`payment` table)
        $resolvedPayId = $reqPayId > 0 ? $reqPayId : (int)($old['pay_id'] ?? 0);
        $autoSavedMethod = false;
        if ($custId && $custId > 0) {
            [$resolvedPayId, $autoSavedMethod] = self::ensurePaymentMethodRegisteredFromTracker(
                $conn,
                $custId,
                $resolvedPayId,
                $new['ccdigit'],
                $paymentMethod,
                $new['authorization_form'],
                $new['date'],
                $userName
            );
        }

        if ($id === 0) {
            if ($hasPtExt) {
                $finalId = Connection::insert(
                    $conn,
                    "INSERT INTO {$table} (date, ccdigit, pharmacy_name, customer_id, erp_invoice_id, inv_number, processed_amount, authorization_form, payment_method, trans_number, status, email, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
                    'sssiissssssss',
                    [$new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $erpInvParam, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $paymentMethod, $new['trans_number'], $new['status'], $new['email'], $new['notes']]
                );
            } else {
                $finalId = Connection::insert(
                    $conn,
                    "INSERT INTO {$table} (date, ccdigit, pharmacy_name, customer_id, inv_number, processed_amount, authorization_form, trans_number, status, email, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
                    'sssisssssss',
                    [$new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $new['trans_number'], $new['status'], $new['email'], $new['notes']]
                );
            }
        } else {
            $finalId = $id;
            if ($hasPtExt) {
                if ($isReversal) {
                    Connection::execute(
                        $conn,
                        "UPDATE {$table} SET date=?, ccdigit=?, pharmacy_name=?, customer_id=?, erp_invoice_id=?, inv_number=?, processed_amount=?, authorization_form=?, payment_method=?, trans_number=?, status=?, email=?, notes=?, revert_reason=?, reverted_by=?, reverted_at=NOW() WHERE {$primaryKey}=?",
                        'sssiissssssssssi',
                        [$new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $erpInvParam, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $paymentMethod, $new['trans_number'], $new['status'], $new['email'], $new['notes'], mb_substr($revertReason, 0, 255), mb_substr($userName, 0, 150), $id]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        "UPDATE {$table} SET date=?, ccdigit=?, pharmacy_name=?, customer_id=?, erp_invoice_id=?, inv_number=?, processed_amount=?, authorization_form=?, payment_method=?, trans_number=?, status=?, email=?, notes=? WHERE {$primaryKey}=?",
                        'sssiissssssssi',
                        [$new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $erpInvParam, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $paymentMethod, $new['trans_number'], $new['status'], $new['email'], $new['notes'], $id]
                    );
                }
            } else {
                Connection::execute(
                    $conn,
                    "UPDATE {$table} SET date=?, ccdigit=?, pharmacy_name=?, customer_id=?, inv_number=?, processed_amount=?, authorization_form=?, trans_number=?, status=?, email=?, notes=? WHERE {$primaryKey}=?",
                    'sssisssssssi',
                    [$new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $new['trans_number'], $new['status'], $new['email'], $new['notes'], $id]
                );
            }
        }

        Connection::execute($conn, 'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)', 'is', [$finalId, $description]);

        if ($hasPtPayId && $resolvedPayId > 0) {
            Connection::execute($conn, "UPDATE {$table} SET pay_id = ? WHERE {$primaryKey} = ?", 'ii', [$resolvedPayId, $finalId]);
        }

        $transNoClean = trim($new['trans_number']);
        $transNoValid = ($transNoClean !== '' && $transNoClean !== '0');
        if ($newStatusIsPaid && $transNoValid && !$oldStatusWasPaid) {
            $dup = Connection::fetchOne(
                $conn,
                "SELECT trans_id FROM `transaction` WHERE UPPER(TRIM(trans_no)) = ? AND UPPER(TRIM(trans_status)) NOT IN ('VOID', 'DECLINED') LIMIT 1",
                's',
                [$transNoClean]
            );
            if (!$dup) {
                $transUser = normalize_upper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System'));
                if (Connection::columnExists($conn, 'transaction', 'proc_trackerid')) {
                    Connection::execute(
                        $conn,
                        'INSERT INTO `transaction` (customer_id, proc_trackerid, erp_invoice_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, customer_name, ar_comment) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        'iiissssssssss',
                        [$custId, $finalId, $erpInvParam, $new['date'], $new['inv_number'], $new['processed_amount'], $transNoClean, $new['status'], $new['ccdigit'], $transUser, $new['authorization_form'], $new['pharmacy_name'], $new['notes']]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        'INSERT INTO `transaction` (customer_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, ar_comment) VALUES (?,?,?,?,?,?,?,?,?,?)',
                        'isssssssss',
                        [$custId, $new['date'], $new['inv_number'], $new['processed_amount'], $transNoClean, $new['status'], $new['ccdigit'], $transUser, $new['authorization_form'], $new['notes']]
                    );
                }
            }
        }

        if ($isReversal) {
            $targetTxStatus = ($newStatusUpper === 'DECLINED' || $newStatusUpper === 'DECLINE') ? 'DECLINED' : 'VOID';
            $voidStamp = "[{$targetTxStatus} " . date('Y-m-d H:i') . " by {$userName}: {$revertReason}]";
            $oldTransNo = trim((string)($old['trans_number'] ?? ''));
            $hasTxVoidCols = Connection::columnExists($conn, 'transaction', 'proc_trackerid') && Connection::columnExists($conn, 'transaction', 'void_reason');

            $matchedTx = $hasTxVoidCols
                ? Connection::fetchAll($conn, "SELECT trans_id, ar_comment FROM `transaction` WHERE proc_trackerid = ? AND UPPER(TRIM(trans_status)) NOT IN ('VOID', 'DECLINED')", 'i', [$finalId])
                : [];
            if (empty($matchedTx) && $new['inv_number'] !== '') {
                $txNumToMatch = ($oldTransNo !== '' && $oldTransNo !== '0') ? $oldTransNo : $transNoClean;
                if ($txNumToMatch !== '' && $txNumToMatch !== '0') {
                    $matchedTx = Connection::fetchAll($conn, "SELECT trans_id, ar_comment FROM `transaction` WHERE UPPER(TRIM(trans_invoice)) = ? AND UPPER(TRIM(trans_no)) = ? AND UPPER(TRIM(trans_status)) NOT IN ('VOID', 'DECLINED')", 'ss', [$new['inv_number'], $txNumToMatch]);
                } elseif ($custId) {
                    $matchedTx = Connection::fetchAll($conn, "SELECT trans_id, ar_comment FROM `transaction` WHERE customer_id = ? AND UPPER(TRIM(trans_invoice)) = ? AND UPPER(TRIM(trans_status)) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'SUCCESS')", 'is', [$custId, $new['inv_number']]);
                }
            }
            foreach ($matchedTx as $mtx) {
                $prevComment = trim((string)($mtx['ar_comment'] ?? ''));
                $nextComment = mb_substr(trim($prevComment !== '' ? ($prevComment . ' ' . $voidStamp) : $voidStamp), 0, 255);
                if ($hasTxVoidCols) {
                    Connection::execute($conn, 'UPDATE `transaction` SET trans_status = ?, ar_comment = ?, void_reason = ?, voided_by = ?, voided_at = NOW() WHERE trans_id = ?', 'ssssi', [$targetTxStatus, $nextComment, mb_substr($revertReason, 0, 255), mb_substr($userName, 0, 150), (int)$mtx['trans_id']]);
                } else {
                    Connection::execute($conn, 'UPDATE `transaction` SET trans_status = ?, ar_comment = ? WHERE trans_id = ?', 'ssi', [$targetTxStatus, $nextComment, (int)$mtx['trans_id']]);
                }
            }

            AuditLogService::writeActivity(
                $conn,
                "{$userName} reverted payment for {$new['pharmacy_name']} (Inv: {$new['inv_number']}) from {$oldStatusUpper} to {$new['status']}. Linked transaction(s) marked {$targetTxStatus}. Reason: {$revertReason}",
                'Payment Reversal'
            );
            AuditLogService::notifyRoles(
                $conn,
                ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES'],
                'payment_reverted',
                "Payment Reverted to {$new['status']}: {$new['inv_number']}",
                "{$userName} reverted {$new['pharmacy_name']} invoice {$new['inv_number']} from {$oldStatusUpper} to {$new['status']}. Reason: {$revertReason}",
                NotificationService::buildSafeLink('/trackers', [
                    'tab'          => 'process',
                    'highlight_pt' => $finalId,
                    'inv_no'       => (string)$new['inv_number'],
                ]),
                $userName
            );
        } elseif ($newStatusIsPaid && !$oldStatusWasPaid) {
            AuditLogService::writeActivity(
                $conn,
                "{$userName} posted {$new['status']} payment for {$new['pharmacy_name']} (Inv: {$new['inv_number']}, Amount: $" . number_format((float)$new['processed_amount'], 2) . ').',
                'Process Tracker'
            );
        }

        if ($new['inv_number'] !== '' || $erpInvId > 0) {
            if (in_array($newStatusUpper, ['CANCELLED', 'CANCELED'], true)) {
                ErpService::syncInvoiceStatusFromTracker($conn, $new['inv_number'], $new['status'], (int)($custId ?? 0), (int)($erpInvParam ?? 0));
            } else {
                InvoiceSyncService::recalculateInvoiceSettlement($conn, $erpInvParam, null, $new['inv_number'], $custId, $paymentMethod, $new['date']);
            }
        }

        $sendEmail = filter_var($input['send_email'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $sendToEmail = normalize_email((string)($input['send_to_email'] ?? $input['email'] ?? ''));
        $sendCcEmails = trim((string)($input['cc_emails'] ?? ''));
        $sendSubject = trim((string)($input['email_subject'] ?? ''));
        $sendMessage = trim((string)($input['email_message'] ?? ''));

        $emailSent = false;
        $emailTo = '';
        $emailError = '';
        $hasPaidWord = (preg_match('/\bPAID\b/i', $newStatusUpper) === 1);
        if (!$hasPaidWord && $new['inv_number'] !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            $chkInv = $erpInvParam
                ? Connection::fetchOne($conn, 'SELECT status FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$erpInvParam])
                : null;
            if ($chkInv && preg_match('/\bPAID\b/i', (string)($chkInv['status'] ?? '')) === 1) {
                $hasPaidWord = true;
            }
        }
        if (!$hasPaidWord && $new['inv_number'] !== '' && Connection::tableExists($conn, 'mgp_maintracker')) {
            $chkMt = Connection::fetchOne(
                $conn,
                'SELECT payment_status FROM mgp_maintracker WHERE UPPER(TRIM(inv_no)) = ? AND (is_deleted = 0 OR is_deleted IS NULL) ORDER BY mgptracker_id DESC LIMIT 1',
                's',
                [$new['inv_number']]
            );
            if ($chkMt && preg_match('/\bPAID\b/i', (string)($chkMt['payment_status'] ?? '')) === 1) {
                $hasPaidWord = true;
            }
        }

        if ($sendEmail && $hasPaidWord) {
            try {
                $mailRes = PaymentChargeService::sendChargeReceiptEmail(
                    $conn,
                    $finalId,
                    $sendToEmail,
                    $sendCcEmails,
                    $sendSubject,
                    $sendMessage
                );
                $emailSent = true;
                $emailTo = (string)($mailRes['sent_to'] ?? $sendToEmail);
            } catch (\Throwable $mailEx) {
                $emailError = $mailEx->getMessage();
                error_log('TrackerMutationService::saveProcessTracker email failed: ' . $emailError);
            }
        }

        $msgParts = [];
        if ($isReversal) {
            $msgParts[] = "Reverted to {$new['status']}. Transaction marked for audit history and invoice reopened.";
        } else {
            $msgParts[] = $autoSavedMethod
                ? 'Saved and logged. Payment method was automatically registered in Credit Cards.'
                : 'Saved and logged successfully.';
        }
        if ($sendEmail && $hasPaidWord) {
            if ($emailSent) {
                $msgParts[] = "Email sent to {$emailTo}.";
            } else {
                $msgParts[] = 'Email could not be sent: ' . ($emailError ?: 'Check SMTP settings.');
            }
        }

        return [
            'success'                   => true,
            'id'                        => $finalId,
            'proc_trackerid'            => $finalId,
            'message'                   => implode(' ', $msgParts),
            'reverted'                  => $isReversal,
            'pay_id'                    => $resolvedPayId > 0 ? $resolvedPayId : null,
            'payment_method_auto_saved' => $autoSavedMethod,
            'email_sent'                => $emailSent,
            'email_to'                  => $emailTo,
            'email_error'               => $emailError,
        ];
    }

    /**
     * Fetch ALL existing invoices (open/unpaid first, then paid/closed) for a pharmacy
     * from both OneUp ERP (`erp_invoices`) and `mgp_maintracker`.
     */
    private static function fetchPharmacyAllInvoices(mysqli $conn, string $pharmacyName): array
    {
        $cust = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_email FROM customer WHERE TRIM(LOWER(customer_name)) = TRIM(LOWER(?)) AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            's',
            [$pharmacyName]
        );
        $custId = $cust ? (int)$cust['customer_id'] : 0;
        $custEmail = $cust ? trim((string)($cust['customer_email'] ?? '')) : '';

        $seen = [];
        $openList = [];
        $closedList = [];

        if ($custId > 0 && Connection::tableExists($conn, 'erp_invoices')) {
            $hasBalCols = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
            $balExpr = $hasBalCols
                ? 'COALESCE(balance_due, GREATEST(0, total_amount - amount_paid - credit_applied))'
                : 'total_amount';
            $erpRows = Connection::fetchAll(
                $conn,
                "SELECT erp_invoice_id, invoice_no, invoice_date, due_date, total_amount, {$balExpr} AS balance_due, status
                 FROM erp_invoices
                 WHERE customer_id = ?
                   AND LOWER(TRIM(COALESCE(status, ''))) NOT IN ('draft')
                 ORDER BY invoice_date DESC, erp_invoice_id DESC
                 LIMIT 250",
                'i',
                [$custId]
            );
            foreach ($erpRows as $er) {
                $rawNo = trim((string)($er['invoice_no'] ?? ''));
                $key = ErpService::normalizeInvoiceNoKey($rawNo);
                if ($rawNo === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $eid = (int)$er['erp_invoice_id'];
                $totalAmt = round((float)($er['total_amount'] ?? 0), 2);
                $balAmt = round(max(0, (float)($er['balance_due'] ?? $totalAmt)), 2);
                $statusStr = trim((string)($er['status'] ?? 'Unpaid'));
                $containsPaid = preg_match('/\bPAID\b/i', $statusStr) === 1;
                $isPaid = $containsPaid || in_array(strtoupper($statusStr), ['CANCELLED', 'CANCELED'], true) || $balAmt <= 0.004;
                $item = [
                    'inv_no'               => $rawNo,
                    'erp_invoice_id'       => $eid,
                    'date'                 => (string)($er['invoice_date'] ?? ''),
                    'due_date'             => (string)($er['due_date'] ?? ''),
                    'total_amount'         => number_format($totalAmt, 2, '.', ''),
                    'balance_due'          => number_format($balAmt, 2, '.', ''),
                    'formatted_amount'     => number_format($totalAmt, 2),
                    'formatted_balance'    => number_format($balAmt, 2),
                    'payment_status'       => $statusStr,
                    'is_paid'              => $isPaid,
                    'contains_paid'        => $containsPaid,
                    'source'               => 'erp',
                    'invoice_view_url'     => '/table_settings/erp_so_pdf.php?type=inv&id=' . $eid,
                    'invoice_download_url' => '/table_settings/erp_so_pdf.php?type=inv&id=' . $eid . '&download=1',
                ];
                if ($isPaid) {
                    $closedList[] = $item;
                } else {
                    $openList[] = $item;
                }
            }
        }

        $legacyPdfByNo = [];
        if ($custId > 0 && Connection::tableExists($conn, 'invoice')) {
            $legRows = Connection::fetchAll(
                $conn,
                "SELECT invoice_id, invoice_no FROM invoice
                 WHERE customerID = ? AND (is_deleted = 0 OR is_deleted IS NULL)
                   AND invoice_file IS NOT NULL AND TRIM(invoice_file) != ''
                 ORDER BY invoice_id DESC",
                'i',
                [$custId]
            );
            foreach ($legRows as $lr) {
                $lk = ErpService::normalizeInvoiceNoKey((string)($lr['invoice_no'] ?? ''));
                if ($lk !== '' && !isset($legacyPdfByNo[$lk])) {
                    $legacyPdfByNo[$lk] = (int)$lr['invoice_id'];
                }
            }
        }

        if (Connection::tableExists($conn, 'mgp_maintracker')) {
            $hasMtBal = Connection::columnExists($conn, 'mgp_maintracker', 'balance_due');
            $hasMtErp = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
            $mtBalExpr = $hasMtBal ? 'COALESCE(balance_due, total_amount)' : 'total_amount';
            $mtErpExpr = $hasMtErp ? 'erp_invoice_id' : 'NULL AS erp_invoice_id';

            $mtRows = $custId > 0
                ? Connection::fetchAll(
                    $conn,
                    "SELECT inv_no, date, due_date, total_amount, {$mtBalExpr} AS balance_due, payment_status, {$mtErpExpr}
                     FROM mgp_maintracker
                     WHERE (customerID = ? OR TRIM(LOWER(account_name)) = TRIM(LOWER(?)))
                       AND (is_deleted = 0 OR is_deleted IS NULL)
                     ORDER BY date DESC, mgptracker_id DESC
                     LIMIT 250",
                    'is',
                    [$custId, $pharmacyName]
                )
                : Connection::fetchAll(
                    $conn,
                    "SELECT inv_no, date, due_date, total_amount, {$mtBalExpr} AS balance_due, payment_status, {$mtErpExpr}
                     FROM mgp_maintracker
                     WHERE TRIM(LOWER(account_name)) = TRIM(LOWER(?))
                       AND (is_deleted = 0 OR is_deleted IS NULL)
                     ORDER BY date DESC, mgptracker_id DESC
                     LIMIT 250",
                    's',
                    [$pharmacyName]
                );

            foreach ($mtRows as $mr) {
                $rawNo = trim((string)($mr['inv_no'] ?? ''));
                $key = ErpService::normalizeInvoiceNoKey($rawNo);
                if ($rawNo === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $totalAmt = round((float)preg_replace('/[^0-9.]/', '', (string)($mr['total_amount'] ?? '0')), 2);
                $balAmt = round((float)preg_replace('/[^0-9.]/', '', (string)($mr['balance_due'] ?? $totalAmt)), 2);
                $statusStr = InvoiceSyncService::canonicalizePaidAlias(trim((string)($mr['payment_status'] ?? 'PENDING'))) ?: 'PENDING';
                $containsPaid = preg_match('/\bPAID\b/i', $statusStr) === 1;
                $isPaid = $containsPaid || InvoiceSyncService::isTrackerPaidStatus($statusStr) || in_array(strtoupper($statusStr), ['CANCELLED', 'CANCELED'], true);
                $mtErpId = !empty($mr['erp_invoice_id']) ? (int)$mr['erp_invoice_id'] : null;
                $legInvId = $legacyPdfByNo[$key] ?? 0;

                if ($mtErpId && $mtErpId > 0) {
                    $viewUrl = '/table_settings/erp_so_pdf.php?type=inv&id=' . $mtErpId;
                    $dlUrl = $viewUrl . '&download=1';
                } elseif ($legInvId > 0) {
                    $viewUrl = '/table_settings/download_invoice.php?invoice_id=' . $legInvId . '&inline=1';
                    $dlUrl = '/table_settings/download_invoice.php?invoice_id=' . $legInvId;
                } else {
                    $viewUrl = '';
                    $dlUrl = '';
                }

                $item = [
                    'inv_no'               => $rawNo,
                    'erp_invoice_id'       => $mtErpId,
                    'date'                 => (string)($mr['date'] ?? ''),
                    'due_date'             => (string)($mr['due_date'] ?? ''),
                    'total_amount'         => number_format($totalAmt, 2, '.', ''),
                    'balance_due'          => number_format($balAmt, 2, '.', ''),
                    'formatted_amount'     => number_format($totalAmt, 2),
                    'formatted_balance'    => number_format($balAmt, 2),
                    'payment_status'       => $statusStr,
                    'is_paid'              => $isPaid,
                    'contains_paid'        => $containsPaid,
                    'source'               => 'tracker',
                    'invoice_view_url'     => $viewUrl,
                    'invoice_download_url' => $dlUrl,
                ];
                if ($isPaid) {
                    $closedList[] = $item;
                } else {
                    $openList[] = $item;
                }
            }
        }

        return [
            'success'        => true,
            'customer_email' => $custEmail,
            'invoices'       => array_merge($openList, $closedList),
            'open_count'     => count($openList),
            'closed_count'   => count($closedList),
        ];
    }

    /**
     * Automatically ensure any stored/registered payment method entered in Tracker -> Payments
     * is saved in the Credit Cards module (`payment` table) without duplicating existing records.
     *
     * @return array{0: int, 1: bool} [resolvedPayId, wasCreated]
     */
    private static function ensurePaymentMethodRegisteredFromTracker(
        mysqli $conn,
        int $custId,
        int $existingPayId,
        string $ccDigitRaw,
        string $paymentMethodRaw,
        string $authorizedBy,
        string $payDate,
        string $actorName
    ): array {
        if ($custId <= 0 || !Connection::tableExists($conn, 'payment')) {
            return [$existingPayId, false];
        }

        $digits = preg_replace('/\D+/', '', $ccDigitRaw) ?? '';
        $last4 = strlen($digits) >= 4 ? substr($digits, -4) : '';

        if ($existingPayId > 0) {
            $verified = Connection::fetchOne(
                $conn,
                'SELECT pay_id FROM payment WHERE pay_id = ? AND customer_id = ? LIMIT 1',
                'ii',
                [$existingPayId, $custId]
            );
            if ($verified) {
                return [(int)$verified['pay_id'], false];
            }
        }

        if ($last4 === '') {
            return [0, false];
        }

        $dup = Connection::fetchOne(
            $conn,
            "SELECT pay_id FROM payment
             WHERE customer_id = ? AND RIGHT(TRIM(COALESCE(customer_cc_last4, '')), 4) = ?
             ORDER BY pay_id DESC LIMIT 1",
            'is',
            [$custId, $last4]
        );
        if ($dup) {
            return [(int)$dup['pay_id'], false];
        }

        $allowedMops = ['CREDIT CARD', 'ACH', 'CHEQUE', 'ACH CHEQUE', 'COD'];
        $mop = in_array($paymentMethodRaw, $allowedMops, true) ? $paymentMethodRaw : 'CREDIT CARD';

        $custMeta = Connection::fetchOne(
            $conn,
            'SELECT customer_name, billing_address, payment_terms_label FROM customer WHERE customer_id = ? LIMIT 1',
            'i',
            [$custId]
        );
        $allowedTerms = ['NET 30', 'NET 15', 'NET 10', 'NET 7', 'NET 60', 'AUTOPAY ON DUE', 'AUTOPAY COD', 'CC', 'ACH', 'COD', 'PREPAID'];
        $rawTerms = strtoupper(trim((string)($custMeta['payment_terms_label'] ?? 'NET 30')));
        $terms = in_array($rawTerms, $allowedTerms, true) ? $rawTerms : 'NET 30';
        $billAddr = normalize_upper((string)($custMeta['billing_address'] ?? ''));
        $isCard = ($mop === 'CREDIT CARD');
        $cardName = $isCard ? normalize_upper($authorizedBy) : '';
        $nameOnBank = !$isCard ? normalize_upper($authorizedBy) : '';
        $ccBill = $isCard ? $billAddr : '';
        $bankBill = !$isCard ? $billAddr : '';
        $dateVal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate) ? $payDate : date('Y-m-d');

        $defaultVaultHash = '';
        try {
            $defaultVaultHash = PaymentVaultGateService::resolveNewMethodVaultPasswordHash($conn);
        } catch (\Throwable $e) {
            $defaultVaultHash = '';
        }

        $nullVal = null;
        $zeroVal = 0;
        $emptyStr = '';
        $statusAvail = 'AVAILABLE';

        try {
            $newPayId = Connection::insert(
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
                    $custId,
                    $emptyStr,
                    $emptyStr,
                    $mop,
                    $nullVal,
                    $last4,
                    $zeroVal,
                    $nullVal,
                    $statusAvail,
                    $cardName,
                    $terms,
                    $nullVal,
                    $zeroVal,
                    $defaultVaultHash,
                    $ccBill,
                    $nameOnBank,
                    $bankBill,
                    $dateVal,
                ]
            );

            $custName = (string)($custMeta['customer_name'] ?? "Customer #{$custId}");
            $logMsg = "{$actorName} auto-registered {$mop} (•••• {$last4}) for {$custName} in Credit Cards module from Tracker → Payments.";
            AuditLogService::writeActivity($conn, $logMsg, 'Payment Vault');
            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'      => $newPayId,
                'customer_id' => $custId,
                'card_last4'  => $last4,
                'action_type' => 'METHOD_AUTO_SAVED_FROM_TRACKER',
                'status'      => $statusAvail,
                'details'     => $logMsg,
            ]);

            return [$newPayId, true];
        } catch (\Throwable $e) {
            error_log('TrackerMutationService::ensurePaymentMethodRegisteredFromTracker failed: ' . $e->getMessage());
            return [0, false];
        }
    }

    private static function isLinkedErpInvoicePaid(mysqli $conn, int $idOrTrackerId, string $invNo, bool $byMainTrackerId): bool
    {
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            return false;
        }
        if ($byMainTrackerId && Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')) {
            $row = Connection::fetchOne($conn, 'SELECT status FROM erp_invoices WHERE main_tracker_id = ? LIMIT 1', 'i', [$idOrTrackerId]);
            if ($row && strcasecmp((string)($row['status'] ?? ''), 'Paid') === 0) {
                return true;
            }
        } elseif (!$byMainTrackerId && $idOrTrackerId > 0) {
            $row = Connection::fetchOne($conn, 'SELECT status FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$idOrTrackerId]);
            if ($row && strcasecmp((string)($row['status'] ?? ''), 'Paid') === 0) {
                return true;
            }
        }
        if (trim($invNo) !== '') {
            $normKey = ErpService::normalizeInvoiceNoKey($invNo);
            if ($normKey !== '') {
                $row2 = Connection::fetchOne(
                    $conn,
                    "SELECT status FROM erp_invoices WHERE REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ? LIMIT 1",
                    's',
                    [$normKey]
                );
                return ($row2 && strcasecmp((string)($row2['status'] ?? ''), 'Paid') === 0);
            }
        }
        return false;
    }

    private static function stampVerifiedPayment(mysqli $conn, int $syncedErpId): void
    {
        $vId = (int)($_SESSION['user_id'] ?? 0);
        $vName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User')) ?: 'User';
        Connection::execute(
            $conn,
            "UPDATE erp_invoices
             SET paid_at = COALESCE(paid_at, NOW()),
                 payment_verified_by = COALESCE(payment_verified_by, ?),
                 payment_verified_by_name = COALESCE(payment_verified_by_name, ?),
                 payment_verified_at = COALESCE(payment_verified_at, NOW())
             WHERE erp_invoice_id = ? AND status = 'Paid'",
            'isi',
            [$vId > 0 ? $vId : null, $vName, $syncedErpId]
        );
    }

    private static function writeMainTrackerLogs(mysqli $conn, int $trackerId, string $logDesc, string $username): void
    {
        $l1 = @$conn->prepare('INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)');
        if ($l1) {
            $l1->bind_param('is', $trackerId, $logDesc);
            $l1->execute();
            $l1->close();
        }
        AuditLogService::writeActivity($conn, $logDesc, 'Main_tracker', $username);
    }

    public static function sendPaidInvoiceEmail(mysqli $conn, array $input, array $files = []): array
    {
        if (!RoleGuard::hasRole(RoleGuard::INVOICE_MANAGERS)) {
            throw new \RuntimeException('You do not have permission to send paid invoice emails.', 403);
        }
        $trackerId = (int)($input['tracker_id'] ?? $input['id'] ?? 0);
        if ($trackerId <= 0) {
            throw new \InvalidArgumentException('Tracker ID is required.');
        }

        $row = Connection::fetchOne(
            $conn,
            'SELECT * FROM mgp_maintracker WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$trackerId]
        );
        if (!$row) {
            throw new \RuntimeException('Processed invoice record not found.', 404);
        }

        $payStatus = InvoiceSyncService::canonicalizePaidAlias(trim((string)($row['payment_status'] ?? '')));
        $invNo = trim((string)($row['inv_no'] ?? ''));
        $isPaid = InvoiceSyncService::isTrackerPaidStatus($payStatus)
            || self::isLinkedErpInvoicePaid($conn, (int)($row['erp_invoice_id'] ?? 0), $invNo, false);
        if (!$isPaid) {
            throw new \InvalidArgumentException('Only paid/processed invoices can send a paid invoice notification email.');
        }

        $toList = self::parseValidatedEmailList((string)($input['to_email'] ?? ''), 'recipient email');
        if (empty($toList)) {
            throw new \InvalidArgumentException('Please enter at least one valid recipient email address.');
        }
        $ccList = self::parseValidatedEmailList((string)($input['cc_emails'] ?? ''), 'CC email');
        if ((count($toList) + count($ccList)) > 25) {
            throw new \InvalidArgumentException('Too many email recipients (maximum 25 total).');
        }

        $uploadedAttachments = self::collectValidatedEmailAttachments($files['attachments'] ?? null);

        $attachInvoicePdf = in_array(
            strtolower(trim((string)($input['attach_invoice_pdf'] ?? ''))),
            ['1', 'true', 'yes', 'on'],
            true
        );

        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';

        $accountName = trim((string)($row['account_name'] ?? '')) ?: 'Customer';
        $amtFloat = (float)str_replace([',', '$', ' '], '', (string)($row['total_amount'] ?? '0'));
        $amtStr = '$' . number_format($amtFloat, 2);
        $dateStr = trim((string)($row['date'] ?? date('Y-m-d')));

        $invoiceAttachment = null;
        if ($attachInvoicePdf) {
            $invoiceAttachment = self::resolveTrackerInvoicePdfAttachment($conn, $row, $company, $amtStr);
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

        $defaultSubject = 'Payment Confirmation: ' . ($invNo !== '' ? "Invoice #{$invNo} Paid" : 'Invoice Paid') . " — {$companyName}";
        $rawSubject = trim((string)($input['subject'] ?? ''));
        $cleanSubject = str_replace(["\r", "\n"], ' ', mb_substr($rawSubject !== '' ? $rawSubject : $defaultSubject, 0, 200));

        $defaultBody = "Hello {$accountName},\n\n"
            . 'This is to notify you that '
            . ($invNo !== '' ? "your Invoice #{$invNo}" : 'your invoice')
            . " in the amount of {$amtStr}"
            . ($payStatus !== '' ? " ({$payStatus})" : '')
            . ($dateStr !== '' ? " dated {$dateStr}" : '')
            . " has been marked as paid.\n\n"
            . "Thank you for your business!\n\n"
            . "Best regards,\n{$companyName}";
        $rawMessage = trim((string)($input['message'] ?? ''));
        $bodyText = $rawMessage !== '' ? $rawMessage : $defaultBody;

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
            $mail->Timeout    = 25;
            $mail->CharSet    = 'UTF-8';
            $mail->setFrom((string)$emailCfg['username'], $companyName);

            foreach ($toList as $toAddr) {
                $mail->addAddress($toAddr);
            }
            foreach ($ccList as $ccAddr) {
                $mail->addCC($ccAddr);
            }

            $mail->isHTML(true);
            $mail->Subject = $cleanSubject;
            $mail->Body    = nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));
            $mail->AltBody = $bodyText;

            $attachedNames = [];
            if ($invoiceAttachment !== null && !empty($invoiceAttachment['binary'])) {
                $mail->addStringAttachment(
                    (string)$invoiceAttachment['binary'],
                    (string)$invoiceAttachment['filename'],
                    'base64',
                    'application/pdf'
                );
                $attachedNames[] = (string)$invoiceAttachment['filename'];
            }
            foreach ($uploadedAttachments as $att) {
                $mail->addAttachment($att['tmp_name'], $att['name'], 'base64', $att['mime']);
                $attachedNames[] = $att['name'];
            }

            $mail->send();
        } catch (\Throwable $e) {
            error_log('TrackerMutationService::sendPaidInvoiceEmail failed: ' . $e->getMessage());
            throw new \RuntimeException('Failed to send paid invoice email.');
        }

        $actorDisplay = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
        $actorUser = (string)($_SESSION['username'] ?? '');
        $toSummary = implode(', ', $toList);
        $attachSummary = !empty($attachedNames) ? (' [Attachments: ' . implode(', ', $attachedNames) . ']') : '';
        $logDesc = "{$actorDisplay} SENT PAID INVOICE EMAIL for " . strtoupper($accountName)
            . ($invNo !== '' ? " (INV# {$invNo})" : '')
            . " to {$toSummary}{$attachSummary}";
        self::writeMainTrackerLogs($conn, $trackerId, $logDesc, $actorUser);

        return [
            'success' => true,
            'message' => 'Paid invoice notification email sent to ' . $toSummary . '.',
            'data'    => [
                'sent_to'     => $toSummary,
                'cc'          => implode(', ', $ccList),
                'attachments' => $attachedNames,
            ],
        ];
    }

    /**
     * @return string[]
     */
    private static function parseValidatedEmailList(string $raw, string $fieldLabel): array
    {
        $clean = trim($raw);
        if ($clean === '') {
            return [];
        }
        $parts = preg_split('/[,;\s]+/', $clean) ?: [];
        $valid = [];
        $seen = [];
        foreach ($parts as $part) {
            $addr = normalize_email($part);
            if ($addr === '') {
                continue;
            }
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException("Invalid {$fieldLabel} address: {$part}");
            }
            if (!isset($seen[$addr])) {
                $seen[$addr] = true;
                $valid[] = $addr;
            }
        }
        return $valid;
    }

    /**
     * @return array<int, array{tmp_name: string, name: string, mime: string, size: int}>
     */
    private static function collectValidatedEmailAttachments($fileInput): array
    {
        if (!is_array($fileInput) || !isset($fileInput['name'])) {
            return [];
        }

        $entries = [];
        if (is_array($fileInput['name'])) {
            $count = count($fileInput['name']);
            for ($i = 0; $i < $count; $i++) {
                $err = (int)($fileInput['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $entries[] = [
                    'name'     => (string)($fileInput['name'][$i] ?? ''),
                    'type'     => (string)($fileInput['type'][$i] ?? ''),
                    'tmp_name' => (string)($fileInput['tmp_name'][$i] ?? ''),
                    'error'    => $err,
                    'size'     => (int)($fileInput['size'][$i] ?? 0),
                ];
            }
        } else {
            $err = (int)($fileInput['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_NO_FILE) {
                $entries[] = [
                    'name'     => (string)($fileInput['name'] ?? ''),
                    'type'     => (string)($fileInput['type'] ?? ''),
                    'tmp_name' => (string)($fileInput['tmp_name'] ?? ''),
                    'error'    => $err,
                    'size'     => (int)($fileInput['size'] ?? 0),
                ];
            }
        }

        if (empty($entries)) {
            return [];
        }
        if (count($entries) > 10) {
            throw new \InvalidArgumentException('You can attach at most 10 files per email.');
        }

        $maxPerFile = 10 * 1024 * 1024;
        $maxTotal = 20 * 1024 * 1024;
        $totalBytes = 0;
        $validated = [];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        $officeMimes = [
            'doc'  => ['application/msword', 'application/x-ole-storage', 'application/octet-stream'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
            'xls'  => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/octet-stream'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        ];
        $textMimes = ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'];

        foreach ($entries as $file) {
            if ($file['error'] !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException('One of the attached files failed to upload. Please try again.');
            }
            if ($file['tmp_name'] === '' || !is_uploaded_file($file['tmp_name'])) {
                throw new \InvalidArgumentException('Invalid uploaded attachment.');
            }

            $baseName = basename(str_replace('\\', '/', $file['name']));
            $safeName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $baseName) ?: 'attachment';
            $size = (int)$file['size'];
            if ($size <= 0 || $size > $maxPerFile) {
                throw new \InvalidArgumentException("Attachment \"{$safeName}\" must be between 1 byte and 10 MB.");
            }
            $totalBytes += $size;
            if ($totalBytes > $maxTotal) {
                throw new \InvalidArgumentException('Total attachment size exceeds the 20 MB limit.');
            }

            $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
            $detectedMime = strtolower(trim(explode(';', (string)$finfo->file($file['tmp_name']))[0]));

            if ($ext === 'pdf') {
                $check = mdash_validate_pdf_upload($file, $maxPerFile);
                if (empty($check['ok'])) {
                    throw new \InvalidArgumentException($check['error'] ?? "Invalid PDF attachment: {$safeName}");
                }
                $mime = 'application/pdf';
            } elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                $check = mdash_validate_image_upload($file, $maxPerFile);
                if (empty($check['ok'])) {
                    throw new \InvalidArgumentException($check['error'] ?? "Invalid image attachment: {$safeName}");
                }
                $mime = (string)$check['mime'];
            } elseif (in_array($ext, ['txt', 'csv'], true)) {
                if (!in_array($detectedMime, $textMimes, true)) {
                    throw new \InvalidArgumentException("Attachment \"{$safeName}\" is not a valid {$ext} file.");
                }
                $mime = $ext === 'csv' ? 'text/csv' : 'text/plain';
            } elseif (isset($officeMimes[$ext])) {
                if (!in_array($detectedMime, $officeMimes[$ext], true)) {
                    throw new \InvalidArgumentException("Attachment \"{$safeName}\" has an unsupported file format.");
                }
                $fh = @fopen($file['tmp_name'], 'rb');
                $head = $fh ? (string)fread($fh, 4) : '';
                if ($fh) {
                    fclose($fh);
                }
                $isZip = ($head === "PK\x03\x04");
                $isOle = ($head === "\xD0\xCF\x11\xE0");
                if (in_array($ext, ['docx', 'xlsx'], true) && !$isZip) {
                    throw new \InvalidArgumentException("Attachment \"{$safeName}\" is not a valid Office Open XML document.");
                }
                if (in_array($ext, ['doc', 'xls'], true) && !$isOle) {
                    throw new \InvalidArgumentException("Attachment \"{$safeName}\" is not a valid Office document.");
                }
                $mimeMap = [
                    'doc'  => 'application/msword',
                    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'xls'  => 'application/vnd.ms-excel',
                    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ];
                $mime = $mimeMap[$ext];
            } else {
                throw new \InvalidArgumentException(
                    "Unsupported file type for \"{$safeName}\". Allowed: PDF, JPG, PNG, GIF, WEBP, CSV, TXT, DOC, DOCX, XLS, XLSX."
                );
            }

            $validated[] = [
                'tmp_name' => $file['tmp_name'],
                'name'     => $safeName,
                'mime'     => $mime,
                'size'     => $size,
            ];
        }

        return $validated;
    }

    private static function resolveTrackerInvoicePdfAttachment(mysqli $conn, array $row, array $company, string $amtStr): ?array
    {
        $invNo = trim((string)($row['inv_no'] ?? ''));
        $custId = (int)($row['customerID'] ?? 0);
        $isAgent = (RoleGuard::currentRole() === 'EMPLOYEE');

        $erpInvId = (int)($row['erp_invoice_id'] ?? 0);
        if ($erpInvId <= 0 && $invNo !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            $normKey = ErpService::normalizeInvoiceNoKey($invNo);
            if ($normKey !== '') {
                $mInv = $custId > 0
                    ? Connection::fetchOne(
                        $conn,
                        "SELECT erp_invoice_id, status, COALESCE(is_verified, 1) AS is_verified
                         FROM erp_invoices
                         WHERE customer_id = ? AND REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?
                         ORDER BY erp_invoice_id DESC LIMIT 1",
                        'is',
                        [$custId, $normKey]
                    )
                    : Connection::fetchOne(
                        $conn,
                        "SELECT erp_invoice_id, status, COALESCE(is_verified, 1) AS is_verified
                         FROM erp_invoices
                         WHERE REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?
                         ORDER BY erp_invoice_id DESC LIMIT 1",
                        's',
                        [$normKey]
                    );
                if ($mInv) {
                    $canUse = !$isAgent || ((int)$mInv['is_verified'] === 1 && strcasecmp((string)$mInv['status'], 'Draft') !== 0);
                    if ($canUse) {
                        $erpInvId = (int)$mInv['erp_invoice_id'];
                    }
                }
            }
        }

        if ($erpInvId > 0) {
            try {
                return ErpService::generateDocumentPdf($conn, 'inv', $erpInvId, $isAgent);
            } catch (\Throwable $e) {
                error_log('Tracker paid email ERP PDF fallback: ' . $e->getMessage());
            }
        }

        if ($invNo !== '' && Connection::tableExists($conn, 'invoice')) {
            $legInv = Connection::fetchOne(
                $conn,
                "SELECT invoice_file FROM invoice WHERE (is_deleted = 0 OR is_deleted IS NULL) AND invoice_file != '' AND UPPER(TRIM(invoice_no)) = ? ORDER BY invoice_id DESC LIMIT 1",
                's',
                [strtoupper($invNo)]
            );
            if ($legInv && !empty($legInv['invoice_file'])) {
                $safeFile = mdash_resolve_storage_file('invoices', (string)$legInv['invoice_file'], ['uploads/invoices', 'uploads', 'invoices']);
                if ($safeFile !== null && is_file($safeFile)) {
                    return [
                        'filename' => basename($safeFile),
                        'binary'   => (string)file_get_contents($safeFile),
                    ];
                }
            }
        }

        $safeInvFile = preg_replace('/[^A-Za-z0-9_-]/', '_', $invNo !== '' ? $invNo : (string)($row['mgptracker_id'] ?? 'Invoice'));
        $fallbackBinary = PdfGeneratorService::buildSimpleDocumentPdf(
            'PAID INVOICE CONFIRMATION' . ($invNo !== '' ? ' #' . $invNo : ''),
            [
                'Account: ' . (string)($row['account_name'] ?? 'Customer'),
                'Invoice Date: ' . (string)($row['date'] ?? date('Y-m-d')),
                'Payment Status: ' . (string)($row['payment_status'] ?? 'PAID'),
            ],
            ['Invoice #', 'Amount Paid', 'Status'],
            [[$invNo !== '' ? $invNo : 'N/A', $amtStr, (string)($row['payment_status'] ?? 'PAID')]],
            ['Total Paid: ' . $amtStr],
            $company
        );

        return [
            'filename' => "Invoice_{$safeInvFile}_Paid.pdf",
            'binary'   => $fallbackBinary,
        ];
    }
}
