<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? ($method === 'POST' ? 'mark_read' : 'list'))));

if ($action === 'mark_read' || $method === 'POST') {
    \Mdash\Controllers\NotificationController::markRead();
} else {
    \Mdash\Controllers\NotificationController::list();
}
