<?php
require_once __DIR__ . '/../config.php';
require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';

header('Content-Type: application/json');

$customerId = (int)($_GET['customer_id'] ?? 0);

if ($customerId <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid customer ID']);
    exit;
}

try {
    $conn = getDbConnection();

    $stmt = $conn->prepare("
        SELECT 
            pt.date,
            pt.inv_number,
            pt.processed_amount,
            pt.status
        FROM process_tracker pt
        WHERE pt.customer_id = ?
        ORDER BY pt.date DESC, pt.proc_trackerid DESC
        LIMIT 50
    ");

    $stmt->bind_param('i', $customerId);
    $stmt->execute();
    $result = $stmt->get_result();

    $history = [];
    while ($row = $result->fetch_assoc()) {
        $history[] = [
            'date' => $row['date'] ?? null,
            'inv_number' => $row['inv_number'] ?? null,
            'processed_amount' => (float)($row['processed_amount'] ?? 0),
            'status' => $row['status'] ?? 'PENDING',
        ];
    }

    $stmt->close();
    $conn->close();

    echo json_encode(['success' => true, 'history' => $history]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error fetching charge history']);
}
