<?php
require_once dirname(__DIR__, 3) . '/backend/bootstrap/app.php';
\Mdash\Access\AuthGuard::requireAuth(true);
\Mdash\Access\RoleGuard::requireRole(['EMPLOYEE', 'ADMIN'], true);
\Mdash\Services\CustomerService::exportCsv(\Mdash\Database\Connection::getConnection(), 'Customers_Export_');
