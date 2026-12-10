<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

header('Content-Type: application/json; charset=utf-8');

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$draw = isset($_REQUEST['draw']) ? (int)$_REQUEST['draw'] : 1;
$start = max(0, (int)($_REQUEST['start'] ?? 0));
$length = (int)($_REQUEST['length'] ?? 10);

$tableCheck = @$conn->query("SHOW TABLES LIKE 'ticket'");
if (!$tableCheck || $tableCheck->num_rows === 0) {
    echo json_encode([
        'draw'            => $draw,
        'recordsTotal'    => 0,
        'recordsFiltered' => 0,
        'data'            => [],
    ]);
    $conn->close();
    exit;
}

$total = 0;
if ($cntRes = @$conn->query("SELECT COUNT(*) AS cnt FROM ticket")) {
    $cntRow = $cntRes->fetch_assoc();
    $total = (int)($cntRow['cnt'] ?? 0);
    $cntRes->free();
}

$rows = [];
$sql = "SELECT ticket_id, ticket_note, ticket_status, ticket_stamp FROM ticket ORDER BY ticket_id DESC";
if ($length > 0) {
    $sql .= " LIMIT ?, ?";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param('ii', $start, $length);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $rows[] = [
                'ticket_id'     => (int)$r['ticket_id'],
                'ticket_note'   => htmlspecialchars((string)($r['ticket_note'] ?? ''), ENT_QUOTES, 'UTF-8'),
                'ticket_status' => htmlspecialchars((string)($r['ticket_status'] ?? ''), ENT_QUOTES, 'UTF-8'),
                'ticket_stamp'  => htmlspecialchars((string)($r['ticket_stamp'] ?? ''), ENT_QUOTES, 'UTF-8'),
            ];
        }
        $stmt->close();
    }
} else {
    if ($res = @$conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = [
                'ticket_id'     => (int)$r['ticket_id'],
                'ticket_note'   => htmlspecialchars((string)($r['ticket_note'] ?? ''), ENT_QUOTES, 'UTF-8'),
                'ticket_status' => htmlspecialchars((string)($r['ticket_status'] ?? ''), ENT_QUOTES, 'UTF-8'),
                'ticket_stamp'  => htmlspecialchars((string)($r['ticket_stamp'] ?? ''), ENT_QUOTES, 'UTF-8'),
            ];
        }
        $res->free();
    }
}

echo json_encode([
    'draw'            => $draw,
    'recordsTotal'    => $total,
    'recordsFiltered' => $total,
    'data'            => $rows,
]);
$conn->close();
