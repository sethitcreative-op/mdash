<?php
require_once dirname(__DIR__, 3) . '/backend/bootstrap/app.php';
$_GET['action'] = 'update_ticket';
\Mdash\Controllers\RoleAccessController::handle('acc');
