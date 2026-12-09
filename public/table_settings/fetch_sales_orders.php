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

$memberId = intval($_POST['memberId'] ?? 0);

if ($memberId === 0) {
    echo '<div class="alert alert-warning">No customer selected.</div>';
    exit;
}

try {
    // Fetch sales orders
    $stmt = $conn->prepare("
        SELECT 
            sales_order,
            order_no,
            order_file,
            total_amount,
            sales_date,
            assigned_to,
            notes,
            tracking_number,
            date_uploaded
        FROM sales_order 
        WHERE customerID = ? and is_deleted = 0
        ORDER BY date_uploaded DESC
    ");
    
    $stmt->bind_param('i', $memberId);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        echo '<p class="text-muted">No sales orders uploaded yet.</p>';
    } else {
        echo '<table class="table table-bordered table-hover align-middle">';
        echo '<thead class="table-light">';
        echo '<tr>';
        echo '<th>Order No.</th>';
        echo '<th>File</th>';
        echo '<th>Total Amount</th>';
        echo '<th>Sales Date</th>';
        echo '<th>Assigned To</th>';
        echo '<th>Notes</th>';
        echo '<th>Tracking Number</th>';
        echo '<th>Date Uploaded</th>';
        echo '</tr>';
        echo '</thead>';
        echo '<tbody>';
        
        while ($row = $result->fetch_assoc()) {
            $fileName = basename((string)$row['order_file']);
            $fileUrl = '/table_settings/download_sales_order.php?id=' . (int)$row['sales_order'] . '&inline=1';
            
            // Format other data
            $orderId = htmlspecialchars($row['sales_order']);
            $orderNo = htmlspecialchars($row['order_no']);
            $totalAmount = $row['total_amount'] ? '$' . number_format($row['total_amount'], 2) : 'N/A';
            $salesDate = $row['sales_date'] ? date('m/d/Y', strtotime($row['sales_date'])) : 'N/A';
            $assignedTo = htmlspecialchars($row['assigned_to'] ?? 'N/A');
            $notes = htmlspecialchars($row['notes'] ?? 'N/A');
            $trackingNumber = htmlspecialchars($row['tracking_number'] ?? ' ');
            $dateUploaded = $row['date_uploaded'] ? date('M d, Y', strtotime($row['date_uploaded'])) : 'N/A';

            // Determine Icon based on extension
            $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $iconClass = 'bi-file-earmark'; // Default
            if ($ext === 'pdf') {
                $iconClass = 'bi-file-earmark-pdf text-danger';
            } elseif (in_array($ext, ['jpg', 'jpeg', 'png'])) {
                $iconClass = 'bi-file-earmark-image text-primary';
            }

            // Output the row
            echo '<tr class="sales-order-row" data-order-id="' . $orderId . '" data-order-file="' . htmlspecialchars($fileName) . '">';
            echo '<td><strong>' . $orderNo . '</strong></td>';
            
            // FILE COLUMN
            echo '<td>';
            if (!empty($fileName)) {
                echo '<a href="' . $fileUrl . '" target="_blank" class="text-decoration-none text-primary">';
                echo '<i class="bi ' . $iconClass . '"></i> ' . htmlspecialchars($fileName);
                echo '</a>';
            } else {
                echo '<span class="text-muted">No File</span>';
            }
            echo '</td>';
            
            echo '<td>' . $totalAmount . '</td>';
            echo '<td>' . $salesDate . '</td>';
            echo '<td>' . $assignedTo . '</td>';
            echo '<td>' . $notes . '</td>';
            echo '<td>' . $trackingNumber . '</td>';
            echo '<td>' . $dateUploaded . '</td>';
            echo '</tr>';
        }
        
        echo '</tbody>';
        echo '</table>';
        
        echo '<div class="mt-3 text-muted small">
                <i class="bi bi-info-circle me-1"></i>
                Click the file name to view the document in a new tab.
              </div>';
    }
    
    $stmt->close();
    
} catch (Exception $e) {
    error_log('Error fetching sales orders: ' . $e->getMessage());
    echo '<div class="alert alert-danger">Failed to load sales orders. Please try again.</div>';
}

$conn->close();
?>