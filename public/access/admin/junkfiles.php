<?php
require_once (is_file(dirname(__DIR__, 2) . '/backend/bootstrap/app.php') ? dirname(__DIR__, 2) . '/backend/bootstrap/app.php' : dirname(__DIR__, 3) . '/backend/bootstrap/app.php');
$_GET['action'] = $_GET['action'] ?? 'junk_files';
\Mdash\Controllers\RoleAccessController::handle('admin');
