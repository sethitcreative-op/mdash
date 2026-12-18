<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ACCOUNTING', 'ADMIN']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

// 2. Get POST data
// We accept 'invoice_no' which could be the ID (123) OR the String (CINV-123)
$input_id = isset($_POST['invoice_no']) ? trim($_POST['invoice_no']) : '';
$new_status = isset($_POST['status']) ? trim($_POST['status']) : '';

// 3. Validation
if (empty($input_id)) {
    echo json_encode(['success' => false, 'message' => 'Invoice identifier is required']);
    exit;
}

if (empty($new_status)) {
    echo json_encode(['success' => false, 'message' => 'Status is required']);
    exit;
}

try {
    $conn->begin_transaction();

    // ---------------------------------------------------------
    // STEP 1: FIND THE RECORD & GET EXACT DETAILS
    // We check if the input matches the 'invoice_id' OR 'invoice_no'
    // This ensures we get the correct String for the Tracker table
    // ---------------------------------------------------------
    $find_stmt = $conn->prepare("
        SELECT i.invoice_no, i.customerID, i.status as old_status, c.customer_name 
        FROM invoice i 
        LEFT JOIN customer c ON i.customerID = c.customer_id 
        WHERE i.invoice_no = ? OR i.invoice_id = ?
    ");
    
    // Bind as string and int to cover both cases
    $find_stmt->bind_param("si", $input_id, $input_id);
    $find_stmt->execute();
    $result = $find_stmt->get_result();
    $data = $result->fetch_assoc();
    $find_stmt->close();

    if (!$data) {
        throw new Exception("Invoice record not found for: " . $input_id);
    }

    // These are the "Source of Truth" values from the DB
    $real_invoice_no = $data['invoice_no']; // e.g., "CINV-1005"
    $customer_id = $data['customerID'];
    $old_status = $data['old_status'];
    $customer_name = $data['customer_name'] ?? 'Unknown Customer';

    // ---------------------------------------------------------
    // STEP 2: UPDATE INVOICE TABLE
    // ---------------------------------------------------------
    $stmt1 = $conn->prepare("UPDATE invoice SET status = ? WHERE invoice_no = ?");
    $stmt1->bind_param("ss", $new_status, $real_invoice_no);
    
    if (!$stmt1->execute()) {
        throw new Exception("Failed to update Invoice Table: " . $stmt1->error);
    }
    $stmt1->close();

    // ---------------------------------------------------------
    // STEP 3: UPDATE MGP_MAINTRACKER TABLE
    // We use the $real_invoice_no string we found in Step 1
    // ---------------------------------------------------------
    $stmt2 = $conn->prepare("
        UPDATE mgp_maintracker 
        SET payment_status = ? 
        WHERE inv_no = ? AND customerID = ?
    ");
    $stmt2->bind_param("ssi", $new_status, $real_invoice_no, $customer_id);
    $stmt2->execute();
    $tracker_affected = $stmt2->affected_rows;
    $stmt2->close();

    // ---------------------------------------------------------
    // STEP 3B: SYNC ONEUP ERP INVOICE STATUS
    // ---------------------------------------------------------
    try {
        \Mdash\Services\ErpService::syncInvoiceStatusFromTracker($conn, $real_invoice_no, $new_status, (int)$customer_id);
    } catch (\Throwable $e) {
        error_log('update_invoice_status ERP sync skipped: ' . $e->getMessage());
    }

    // ---------------------------------------------------------
    // STEP 4: LOGGING
    // ---------------------------------------------------------
    $full_name = $_SESSION['full_name'] ?? 'Unknown User';
    $log_desc = "$full_name updated Invoice #$real_invoice_no ($customer_name) from '$old_status' to '$new_status'. Tracker updated: " . ($tracker_affected > 0 ? "Yes" : "No");

    $log_stmt = $conn->prepare("INSERT INTO log_entries (date, description) VALUES (NOW(), ?)");
    $log_stmt->bind_param("s", $log_desc);
    $log_stmt->execute();
    $log_stmt->close();

    // Commit
    $conn->commit();

    echo json_encode([
        'success' => true, 
        'message' => 'Status updated in both Invoice and Tracker tables.',
        'new_status' => $new_status,
        'tracker_updated' => $tracker_affected > 0
    ]);

} catch (Exception $e) {
    $conn->rollback();
    error_log("Update Status Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}

$conn->close();
?>