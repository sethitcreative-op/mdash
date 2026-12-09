<?php
require_once dirname(__DIR__, 3) . '/backend/bootstrap/app.php';
$_GET['action'] = $_GET['action'] ?? 'open_invoices';
\Mdash\Controllers\RoleAccessController::handle('admin');
