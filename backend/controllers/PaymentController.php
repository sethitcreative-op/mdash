<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\PaymentService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Payments Controller (/api/payments.php & /table_settings/check_password.php)
 */
class PaymentController extends BaseController
{
    public static function handle(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);

        $q = (string)($_GET['q'] ?? '');
        $status = (string)($_GET['status'] ?? 'All');
        $mop = (string)($_GET['mop'] ?? 'All');
        $page = (int)($_GET['page'] ?? 1);
        $limit = (int)($_GET['limit'] ?? 25);

        try {
            $conn = Connection::getConnection();
            $data = PaymentService::listPayments($conn, $q, $status, $mop, $page, $limit);
            self::jsonSuccess($data);
        } catch (\Throwable $e) {
            error_log('PaymentController error: ' . $e->getMessage());
            self::jsonError('Unable to load payment records.', 500);
        }
    }

    public static function handleReveal(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);
        self::requirePost();
        verify_csrf_token();

        $input = self::readJsonOrPost();
        $payId = (int)($input['pay_id'] ?? 0);
        $password = (string)($input['password'] ?? '');

        if ($payId <= 0 || $password === '') {
            self::jsonError('Payment ID and password are required.', 400);
        }

        try {
            $conn = Connection::getConnection();
            $res = PaymentService::revealPayment($conn, $payId, $password);
            $code = (int)($res['code'] ?? 200);
            unset($res['code']);
            self::jsonRaw($res, $code);
        } catch (\Throwable $e) {
            error_log('PaymentController::handleReveal error: ' . $e->getMessage());
            self::jsonError('Unable to verify vault password.', 500);
        }
    }
}
