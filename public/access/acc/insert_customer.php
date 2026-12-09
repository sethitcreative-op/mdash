<?php
require_once dirname(__DIR__, 3) . '/backend/bootstrap/app.php';
$_GET['action'] = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' ? 'insert_customer' : 'customer_table';
\Mdash\Controllers\RoleAccessController::handle('acc');
