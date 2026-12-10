<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
error_reporting(0);
ini_set('display_errors', 0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

require_role(['ADMIN']);
header('Content-Type: application/json');

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$result = @$conn->query("SELECT emp_id, emp_name, emp_user, email, emp_type, photo, is_blocked FROM user ORDER BY emp_id ASC");
if (!$result) {
    // Fallback if is_blocked is not yet present in a local test DB
    $result = $conn->query("SELECT emp_id, emp_name, emp_user, email, emp_type, photo FROM user ORDER BY emp_id ASC");
}

if (!$result) {
    error_log('server_fetch_user query error: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['data' => [], 'error' => 'Failed to load users']);
    exit;
}

$data = [];
while ($row = $result->fetch_assoc()) {
    $empPhoto = !empty($row['photo']) ? basename((string)$row['photo']) : 'default.png';
    $photoPath = MDASH_PUBLIC_ROOT . '/img/userspic/' . $empPhoto;
    if (!is_file($photoPath)) {
        $empPhoto = 'default.png';
    }

    $blockedBadge = (isset($row['is_blocked']) && (int)$row['is_blocked'] === 1)
        ? ' <span class="badge bg-danger ms-2" style="font-size:10px;">Blocked</span>'
        : '';

    $photoWithName = '
        <div class="d-flex align-items-center user-click"
             data-id="' . (int)$row['emp_id'] . '"
             style="cursor:pointer;">
            <img src="/img/userspic/' . htmlspecialchars(rawurlencode($empPhoto), ENT_QUOTES, 'UTF-8') . '"
                 alt="Photo"
                 class="rounded-circle me-2"
                 style="width:35px; height:35px; object-fit:cover; border:1px solid #ccc;">
            <span>' . htmlspecialchars((string)$row['emp_name'], ENT_QUOTES, 'UTF-8') . $blockedBadge . '</span>
        </div>
    ';

    $data[] = [
        (int)$row['emp_id'],
        $photoWithName,
        htmlspecialchars((string)$row['emp_user'], ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)$row['email'], ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)$row['emp_type'], ENT_QUOTES, 'UTF-8'),
        '••••••••'
    ];
}

echo json_encode(['data' => $data]);
$conn->close();
