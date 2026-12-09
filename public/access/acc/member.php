<?php
require_once (is_file(dirname(__DIR__, 2) . '/backend/bootstrap/app.php') ? dirname(__DIR__, 2) . '/backend/bootstrap/app.php' : dirname(__DIR__, 3) . '/backend/bootstrap/app.php');
$_GET['action'] = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' ? 'delete_member' : 'members';
\Mdash\Controllers\RoleAccessController::handle('acc');
