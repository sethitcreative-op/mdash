<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tracker_id = filter_input(INPUT_POST, 'tracker_id', FILTER_VALIDATE_INT);
    
    if (!$tracker_id) {
        echo json_encode(['success' => false, 'message' => 'Invalid tracker ID']);
        exit;
    }
    
    $debugLog = [];
    
    try {
        $conn->begin_transaction();
        $debugLog[] = "=== Transaction started ===";
        
        // =========================================================
        // STEP 1: GET TRACKER DATA
        // =========================================================
        $checkStmt = $conn->prepare("
            SELECT mgptracker_id, customerID, account_name, inv_no, date, 
                   payment_status, uploaded_by, notes 
            FROM mgp_maintracker 
            WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL)
        ");
        $checkStmt->bind_param("i", $tracker_id);
        $checkStmt->execute();
        $result = $checkStmt->get_result();
        
        if ($result->num_rows === 0) {
            echo json_encode(['success' => false, 'message' => 'Tracker entry not found', 'debug' => $debugLog]);
            $checkStmt->close();
            exit;
        }
        
        $trackerData = $result->fetch_assoc();
        $checkStmt->close();

        $isPaidTracker = \Mdash\Services\InvoiceSyncService::isTrackerPaidStatus((string)($trackerData['payment_status'] ?? ''));
        $linkedErpPaid = false;
        if (\Mdash\Database\Connection::tableExists($conn, 'erp_invoices')) {
            $hasMainTrackerCol = \Mdash\Database\Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id');
            if ($hasMainTrackerCol) {
                $erpCheck = \Mdash\Database\Connection::fetchOne(
                    $conn,
                    'SELECT status FROM erp_invoices WHERE main_tracker_id = ? LIMIT 1',
                    'i',
                    [$tracker_id]
                );
                $linkedErpPaid = ($erpCheck && strcasecmp((string)($erpCheck['status'] ?? ''), 'Paid') === 0);
            }
            if (!$linkedErpPaid && trim((string)($trackerData['inv_no'] ?? '')) !== '') {
                $normInvDel = \Mdash\Services\ErpService::normalizeInvoiceNoKey((string)$trackerData['inv_no']);
                if ($normInvDel !== '') {
                    $erpCheck2 = \Mdash\Database\Connection::fetchOne(
                        $conn,
                        "SELECT status FROM erp_invoices WHERE REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ? LIMIT 1",
                        's',
                        [$normInvDel]
                    );
                    $linkedErpPaid = ($erpCheck2 && strcasecmp((string)($erpCheck2['status'] ?? ''), 'Paid') === 0);
                }
            }
        }
        if (($isPaidTracker || $linkedErpPaid) && !\Mdash\Access\RoleGuard::canVerifyInvoicePayment()) {
            $conn->rollback();
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Only Accounting and Admin can delete a Paid invoice entry.'
            ]);
            exit;
        }
        
        // Normalize tracker data for EXACT matching
        $t_customerID = $trackerData['customerID'];
        $t_inv_no     = trim($trackerData['inv_no']);
        $t_date       = $trackerData['date']; // Y-m-d
        $t_status     = trim(strtoupper($trackerData['payment_status'] ?? ''));
        $t_assigned   = trim(strtoupper($trackerData['uploaded_by'] ?? ''));
        $t_notes      = trim($trackerData['notes'] ?? '');
        
        $debugLog[] = "TRACKER DATA:";
        $debugLog[] = "  CustomerID: {$t_customerID}";
        $debugLog[] = "  Invoice: {$t_inv_no}";
        $debugLog[] = "  Date: {$t_date}";
        $debugLog[] = "  Status: '{$t_status}'";
        $debugLog[] = "  Assigned: '{$t_assigned}'";
        $debugLog[] = "  Notes: '" . ($t_notes ?: 'EMPTY') . "'";
        
        // =========================================================
        // STEP 2: SOFT DELETE TRACKER
        // =========================================================
        $deleteStmt = $conn->prepare("UPDATE mgp_maintracker SET is_deleted = 1 WHERE mgptracker_id = ?");
        $deleteStmt->bind_param("i", $tracker_id);
        $deleteStmt->execute();
        $debugLog[] = "\n✅ Tracker deleted: {$deleteStmt->affected_rows} row(s)";
        $deleteStmt->close();

        if (\Mdash\Database\Connection::tableExists($conn, 'erp_invoices') && \Mdash\Database\Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')) {
            $linkedErp = \Mdash\Database\Connection::fetchOne(
                $conn,
                'SELECT erp_invoice_id, source_so_id, amount_paid, credit_applied FROM erp_invoices WHERE main_tracker_id = ? LIMIT 1',
                'i',
                [$tracker_id]
            );
            if ($linkedErp) {
                $eid = (int)$linkedErp['erp_invoice_id'];
                $hasSo = !empty($linkedErp['source_so_id']);
                $hasPaid = ((float)($linkedErp['amount_paid'] ?? 0) > 0.004) || ((float)($linkedErp['credit_applied'] ?? 0) > 0.004);
                $hasItems = \Mdash\Database\Connection::tableExists($conn, 'erp_invoice_items')
                    && (bool)\Mdash\Database\Connection::fetchOne($conn, 'SELECT 1 FROM erp_invoice_items WHERE erp_invoice_id = ? LIMIT 1', 'i', [$eid]);
                if (!$hasSo && !$hasPaid && !$hasItems) {
                    \Mdash\Database\Connection::execute($conn, 'DELETE FROM erp_invoices WHERE erp_invoice_id = ?', 'i', [$eid]);
                } else {
                    \Mdash\Database\Connection::execute($conn, 'UPDATE erp_invoices SET main_tracker_id = NULL WHERE erp_invoice_id = ?', 'i', [$eid]);
                }
            }
        }
        
        // =========================================================
        // STEP 3: FIND MATCHING INVOICES (EXACT MATCH REQUIRED)
        // =========================================================
        $debugLog[] = "\n=== Finding invoices with EXACT match ===";
        
        $invStmt = $conn->prepare("
            SELECT invoice_id, invoice_no, status, assigned_to, date_uploaded, Notes 
            FROM invoice 
            WHERE customerID = ? AND invoice_no = ? AND (is_deleted = 0 OR is_deleted IS NULL)
        ");
        $invStmt->bind_param("is", $t_customerID, $t_inv_no);
        $invStmt->execute();
        $invoices = $invStmt->get_result();
        
        $debugLog[] = "Found {$invoices->num_rows} invoice(s) with matching customerID + invoice_no";
        
        $deletedCount = 0;
        $skippedCount = 0;
        
        while ($inv = $invoices->fetch_assoc()) {
            $inv_id = $inv['invoice_id'];
            
            // Normalize invoice data
            $i_status   = trim(strtoupper($inv['status'] ?? ''));
            $i_assigned = trim(strtoupper($inv['assigned_to'] ?? ''));
            $i_notes    = trim($inv['Notes'] ?? '');
            $i_date     = date('Y-m-d', strtotime($inv['date_uploaded']));
            
            $debugLog[] = "\n  Invoice ID {$inv_id}:";
            $debugLog[] = "    Date: {$i_date}";
            $debugLog[] = "    Status: '{$i_status}'";
            $debugLog[] = "    Assigned: '{$i_assigned}'";
            $debugLog[] = "    Notes: '" . ($i_notes ?: 'EMPTY') . "'";
            
            // STRICT EXACT COMPARISON
            $mismatches = [];
            if ($t_date !== $i_date) $mismatches[] = "Date ('{$t_date}' != '{$i_date}')";
            if ($t_status !== $i_status) $mismatches[] = "Status ('{$t_status}' != '{$i_status}')";
            if ($t_assigned !== $i_assigned) $mismatches[] = "Assigned ('{$t_assigned}' != '{$i_assigned}')";
            if ($t_notes !== $i_notes) $mismatches[] = "Notes";
            
            if (empty($mismatches)) {
                // ✅ EXACT MATCH - Delete this invoice
                $delInv = $conn->prepare("UPDATE invoice SET is_deleted = 1 WHERE invoice_id = ?");
                $delInv->bind_param("i", $inv_id);
                
                if ($delInv->execute() && $delInv->affected_rows > 0) {
                    $deletedCount++;
                    $debugLog[] = "    ✅ DELETED (exact match)";
                } else {
                    $debugLog[] = "    ⚠️ Delete failed";
                }
                $delInv->close();
            } else {
                // ❌ NOT AN EXACT MATCH - Skip
                $skippedCount++;
                $debugLog[] = "    ❌ SKIPPED - Mismatches: " . implode(', ', $mismatches);
            }
        }
        $invStmt->close();
        
        // =========================================================
        // COMMIT
        // =========================================================
        $conn->commit();
        $debugLog[] = "\n=== Transaction committed ===";
        $debugLog[] = "Deleted invoices: {$deletedCount}";
        $debugLog[] = "Skipped invoices: {$skippedCount}";
        
        // Log
        error_log("Tracker {$tracker_id} deleted by {$_SESSION['username']} | Invoices deleted: {$deletedCount}, skipped: {$skippedCount}");
        
        // Response
        $message = 'Tracker entry deleted successfully';
        if ($deletedCount > 0) {
            $message .= " (Also deleted {$deletedCount} matching invoice(s))";
        }
        if ($skippedCount > 0) {
            $message .= " ({$skippedCount} invoice(s) skipped - data mismatch)";
        }
        
        echo json_encode([
            'success' => true, 
            'message' => $message,
            'debug' => $debugLog
        ]);
        
    } catch (Exception $e) {
        if (isset($conn)) {
            $conn->rollback();
            $debugLog[] = "❌ Transaction rolled back";
        }
        $debugLog[] = "ERROR: " . $e->getMessage();
        
        echo json_encode([
            'success' => false, 
            'message' => 'Error: ' . $e->getMessage(),
            'debug' => $debugLog
        ]);
    }
    
    if (isset($conn)) {
        $conn->close();
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
}
?>