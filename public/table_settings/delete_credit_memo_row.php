<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

// H5 Fix: Correct role check (previously impossible `!= 'ACCOUNTING' || != 'EMPLOYEE'`)
require_role(\Mdash\Access\RoleGuard::CREDIT_MEMO_DELETERS);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$creditmemo_id = isset($_POST['creditmemo_id']) ? (int)$_POST['creditmemo_id'] : 0;
if ($creditmemo_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid Credit Memo ID.']);
    exit;
}

try {
    $stmt = $conn->prepare("SELECT creditfile, IRfile, credit_no, pharmacy_name FROM credit_memo WHERE creditmemo_id = ? LIMIT 1");
    $stmt->bind_param('i', $creditmemo_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Credit Memo record not found.']);
        $conn->close();
        exit;
    }

    if (\Mdash\Database\Connection::tableExists($conn, 'erp_credit_memo_applications')) {
        $chkStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM erp_credit_memo_applications WHERE creditmemo_id = ? AND is_reversed = 0");
        if ($chkStmt) {
            $chkStmt->bind_param('i', $creditmemo_id);
            $chkStmt->execute();
            $chkRow = $chkStmt->get_result()->fetch_assoc();
            $chkStmt->close();
            if ((int)($chkRow['cnt'] ?? 0) > 0) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Cannot delete a Credit Memo with active invoice applications. Reverse the application first.']);
                $conn->close();
                exit;
            }
        }
    }

    $deleteStmt = $conn->prepare("DELETE FROM credit_memo WHERE creditmemo_id = ?");
    $deleteStmt->bind_param('i', $creditmemo_id);

    if ($deleteStmt->execute()) {
        $deleteStmt->close();

        // Safely unlink stored files using basename + realpath containment
        if (!empty($row['creditfile'])) {
            $cmPath = mdash_resolve_safe_path(mdash_storage_path('credit_memos'), (string)$row['creditfile']);
            if ($cmPath !== null) {
                @unlink($cmPath);
            }
        }
        if (!empty($row['IRfile'])) {
            $irPath = mdash_resolve_safe_path(mdash_storage_path('incident_reports'), (string)$row['IRfile']);
            if ($irPath !== null) {
                @unlink($irPath);
            }
        }

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $actorUser = (string)($_SESSION['username'] ?? '');
        $logDesc = "{$actor} deleted Credit Memo #{$row['credit_no']} (ID {$creditmemo_id}, {$row['pharmacy_name']}).";
        $logStmt = @$conn->prepare("INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)");
        if ($logStmt) {
            $logStmt->bind_param('ss', $logDesc, $actorUser);
            $logStmt->execute();
            $logStmt->close();
        }

        echo json_encode(['success' => true, 'message' => 'Credit Memo record deleted successfully!']);
    } else {
        $deleteStmt->close();
        error_log('delete_credit_memo_row execute error: ' . $conn->error);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to delete the record from the database.']);
    }
} catch (Exception $e) {
    error_log('Error deleting credit memo: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'A server error occurred.']);
}

$conn->close();
