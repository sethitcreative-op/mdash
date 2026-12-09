<?php
require_once dirname(__DIR__, 3) . '/backend/bootstrap/app.php';
$_GET['action'] = 'send_reply';
\Mdash\Controllers\RoleAccessController::handle('admin');
