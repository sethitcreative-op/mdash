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

// Check if connection was successful
if (!$conn || $conn->connect_error) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database connection failed'
    ]);
    exit;
}

// Accept alphanumeric invoice numbers like CINV-10802
$invoiceId = trim($_POST['invoice_id'] ?? '');

if ($invoiceId === '' || strlen($invoiceId) > 50) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid invoice ID provided'
    ]);
    exit;
}

// Keep only safe invoice number characters
$invoiceId = preg_replace('/[^A-Za-z0-9\-_]/', '', $invoiceId);

if ($invoiceId === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid invoice ID provided'
    ]);
    exit;
}

try {
    $conn->begin_transaction();

    /*
        Get invoice details.
        IMPORTANT:
        Do not filter by status here.
        Status can be empty, NULL, PAID, PENDING, etc.
    */
    $selectStmt = $conn->prepare("
        SELECT 
            invoice_no,
            invoice_file,
            customerID,
            status
        FROM invoice 
        WHERE invoice_no = ?
        LIMIT 1
    ");

    if (!$selectStmt) {
        throw new Exception("Failed to prepare invoice select statement: " . $conn->error);
    }

    $selectStmt->bind_param("s", $invoiceId);

    if (!$selectStmt->execute()) {
        throw new Exception("Failed to execute invoice select statement: " . $selectStmt->error);
    }

    $result = $selectStmt->get_result();
    $invoiceData = $result->fetch_assoc();
    $selectStmt->close();

    if (!$invoiceData) {
        throw new Exception("Invoice not found in invoice table");
    }

    $isInvPaid = \Mdash\Services\InvoiceSyncService::isTrackerPaidStatus((string)($invoiceData['status'] ?? ''));
    if (!$isInvPaid && \Mdash\Database\Connection::tableExists($conn, 'erp_invoices')) {
        $erpInvCheck = \Mdash\Database\Connection::fetchOne(
            $conn,
            "SELECT status FROM erp_invoices WHERE REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(?))), ' ', '') LIMIT 1",
            's',
            [$invoiceId]
        );
        if ($erpInvCheck && strcasecmp((string)($erpInvCheck['status'] ?? ''), 'Paid') === 0) {
            $isInvPaid = true;
        }
    }
    if ($isInvPaid && !\Mdash\Access\RoleGuard::canVerifyInvoicePayment()) {
        $conn->rollback();
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Only Accounting and Admin can delete a Paid invoice.'
        ]);
        exit;
    }

    /*
        Check related tracker row.
        IMPORTANT:
        Do not match payment_status/status here.
        Empty status should still allow delete.
    */
    $trackerData = null;

    $trackerCheckStmt = $conn->prepare("
        SELECT 
            account_name,
            inv_no,
            customerID
        FROM mgp_maintracker 
        WHERE inv_no = ?
        LIMIT 1
    ");

    if ($trackerCheckStmt) {
        $trackerCheckStmt->bind_param("s", $invoiceId);

        if ($trackerCheckStmt->execute()) {
            $trackerResult = $trackerCheckStmt->get_result();
            $trackerData = $trackerResult->fetch_assoc();
        }

        $trackerCheckStmt->close();
    } else {
        error_log("delete_invoice tracker check prepare failed: " . $conn->error);
    }

    /*
        Delete from invoice table.
        This deletes by invoice number only, not by status.
    */
    $deleteStmt = $conn->prepare("
        DELETE FROM invoice 
        WHERE invoice_no = ?
    ");

    if (!$deleteStmt) {
        throw new Exception("Failed to prepare invoice delete statement: " . $conn->error);
    }

    $deleteStmt->bind_param("s", $invoiceId);

    if (!$deleteStmt->execute()) {
        throw new Exception("Failed to execute invoice delete statement: " . $deleteStmt->error);
    }

    $affectedRows = $deleteStmt->affected_rows;
    $deleteStmt->close();

    if ($affectedRows <= 0) {
        throw new Exception("No invoice was deleted - invoice may not exist");
    }

    /*
        Delete from main tracker.
        IMPORTANT:
        Delete by inv_no only.
        Do not include payment_status/status in the WHERE clause.
    */
    $trackerDeleted = false;
    $trackerDeletedRows = 0;

    $deleteTrackerStmt = $conn->prepare("
        DELETE FROM mgp_maintracker 
        WHERE inv_no = ?
    ");

    if ($deleteTrackerStmt) {
        $deleteTrackerStmt->bind_param("s", $invoiceId);

        if ($deleteTrackerStmt->execute()) {
            $trackerDeletedRows = $deleteTrackerStmt->affected_rows;
            $trackerDeleted = $trackerDeletedRows > 0;
        }

        $deleteTrackerStmt->close();
    } else {
        error_log("delete_invoice tracker delete prepare failed: " . $conn->error);
    }

    $conn->commit();

    /*
        Try to delete the physical file.
        Do not fail the database delete if the file is missing.
    */
    $deletedFile = false;
    $fileName = basename($invoiceData['invoice_file'] ?? '');
    $filePath = mdash_storage_path('invoices') . DIRECTORY_SEPARATOR . $fileName;

    if ($fileName !== '' && file_exists($filePath)) {
        if (unlink($filePath)) {
            $deletedFile = true;
        } else {
            error_log("Warning: Could not delete invoice file: " . $filePath);
        }
    }

    /*
        Log the deletion.
    */
    $actor = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User';

    $logDescription = sprintf(
        "%s deleted invoice %s. Invoice rows deleted: %d. Tracker rows deleted: %d. File: %s.",
        $actor,
        $invoiceId,
        $affectedRows,
        $trackerDeletedRows,
        $fileName !== '' ? $fileName : 'Unknown'
    );

    $logStmt = $conn->prepare("
        INSERT INTO log_entries 
            (date, description) 
        VALUES 
            (NOW(), ?)
    ");

    if ($logStmt) {
        $logStmt->bind_param("s", $logDescription);
        $logStmt->execute();
        $logStmt->close();
    } else {
        error_log("delete_invoice log prepare failed: " . $conn->error);
    }

    $response = [
        'success' => true,
        'message' => 'Invoice deleted successfully',
        'deleted_id' => $invoiceId,
        'invoice_rows_deleted' => $affectedRows,
        'deleted_from_tracker' => $trackerDeleted,
        'tracker_rows_deleted' => $trackerDeletedRows,
        'file_deleted' => $deletedFile
    ];

    if ($trackerDeleted) {
        $response['tracker_info'] = [
            'account_name' => $trackerData['account_name'] ?? 'Unknown',
            'message' => 'Also removed related entry from Main Tracker'
        ];
    }

    echo json_encode($response);
    exit;

} catch (Exception $e) {
    if (isset($conn)) {
        $conn->rollback();
    }

    error_log("Error deleting invoice ID {$invoiceId}: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Failed to delete invoice: ' . $e->getMessage()
    ]);
    exit;

} finally {
    if (isset($conn)) {
        $conn->close();
    }
}
?>