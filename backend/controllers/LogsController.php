<?php

namespace Mdash\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/services/LogsService.php';

/**
 * Pure-PHP System & Audit Logs Controller (/api/logs)
 * Also serves legacy /table_settings/get_log_entries.php shim requests.
 */
class LogsController extends BaseController
{
    public static function handle(): void
    {
        $action = strtolower(trim((string)($_REQUEST['action'] ?? 'fetch')));
        $isExport = ($action === 'export_csv');
        $draw = isset($_REQUEST['draw']) ? intval($_REQUEST['draw']) : 0;

        AuthGuard::requireAuth(!$isExport);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, !$isExport);

        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            verify_csrf_token();
        }

        $response = [
            'draw'            => $draw,
            'recordsTotal'    => 0,
            'recordsFiltered' => 0,
            'data'            => [],
            'error'           => '',
            'source'          => 'activity',
            'summary'         => [
                'total'    => 0,
                'security' => 0,
                'changes'  => 0,
                'failed'   => 0,
                'counts'   => [
                    'all'      => 0,
                    'security' => 0,
                    'create'   => 0,
                    'update'   => 0,
                    'delete'   => 0,
                    'failed'   => 0,
                ],
            ],
        ];

        $userRole = systemLogsNormalizeRole(RoleGuard::currentRole());
        if (!systemLogsIsRoleAllowed($userRole)) {
            if ($isExport) {
                http_response_code(403);
                exit('Access denied.');
            }
            $response['error'] = 'Access denied.';
            self::jsonRaw($response, 403);
        }

        $requestedSource = systemLogsNormalizeSource($_REQUEST['source'] ?? 'activity');
        if (!systemLogsCanViewSource($requestedSource, $userRole)) {
            if ($isExport) {
                http_response_code(403);
                exit('Access denied for requested log source.');
            }
            $response['source'] = $requestedSource;
            $response['error'] = 'You do not have permission to view this audit log source.';
            self::jsonRaw($response, 403);
        }

        try {
            $conn = Connection::getConnection();

            $columns = ['date', 'category', 'description'];
            $orderColIndex = isset($_REQUEST['order'][0]['column']) ? intval($_REQUEST['order'][0]['column']) : 0;
            $orderColumn = ($orderColIndex === 0) ? 'date' : ($columns[$orderColIndex] ?? 'date');
            if (!in_array($orderColumn, ['log_id', 'date', 'description'], true)) {
                $orderColumn = 'date';
            }
            $orderDir = (isset($_REQUEST['order'][0]['dir']) && strtoupper((string)$_REQUEST['order'][0]['dir']) === 'ASC')
                ? 'ASC'
                : 'DESC';

            $searchValue = '';
            if (isset($_REQUEST['search']['value'])) {
                $searchValue = (string)$_REQUEST['search']['value'];
            } elseif (isset($_REQUEST['q'])) {
                $searchValue = (string)$_REQUEST['q'];
            }

            $params = [
                'source'       => $requestedSource,
                'category'     => $_REQUEST['category'] ?? '',
                'start_date'   => $_REQUEST['start_date'] ?? '',
                'end_date'     => $_REQUEST['end_date'] ?? '',
                'search'       => $searchValue,
                'order_column' => $orderColumn,
                'order_dir'    => $orderDir,
                'start'        => isset($_REQUEST['start']) ? intval($_REQUEST['start']) : 0,
                'length'       => isset($_REQUEST['length']) ? intval($_REQUEST['length']) : 25,
                'is_export'    => $isExport,
            ];

            $result = systemLogsFetch($conn, $params, $userRole);

            if ($isExport) {
                $csvData = systemLogsBuildCsvExport($requestedSource, $result['rows']);
                $safeSource = preg_replace('/[^a-z0-9_]/i', '_', $requestedSource);
                $dateTag = (new DateTimeImmutable('now', new DateTimeZone(SYSTEM_LOGS_DISPLAY_TZ)))->format('Y-m-d_His');
                $filename = "mdash_logs_{$safeSource}_{$dateTag}.csv";

                while (ob_get_level() > 0) {
                    @ob_end_clean();
                }
                header('Content-Type: text/csv; charset=UTF-8');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: private, no-cache, no-store, must-revalidate');
                header('Pragma: no-cache');
                header('Expires: 0');

                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $csvData['headers']);
                foreach ($csvData['rows'] as $csvRow) {
                    fputcsv($out, $csvRow);
                }
                fclose($out);
                exit;
            }

            $response['source'] = $requestedSource;
            $response['recordsTotal'] = $result['recordsTotal'];
            $response['recordsFiltered'] = $result['recordsFiltered'];
            $response['data'] = $result['rows'];
            $response['summary'] = $result['summary'];

            self::jsonRaw($response, 200);
        } catch (\Throwable $e) {
            error_log('LogsController error: ' . $e->getMessage());
            if ($isExport) {
                http_response_code(500);
                exit('Unable to export logs right now.');
            }
            $response['error'] = 'Unable to load system logs. Please try again.';
            self::jsonRaw($response, 500);
        }
    }
}
