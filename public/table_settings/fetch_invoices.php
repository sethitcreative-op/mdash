<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}
include(MDASH_BACKEND_ROOT . '/database/connect.php');

// 1. GET USER ROLE
$userDepartment = $_SESSION['user_type'] ?? '';
$isAccounting = in_array(strtoupper($userDepartment), ['ACCOUNTING', 'ADMIN'], true);

$memberId = $_POST['memberId'] ?? '';
if (!$memberId) {
    echo '<div class="alert alert-warning">No customer selected.</div>';
    exit;
}

$sql = "SELECT invoice_no, customerID, status, assigned_to, Notes, invoice_file, date_uploaded
        FROM invoice 
        WHERE customerID = ? and is_deleted = 0
        ORDER BY date_uploaded DESC";
$stmt = $conn->prepare($sql);
$stmt->bind_param('i', $memberId);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo '<p class="text-muted text-center py-4">No invoices uploaded yet.</p>';
    exit;
}

echo '<table class="table table-bordered table-hover align-middle">
        <thead class="table-light">
          <tr>
            <th>Invoice #</th>
            <th>File</th>
            <th>Payment Status</th>
            <th>Assigned To</th>
            <th>Notes</th>
            <th>Date Uploaded</th>
          </tr>
        </thead>
        <tbody>';

while ($row = $result->fetch_assoc()) {
    $fileName = basename((string)$row['invoice_file']);
    $fileUrl = '/table_settings/download_invoice.php?file=' . rawurlencode($fileName) . '&inline=1';
    $invoiceId = htmlspecialchars((string)$row['invoice_no'], ENT_QUOTES, 'UTF-8');
    $invoiceFile = htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8');
    $currentStatus = $row['status']; // Keep raw for comparison
    
    // Determine Badge Color
    $badgeClass = 'secondary';
    switch($currentStatus) {
        case 'PAID': 
        case 'website paid': 
        case 'paylink paid': 
            $badgeClass = 'success'; break;
            
        case 'PENDING':
        case 'TO PROCESS': 
        case 'website order': 
        case 'paylink': 
            $badgeClass = 'warning'; break;
            
        case 'DECLINE':
        case 'PAST DUE': 
            $badgeClass = 'danger'; break;
            
        case 'WEBSITE': 
            $badgeClass = 'info'; break;
    }

    // 2. LOGIC: Dropdown for ACCOUNTING, Badge for everyone else
    $statusDisplay = '';

    if ($isAccounting) {
        // Updated Options List
        $statusOptions = [
            'N/A', 'PAID', 'DECLINE', 'PENDING', 'TO PROCESS', 
            'PAST DUE', 'WEBSITE', 'WEBSITE ORDER', 'WEBSITE PAID', 
            'PAYLINK', 'PAYLINK PAID', 'OTHER'
        ];
        
        $statusDisplay = '<select class="form-select form-select-sm invoice-status-select border-'.$badgeClass.'" 
                                  data-invoice-id="' . $invoiceId . '" 
                                  style="min-width: 140px; font-weight:500;">';
        
        foreach ($statusOptions as $option) {
            $selected = ($currentStatus === $option) ? 'selected' : '';
            $statusDisplay .= '<option value="' . $option . '" ' . $selected . '>' . $option . '</option>';
        }
        $statusDisplay .= '</select>';
    } else {
        $statusDisplay = '<span class="badge bg-' . $badgeClass . ' rounded-pill" style="font-size: 0.85rem;">' . htmlspecialchars($currentStatus) . '</span>';
    }
    
    echo '<tr class="invoice-row" data-invoice-id="' . $invoiceId . '" data-invoice-file="' . $invoiceFile . '">
            <td class="fw-bold">' . htmlspecialchars($row['invoice_no']) . '</td>
            <td>
                <a href="' . $fileUrl . '" target="_blank" class="text-decoration-none text-primary">
                    <i class="bi bi-file-earmark-pdf"></i> ' . htmlspecialchars($fileName) . '
                </a>
            </td>
            <td>' . $statusDisplay . '</td>
            <td>' . htmlspecialchars($row['assigned_to']) . '</td>
            <td><small>' . htmlspecialchars($row['Notes']) . '</small></td>
            <td>' . date('M d, Y', strtotime($row['date_uploaded'])) . '</td>
          </tr>';
}

echo '</tbody></table>';

echo '<div class="mt-3 text-muted small">
        <i class="bi bi-info-circle me-1"></i>
        Right-click on any invoice row for additional options. ';

if ($isAccounting) {
    echo 'Select a new status from the dropdown to update records instantly.';
}

echo '</div>';

$stmt->close();
$conn->close();
?>