<?php
require_once dirname(__DIR__, 3) . '/backend/bootstrap/app.php';
$_GET['action'] = $_GET['action'] ?? 'dashboard';
\Mdash\Controllers\RoleAccessController::handle('receivable');
