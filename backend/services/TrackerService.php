<?php

    namespace Mdash\Services;

    use Mdash\Database\Connection;
    use mysqli;

    require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

    /**
     * Pure-PHP Trackers & Order Logs Service
     * Serves main_tracker (all/open/processed), process_tracker, legacy sales_orders, and transactions.
     */
    class TrackerService
    {
        public static function fetchMainTracker(
            mysqli $conn,
            string $mode = 'all',
            string $q = '',
            string $startDate = '',
            string $endDate = '',
            int $page = 1,
            int $limit = 25,
            int $locateId = 0,
            string $locateInv = ''
        ): array {
            $page = max(1, $page);
            $limit = max(1, min(200, $limit));
            $offset = ($page - 1) * $limit;

            try {
                ErpService::syncMissingInvoicesToTracker($conn);
            } catch (\Throwable $e) {
                error_log('TrackerService::fetchMainTracker ERP sync skipped: ' . $e->getMessage());
            }

            $where = ['(m.is_deleted = 0 OR m.is_deleted IS NULL)'];
            $types = '';
            $params = [];

            if ($mode === 'open') {
                $where[] = "UPPER(TRIM(COALESCE(m.payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'DECLINE', 'CANCELLED')";
            } elseif ($mode === 'processed') {
                $where[] = "UPPER(TRIM(COALESCE(m.payment_status, ''))) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID')";
            }

            if (trim($q) !== '') {
                $like = '%' . trim($q) . '%';
                $hasTracking = Connection::columnExists($conn, 'mgp_maintracker', 'tracking_number');
                if ($hasTracking) {
                    $where[] = '(m.account_name LIKE ? OR m.inv_no LIKE ? OR m.payment_status LIKE ? OR m.delivery_status LIKE ? OR m.tracking_number LIKE ? OR m.notes LIKE ?)';
                    array_push($params, $like, $like, $like, $like, $like, $like);
                    $types .= 'ssssss';
                } else {
                    $where[] = '(m.account_name LIKE ? OR m.inv_no LIKE ? OR m.payment_status LIKE ? OR m.delivery_status LIKE ? OR m.notes LIKE ?)';
                    array_push($params, $like, $like, $like, $like, $like);
                    $types .= 'sssss';
                }
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
                $where[] = 'DATE(m.date) >= ?';
                $params[] = $startDate;
                $types .= 's';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
                $where[] = 'DATE(m.date) <= ?';
                $params[] = $endDate;
                $types .= 's';
            }

            $whereSql = 'WHERE ' . implode(' AND ', $where);
            $countRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS total FROM mgp_maintracker m {$whereSql}", $types, $params);

            $locatedId = 0;
            $normLocateInv = ErpService::normalizeInvoiceNoKey($locateInv);
            if ($locateId > 0 || $normLocateInv !== '') {
                $idRows = Connection::fetchAll(
                    $conn,
                    "SELECT m.mgptracker_id, m.inv_no
                    FROM mgp_maintracker m
                    {$whereSql}
                    ORDER BY m.date DESC, m.mgptracker_id DESC",
                    $types,
                    $params
                );
                foreach ($idRows as $idx => $ir) {
                    $rid = (int)($ir['mgptracker_id'] ?? 0);
                    $rinv = ErpService::normalizeInvoiceNoKey((string)($ir['inv_no'] ?? ''));
                    if (($locateId > 0 && $rid === $locateId) || ($normLocateInv !== '' && $rinv === $normLocateInv)) {
                        $locatedId = $rid;
                        $page = intdiv((int)$idx, $limit) + 1;
                        $offset = ($page - 1) * $limit;
                        break;
                    }
                }
            }

            $rows = Connection::fetchAll(
                $conn,
                "SELECT m.*, COALESCE(u.emp_name, m.uploaded_by) AS uploaded_by_name
                FROM mgp_maintracker m
                LEFT JOIN user u ON m.uploaded_by COLLATE utf8mb4_unicode_ci = u.emp_user COLLATE utf8mb4_unicode_ci
                {$whereSql}
                ORDER BY m.date DESC, m.mgptracker_id DESC
                LIMIT ?, ?",
                $types . 'ii',
                array_merge($params, [$offset, $limit])
            );

            self::attachTrackerInvoiceUrls($conn, $rows);
            self::attachTrackerCustomerEmails($conn, $rows);
            foreach ($rows as &$r) {
                if (isset($r['payment_status'])) {
                    $r['payment_status'] = InvoiceSyncService::canonicalizePaidAlias((string)$r['payment_status']);
                }
            }
            unset($r);

            return [
                'rows'          => $rows,
                'total'         => (int)($countRow['total'] ?? 0),
                'resolved_page' => $page,
                'located_id'    => $locatedId,
            ];
        }

        /**
         * Resolve view/download invoice PDF URLs and OneUp ERP links for tracker rows.
         */
        private static function attachTrackerInvoiceUrls(mysqli $conn, array &$rows): void
        {
            if (empty($rows)) {
                return;
            }

            $hasLegacyTable = Connection::tableExists($conn, 'invoice');
            $hasErpTable = Connection::tableExists($conn, 'erp_invoices');
            if (!$hasLegacyTable && !$hasErpTable) {
                return;
            }

            $normKey = static function ($invNo): string {
                return ErpService::normalizeInvoiceNoKey((string)$invNo);
            };

            $candidates = [];
            $erpIds = [];
            foreach ($rows as $r) {
                $eid = (int)($r['erp_invoice_id'] ?? 0);
                if ($eid > 0) {
                    $erpIds[$eid] = true;
                }
                $raw = trim((string)($r['inv_no'] ?? ''));
                $norm = $normKey($raw);
                if ($raw !== '') {
                    $candidates[$raw] = true;
                }
                if ($norm !== '') {
                    $candidates[$norm] = true;
                    $candidates['#' . $norm] = true;
                }
            }

            $byCustAndNo = [];
            $byNo = [];
            if ($hasLegacyTable && !empty($candidates)) {
                $list = array_keys($candidates);
                $placeholders = implode(', ', array_fill(0, count($list), '?'));
                $types = str_repeat('s', count($list));
                $invRows = Connection::fetchAll(
                    $conn,
                    "SELECT invoice_id, customerID, invoice_no, invoice_file
                    FROM invoice
                    WHERE is_deleted = 0 AND invoice_file IS NOT NULL AND TRIM(invoice_file) != '' AND invoice_no IN ({$placeholders})
                    ORDER BY invoice_id DESC",
                    $types,
                    $list
                );

                foreach ($invRows as $ir) {
                    $k = $normKey($ir['invoice_no'] ?? '');
                    if ($k === '') {
                        continue;
                    }
                    $ck = (int)($ir['customerID'] ?? 0) . '|' . $k;
                    if (!isset($byCustAndNo[$ck])) {
                        $byCustAndNo[$ck] = (int)$ir['invoice_id'];
                    }
                    if (!isset($byNo[$k])) {
                        $byNo[$k] = (int)$ir['invoice_id'];
                    }
                }
            }

            $erpById = [];
            $erpByCustAndNo = [];
            $erpByNo = [];
            if ($hasErpTable && (!empty($erpIds) || !empty($candidates))) {
                $hasIsVerified = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
                $verifiedSel = $hasIsVerified ? 'is_verified' : '1 AS is_verified';
                $whereParts = [];
                $erpTypes = '';
                $erpParams = [];

                if (!empty($erpIds)) {
                    $idList = array_keys($erpIds);
                    $whereParts[] = 'erp_invoice_id IN (' . implode(', ', array_fill(0, count($idList), '?')) . ')';
                    $erpTypes .= str_repeat('i', count($idList));
                    $erpParams = array_merge($erpParams, $idList);
                }
                if (!empty($candidates)) {
                    $noList = array_keys($candidates);
                    $whereParts[] = 'invoice_no IN (' . implode(', ', array_fill(0, count($noList), '?')) . ')';
                    $erpTypes .= str_repeat('s', count($noList));
                    $erpParams = array_merge($erpParams, $noList);
                }

                $hasErpItemsTable = Connection::tableExists($conn, 'erp_invoice_items');
                $hasItemsCol = $hasErpItemsTable
                    ? 'EXISTS(SELECT 1 FROM erp_invoice_items ii WHERE ii.erp_invoice_id = erp_invoices.erp_invoice_id) AS has_erp_items'
                    : '0 AS has_erp_items';

                $erpRows = Connection::fetchAll(
                    $conn,
                    "SELECT erp_invoice_id, invoice_no, customer_id, source_so_id, source_so_code, status, {$verifiedSel}, {$hasItemsCol}
                    FROM erp_invoices
                    WHERE " . implode(' OR ', $whereParts) . '
                    ORDER BY erp_invoice_id DESC',
                    $erpTypes,
                    $erpParams
                );

                foreach ($erpRows as $er) {
                    $eid = (int)$er['erp_invoice_id'];
                    $erpById[$eid] = $er;
                    $k = $normKey($er['invoice_no'] ?? '');
                    if ($k === '') {
                        continue;
                    }
                    $ck = (int)($er['customer_id'] ?? 0) . '|' . $k;
                    if (!isset($erpByCustAndNo[$ck])) {
                        $erpByCustAndNo[$ck] = $er;
                    }
                    if (!isset($erpByNo[$k])) {
                        $erpByNo[$k] = $er;
                    }
                }
            }

            $isAgent = (strtoupper(trim((string)($_SESSION['user_type'] ?? ''))) === 'EMPLOYEE');

            foreach ($rows as &$r) {
                $rowCustId = (int)($r['customerID'] ?? 0);
                $k = $normKey($r['inv_no'] ?? '');
                $ck = $rowCustId . '|' . $k;
                $legacyInvId = $byCustAndNo[$ck] ?? ($byNo[$k] ?? 0);

                $rowErpId = (int)($r['erp_invoice_id'] ?? 0);
                $erpMatch = ($rowErpId > 0 ? ($erpById[$rowErpId] ?? null) : null)
                    ?? ($rowCustId > 0 ? ($erpByCustAndNo[$ck] ?? null) : null)
                    ?? (($k !== '' && isset($erpByNo[$k]) && ($rowCustId === 0 || (int)($erpByNo[$k]['customer_id'] ?? 0) === $rowCustId)) ? $erpByNo[$k] : null);

                if ($erpMatch && $isAgent) {
                    $isVerified = (int)($erpMatch['is_verified'] ?? 1) === 1;
                    $isDraft = strtolower(trim((string)($erpMatch['status'] ?? ''))) === 'draft';
                    if (!$isVerified || $isDraft) {
                        $erpMatch = null;
                    }
                }

                $resolvedErpId = $erpMatch ? (int)$erpMatch['erp_invoice_id'] : 0;
                $r['erp_invoice_id'] = $resolvedErpId;
                $r['erp_invoice_no'] = $erpMatch ? (string)($erpMatch['invoice_no'] ?? '') : '';
                $r['erp_source_so_id'] = ($erpMatch && !empty($erpMatch['source_so_id'])) ? (int)$erpMatch['source_so_id'] : 0;
                $r['erp_source_so_code'] = $erpMatch ? (string)($erpMatch['source_so_code'] ?? '') : '';
                $r['erp_invoice_status'] = $erpMatch ? (string)($erpMatch['status'] ?? '') : '';
                $r['erp_invoice_url'] = $resolvedErpId > 0 ? ('/erp?view=edit_invoice&invoice_id=' . $resolvedErpId) : '';

                $hasErpPdfBody = $erpMatch && (!empty($erpMatch['source_so_id']) || !empty($erpMatch['has_erp_items']));
                if ($resolvedErpId > 0 && ($hasErpPdfBody || $legacyInvId <= 0)) {
                    $r['invoice_view_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $resolvedErpId;
                    $r['invoice_download_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $resolvedErpId . '&download=1';
                } elseif ($legacyInvId > 0) {
                    $base = '/table_settings/download_invoice.php?invoice_id=' . $legacyInvId;
                    $r['invoice_view_url'] = $base . '&inline=1';
                    $r['invoice_download_url'] = $base;
                } else {
                    $r['invoice_view_url'] = '';
                    $r['invoice_download_url'] = '';
                }
            }
            unset($r);
        }

        /**
         * Resolve customer email addresses for paginated main tracker rows.
         */
        private static function attachTrackerCustomerEmails(mysqli $conn, array &$rows): void
        {
            if (empty($rows) || !Connection::tableExists($conn, 'customer')) {
                return;
            }

            $custIds = [];
            $accountNames = [];
            $invNos = [];
            foreach ($rows as $r) {
                $cid = (int)($r['customerID'] ?? 0);
                if ($cid > 0) {
                    $custIds[$cid] = true;
                }
                $acct = strtoupper(trim((string)($r['account_name'] ?? '')));
                if ($acct !== '') {
                    $accountNames[$acct] = true;
                }
                $inv = strtoupper(trim((string)($r['inv_no'] ?? '')));
                if ($inv !== '') {
                    $invNos[$inv] = true;
                }
            }

            $emailById = [];
            $emailByName = [];

            if (!empty($custIds)) {
                $ids = array_keys($custIds);
                $ph = implode(', ', array_fill(0, count($ids), '?'));
                $custRows = Connection::fetchAll(
                    $conn,
                    "SELECT customer_id, customer_name, customer_email FROM customer WHERE customer_id IN ({$ph})",
                    str_repeat('i', count($ids)),
                    $ids
                );
                foreach ($custRows as $cr) {
                    $em = trim((string)($cr['customer_email'] ?? ''));
                    if ($em !== '') {
                        $emailById[(int)$cr['customer_id']] = $em;
                        $nameKey = strtoupper(trim((string)($cr['customer_name'] ?? '')));
                        if ($nameKey !== '' && !isset($emailByName[$nameKey])) {
                            $emailByName[$nameKey] = $em;
                        }
                    }
                }
            }

            $missingNames = [];
            foreach (array_keys($accountNames) as $nameKey) {
                if (!isset($emailByName[$nameKey])) {
                    $missingNames[] = $nameKey;
                }
            }
            if (!empty($missingNames)) {
                $ph = implode(', ', array_fill(0, count($missingNames), '?'));
                $namedRows = Connection::fetchAll(
                    $conn,
                    "SELECT customer_id, customer_name, customer_email
                    FROM customer
                    WHERE (is_deleted = 0 OR is_deleted IS NULL)
                    AND UPPER(TRIM(customer_name)) IN ({$ph})",
                    str_repeat('s', count($missingNames)),
                    $missingNames
                );
                foreach ($namedRows as $nr) {
                    $em = trim((string)($nr['customer_email'] ?? ''));
                    $nameKey = strtoupper(trim((string)($nr['customer_name'] ?? '')));
                    if ($em !== '' && $nameKey !== '' && !isset($emailByName[$nameKey])) {
                        $emailByName[$nameKey] = $em;
                    }
                }
            }

            $ptEmailByInv = [];
            if (!empty($invNos) && Connection::tableExists($conn, 'process_tracker')) {
                $invList = array_keys($invNos);
                $ph = implode(', ', array_fill(0, count($invList), '?'));
                $ptRows = Connection::fetchAll(
                    $conn,
                    "SELECT inv_number, email
                    FROM process_tracker
                    WHERE email IS NOT NULL AND TRIM(email) != ''
                    AND UPPER(TRIM(inv_number)) IN ({$ph})
                    ORDER BY proc_trackerid DESC",
                    str_repeat('s', count($invList)),
                    $invList
                );
                foreach ($ptRows as $pr) {
                    $ik = strtoupper(trim((string)($pr['inv_number'] ?? '')));
                    $em = trim((string)($pr['email'] ?? ''));
                    if ($ik !== '' && $em !== '' && !isset($ptEmailByInv[$ik])) {
                        $ptEmailByInv[$ik] = $em;
                    }
                }
            }

            foreach ($rows as &$r) {
                $cid = (int)($r['customerID'] ?? 0);
                $acct = strtoupper(trim((string)($r['account_name'] ?? '')));
                $inv = strtoupper(trim((string)($r['inv_no'] ?? '')));
                $r['customer_email'] = $emailById[$cid]
                    ?? $emailByName[$acct]
                    ?? $ptEmailByInv[$inv]
                    ?? '';
            }
            unset($r);
        }

        public static function fetchProcessTracker(
            mysqli $conn,
            string $filterStatus = 'all',
            string $q = '',
            string $startDate = '',
            string $endDate = '',
            int $page = 1,
            int $limit = 25,
            int $locateId = 0,
            string $locateInv = ''
        ): array {
            $page = max(1, $page);
            $limit = max(1, min(200, $limit));
            $offset = ($page - 1) * $limit;

            try {
                ErpService::syncMissingInvoicesToTracker($conn);
            } catch (\Throwable $e) {
                error_log('TrackerService::fetchMainTracker ERP sync skipped: ' . $e->getMessage());
            }

            $where = ['1=1'];
            $types = '';
            $params = [];

            if ($filterStatus === 'pending') {
                $where[] = "(status IS NULL OR TRIM(status) = '' OR UPPER(TRIM(status)) IN ('PENDING', 'UNPAID', 'TO PROCESS'))";
            } elseif ($filterStatus === 'paid') {
                $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'COMPLETED', 'WEBSITE', 'PAYLINK', 'SENT')";
            } elseif ($filterStatus === 'declined') {
                $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('DECLINED', 'DECLINE')";
            } elseif ($filterStatus === 'processed') {
                $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('COMPLETED', 'CANCELLED', 'PAID', 'PAID IN ONE UP', 'DECLINED', 'WEBSITE', 'TO PROCESS', 'PAST DUE', 'WEBSITE ORDER', 'WEBSITE PAID', 'PAYLINK', 'PAYLINK PAID', 'SENT')";
            } elseif ($filterStatus === 'unpaid') {
                $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('', 'PENDING', 'UNPAID', 'DECLINED', 'PAST DUE')";
            }

            // Base filter (search + date range) for KPI summary counts & amounts
            $kpiWhere = ['1=1'];
            $kpiTypes = '';
            $kpiParams = [];

            if (trim($q) !== '') {
                $like = '%' . trim($q) . '%';
                $where[] = '(pharmacy_name LIKE ? OR inv_number LIKE ? OR ccdigit LIKE ? OR trans_number LIKE ? OR status LIKE ? OR notes LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like, $like);
                $types .= 'ssssss';

                $kpiWhere[] = '(pharmacy_name LIKE ? OR inv_number LIKE ? OR ccdigit LIKE ? OR trans_number LIKE ? OR status LIKE ? OR notes LIKE ?)';
                array_push($kpiParams, $like, $like, $like, $like, $like, $like);
                $kpiTypes .= 'ssssss';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
                $where[] = 'DATE(date) >= ?';
                $params[] = $startDate;
                $types .= 's';

                $kpiWhere[] = 'DATE(date) >= ?';
                $kpiParams[] = $startDate;
                $kpiTypes .= 's';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
                $where[] = 'DATE(date) <= ?';
                $params[] = $endDate;
                $types .= 's';

                $kpiWhere[] = 'DATE(date) <= ?';
                $kpiParams[] = $endDate;
                $kpiTypes .= 's';
            }

            $whereSql = 'WHERE ' . implode(' AND ', $where);
            $kpiWhereSql = 'WHERE ' . implode(' AND ', $kpiWhere);

            $countRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS total FROM process_tracker {$whereSql}", $types, $params);

            $locatedId = 0;
            $normLocateInv = ErpService::normalizeInvoiceNoKey($locateInv);
            if ($locateId > 0 || $normLocateInv !== '') {
                $idRows = Connection::fetchAll(
                    $conn,
                    "SELECT proc_trackerid, inv_number
                    FROM process_tracker
                    {$whereSql}
                    ORDER BY date DESC, proc_trackerid DESC",
                    $types,
                    $params
                );
                foreach ($idRows as $idx => $ir) {
                    $rid = (int)($ir['proc_trackerid'] ?? 0);
                    $rinv = ErpService::normalizeInvoiceNoKey((string)($ir['inv_number'] ?? ''));
                    if (($locateId > 0 && $rid === $locateId) || ($normLocateInv !== '' && $rinv === $normLocateInv)) {
                        $locatedId = $rid;
                        $page = intdiv((int)$idx, $limit) + 1;
                        $offset = ($page - 1) * $limit;
                        break;
                    }
                }
            }

            $rows = Connection::fetchAll(
                $conn,
                "SELECT * FROM process_tracker {$whereSql} ORDER BY date DESC, proc_trackerid DESC LIMIT ?, ?",
                $types . 'ii',
                array_merge($params, [$offset, $limit])
            );
            foreach ($rows as &$r) {
                if (isset($r['status'])) {
                    $r['status'] = InvoiceSyncService::canonicalizePaidAlias((string)$r['status']);
                }
            }
            unset($r);

            $paidSetSql = "('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'COMPLETED', 'WEBSITE', 'PAYLINK', 'SENT')";
            $pendingSetSql = "('', 'PENDING', 'UNPAID', 'TO PROCESS')";
            $declinedSetSql = "('DECLINED', 'DECLINE')";

            $kpiRow = Connection::fetchOne(
                $conn,
                "SELECT
                    SUM(CASE WHEN UPPER(TRIM(COALESCE(status, ''))) IN {$pendingSetSql} THEN 1 ELSE 0 END) AS pending_count,
                    SUM(CASE WHEN UPPER(TRIM(COALESCE(status, ''))) IN {$paidSetSql} THEN 1 ELSE 0 END) AS paid_count,
                    SUM(CASE WHEN UPPER(TRIM(COALESCE(status, ''))) IN {$declinedSetSql} THEN 1 ELSE 0 END) AS declined_count,
                    COALESCE(SUM(CASE WHEN UPPER(TRIM(COALESCE(status, ''))) IN {$paidSetSql} THEN CAST(REPLACE(REPLACE(COALESCE(processed_amount, '0'), ',', ''), '$', '') AS DECIMAL(14,2)) ELSE 0 END), 0) AS processed_amount,
                    COALESCE(SUM(CASE WHEN UPPER(TRIM(COALESCE(status, ''))) IN {$pendingSetSql} THEN CAST(REPLACE(REPLACE(COALESCE(processed_amount, '0'), ',', ''), '$', '') AS DECIMAL(14,2)) ELSE 0 END), 0) AS pending_amount,
                    COALESCE(SUM(CASE WHEN UPPER(TRIM(COALESCE(status, ''))) IN {$declinedSetSql} THEN CAST(REPLACE(REPLACE(COALESCE(processed_amount, '0'), ',', ''), '$', '') AS DECIMAL(14,2)) ELSE 0 END), 0) AS declined_amount
                FROM process_tracker {$kpiWhereSql}",
                $kpiTypes,
                $kpiParams
            );

            $monthYm = date('Y-m');
            $mtdRow = Connection::fetchOne(
                $conn,
                "SELECT
                    COUNT(*) AS mtd_count,
                    COALESCE(SUM(CAST(REPLACE(REPLACE(COALESCE(processed_amount, '0'), ',', ''), '$', '') AS DECIMAL(14,2))), 0) AS mtd_amount
                FROM process_tracker
                WHERE UPPER(TRIM(COALESCE(status, ''))) IN {$paidSetSql}
                AND DATE_FORMAT(date, '%Y-%m') = ?",
                's',
                [$monthYm]
            );

            return [
                'rows'          => $rows,
                'total'         => (int)($countRow['total'] ?? 0),
                'resolved_page' => $page,
                'located_id'    => $locatedId,
                'summary'       => [
                    'pending_count'        => (int)($kpiRow['pending_count'] ?? 0),
                    'paid_count'           => (int)($kpiRow['paid_count'] ?? 0),
                    'declined_count'       => (int)($kpiRow['declined_count'] ?? 0),
                    'processed_amount'     => round((float)($kpiRow['processed_amount'] ?? 0), 2),
                    'pending_amount'       => round((float)($kpiRow['pending_amount'] ?? 0), 2),
                    'declined_amount'      => round((float)($kpiRow['declined_amount'] ?? 0), 2),
                    'mtd_processed_amount' => round((float)($mtdRow['mtd_amount'] ?? 0), 2),
                    'mtd_processed_count'  => (int)($mtdRow['mtd_count'] ?? 0),
                    'mtd_label'            => date('M Y'),
                ],
            ];
        }

        public static function fetchLegacySalesOrders(
            mysqli $conn,
            string $q = '',
            string $startDate = '',
            string $endDate = '',
            int $page = 1,
            int $limit = 25
        ): array {
            $page = max(1, $page);
            $limit = max(1, min(200, $limit));
            $offset = ($page - 1) * $limit;

            try {
                ErpService::syncMissingInvoicesToTracker($conn);
            } catch (\Throwable $e) {
                error_log('TrackerService::fetchMainTracker ERP sync skipped: ' . $e->getMessage());
            }

            $where = ['(so.is_deleted = 0 OR so.is_deleted IS NULL)'];
            $types = '';
            $params = [];

            if (trim($q) !== '') {
                $like = '%' . trim($q) . '%';
                $where[] = '(so.order_no LIKE ? OR c.customer_name LIKE ? OR so.notes LIKE ? OR so.payment_status LIKE ? OR so.delivery_status LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like);
                $types .= 'sssss';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
                $where[] = 'DATE(so.sales_date) >= ?';
                $params[] = $startDate;
                $types .= 's';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
                $where[] = 'DATE(so.sales_date) <= ?';
                $params[] = $endDate;
                $types .= 's';
            }

            $whereSql = 'WHERE ' . implode(' AND ', $where);
            $countRow = Connection::fetchOne(
                $conn,
                "SELECT COUNT(*) AS total FROM sales_order so LEFT JOIN customer c ON so.customerID = c.customer_id {$whereSql}",
                $types,
                $params
            );

            $rows = Connection::fetchAll(
                $conn,
                "SELECT so.*, COALESCE(c.customer_name, 'Unknown') AS account_name
                FROM sales_order so
                LEFT JOIN customer c ON so.customerID = c.customer_id
                {$whereSql}
                ORDER BY so.sales_date DESC, so.sales_order DESC
                LIMIT ?, ?",
                $types . 'ii',
                array_merge($params, [$offset, $limit])
            );

            foreach ($rows as &$r) {
                $hasFile = trim((string)($r['order_file'] ?? '')) !== '';
                $soId = (int)$r['sales_order'];
                $r['view_url'] = $hasFile ? '/table_settings/download_sales_order.php?id=' . $soId . '&inline=1' : '';
                $r['download_url'] = $hasFile ? '/table_settings/download_sales_order.php?id=' . $soId : '';
                if (isset($r['payment_status'])) {
                    $r['payment_status'] = InvoiceSyncService::canonicalizePaidAlias((string)$r['payment_status']);
                }
            }
            unset($r);

            return [
                'rows'          => $rows,
                'total'         => (int)($countRow['total'] ?? 0),
                'resolved_page' => $page,
                'located_id'    => $locatedId,
            ];
        }

        public static function fetchTransactions(
            mysqli $conn,
            string $q = '',
            string $startDate = '',
            string $endDate = '',
            int $page = 1,
            int $limit = 25
        ): array {
            $page = max(1, $page);
            $limit = max(1, min(200, $limit));
            $offset = ($page - 1) * $limit;

            try {
                ErpService::syncMissingInvoicesToTracker($conn);
            } catch (\Throwable $e) {
                error_log('TrackerService::fetchMainTracker ERP sync skipped: ' . $e->getMessage());
            }

            $where = ['1=1'];
            $types = '';
            $params = [];

            if (trim($q) !== '') {
                $like = '%' . trim($q) . '%';
                $where[] = '(t.trans_no LIKE ? OR t.trans_invoice LIKE ? OR c.customer_name LIKE ? OR t.customer_name LIKE ? OR t.trans_status LIKE ? OR t.card_used LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like, $like);
                $types .= 'ssssss';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
                $where[] = 'DATE(t.trans_date) >= ?';
                $params[] = $startDate;
                $types .= 's';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
                $where[] = 'DATE(t.trans_date) <= ?';
                $params[] = $endDate;
                $types .= 's';
            }

            $whereSql = 'WHERE ' . implode(' AND ', $where);
            $countRow = Connection::fetchOne(
                $conn,
                "SELECT COUNT(*) AS total FROM `transaction` t LEFT JOIN customer c ON t.customer_id = c.customer_id {$whereSql}",
                $types,
                $params
            );

            $rows = Connection::fetchAll(
                $conn,
                "SELECT t.*, c.customer_name AS pharmacy_name
                FROM `transaction` t
                LEFT JOIN customer c ON t.customer_id = c.customer_id
                {$whereSql}
                ORDER BY t.trans_date DESC, t.trans_id DESC
                LIMIT ?, ?",
                $types . 'ii',
                array_merge($params, [$offset, $limit])
            );
            foreach ($rows as &$r) {
                if (isset($r['trans_status'])) {
                    $r['trans_status'] = InvoiceSyncService::canonicalizePaidAlias((string)$r['trans_status']);
                }
            }
            unset($r);

            return [
                'rows'          => $rows,
                'total'         => (int)($countRow['total'] ?? 0),
                'resolved_page' => $page,
                'located_id'    => $locatedId,
            ];
        }

        /**
         * Stream filtered exports for Main Tracker (all/open/processed — xlsx/xls/csv),
         * Legacy Sales Orders, Process Tracker, or Transactions tabs.
         */
        public static function exportTabCsv(
            mysqli $conn,
            string $tab,
            string $filterStatus = 'all',
            string $q = '',
            string $startDate = '',
            string $endDate = '',
            string $mode = '',
            string $format = 'csv'
        ): void {
            $cleanTab = strtolower(trim($tab));
            $cleanMode = strtolower(trim($mode !== '' ? $mode : $cleanTab));
            if (!in_array($cleanMode, ['all', 'open', 'processed'], true)) {
                $cleanMode = 'all';
            }
            $cleanQ = trim($q);
            $cleanStart = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) ? $startDate : '';
            $cleanEnd = preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) ? $endDate : '';

            if (in_array($cleanTab, ['main', 'orders', 'all', 'open', 'processed'], true)) {
                MainTrackerExportService::streamExport($conn, $cleanMode, $cleanQ, $cleanStart, $cleanEnd, $format);
                exit;
            }

            if ($cleanTab === 'sales_orders') {
                $where = ['(so.is_deleted = 0 OR so.is_deleted IS NULL)'];
                $types = '';
                $params = [];

                if ($cleanQ !== '') {
                    $like = '%' . $cleanQ . '%';
                    $where[] = '(so.sales_date LIKE ? OR c.customer_name LIKE ? OR so.order_no LIKE ? OR so.order_file LIKE ? OR so.notes LIKE ? OR so.assigned_to LIKE ? OR so.tracking_number LIKE ? OR so.payment_status LIKE ? OR so.delivery_status LIKE ?)';
                    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like);
                    $types .= 'sssssssss';
                }
                if ($cleanStart !== '') {
                    $where[] = 'DATE(so.sales_date) >= ?';
                    $params[] = $cleanStart;
                    $types .= 's';
                }
                if ($cleanEnd !== '') {
                    $where[] = 'DATE(so.sales_date) <= ?';
                    $params[] = $cleanEnd;
                    $types .= 's';
                }

                $whereSql = 'WHERE ' . implode(' AND ', $where);
                $rows = Connection::fetchAll(
                    $conn,
                    "SELECT so.sales_date, c.customer_name, so.order_no, so.total_amount, so.order_file,
                            so.notes, so.assigned_to, so.tracking_number, so.payment_status, so.delivery_status, so.date_uploaded
                    FROM sales_order so
                    LEFT JOIN customer c ON so.customerID = c.customer_id
                    {$whereSql}
                    ORDER BY so.sales_date DESC, so.sales_order DESC",
                    $types,
                    $params
                );

                $filename = self::buildCsvFilename('sales_orders', $cleanStart, $cleanEnd, $cleanQ !== '');
                $out = self::openCsvOutput($filename);
                fputcsv($out, [
                    'Sales Date',
                    'Account Name',
                    'Order Number',
                    'Total Amount',
                    'File Name',
                    'Notes',
                    'Assigned To',
                    'Tracking Number',
                    'Payment Status',
                    'Delivery Status',
                    'Date Uploaded',
                ]);
                foreach ($rows as $r) {
                    $salesDate = !empty($r['sales_date']) ? date('m/d/Y', strtotime((string)$r['sales_date'])) : 'N/A';
                    $uploadedAt = !empty($r['date_uploaded']) ? date('m/d/Y h:i A', strtotime((string)$r['date_uploaded'])) : 'N/A';
                    $totalFmt = isset($r['total_amount']) && $r['total_amount'] !== '' && $r['total_amount'] !== null
                        ? '$' . number_format((float)$r['total_amount'], 2)
                        : '$0.00';
                    fputcsv($out, mdash_sanitize_csv_row([
                        $salesDate,
                        $r['customer_name'] ?? 'N/A',
                        $r['order_no'] ?? 'N/A',
                        $totalFmt,
                        $r['order_file'] ?? 'N/A',
                        $r['notes'] ?? '',
                        $r['assigned_to'] ?? 'N/A',
                        $r['tracking_number'] ?? 'N/A',
                        InvoiceSyncService::canonicalizePaidAlias((string)($r['payment_status'] ?? '')) ?: 'N/A',
                        $r['delivery_status'] ?? 'Pending',
                        $uploadedAt,
                    ]));
                }
                fclose($out);
                exit;
            }

            if ($cleanTab === 'process') {
                $where = ['1=1'];
                $types = '';
                $params = [];

                if ($filterStatus === 'pending') {
                    $where[] = "(status IS NULL OR TRIM(status) = '' OR UPPER(TRIM(status)) IN ('PENDING', 'UNPAID', 'TO PROCESS'))";
                } elseif ($filterStatus === 'paid') {
                    $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'COMPLETED', 'WEBSITE', 'PAYLINK', 'SENT')";
                } elseif ($filterStatus === 'declined') {
                    $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('DECLINED', 'DECLINE')";
                } elseif ($filterStatus === 'processed') {
                    $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('COMPLETED', 'CANCELLED', 'PAID', 'PAID IN ONE UP', 'DECLINED', 'WEBSITE', 'TO PROCESS', 'PAST DUE', 'WEBSITE ORDER', 'WEBSITE PAID', 'PAYLINK', 'PAYLINK PAID', 'SENT')";
                } elseif ($filterStatus === 'unpaid') {
                    $where[] = "UPPER(TRIM(COALESCE(status, ''))) IN ('', 'PENDING', 'UNPAID', 'DECLINED', 'PAST DUE')";
                }
                if ($cleanQ !== '') {
                    $like = '%' . $cleanQ . '%';
                    $where[] = '(pharmacy_name LIKE ? OR inv_number LIKE ? OR ccdigit LIKE ? OR trans_number LIKE ? OR status LIKE ? OR notes LIKE ?)';
                    array_push($params, $like, $like, $like, $like, $like, $like);
                    $types .= 'ssssss';
                }
                if ($cleanStart !== '') {
                    $where[] = 'DATE(date) >= ?';
                    $params[] = $cleanStart;
                    $types .= 's';
                }
                if ($cleanEnd !== '') {
                    $where[] = 'DATE(date) <= ?';
                    $params[] = $cleanEnd;
                    $types .= 's';
                }

                $whereSql = 'WHERE ' . implode(' AND ', $where);
                $rows = Connection::fetchAll(
                    $conn,
                    "SELECT proc_trackerid, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, trans_number, status, email, notes
                    FROM process_tracker {$whereSql}
                    ORDER BY date DESC, proc_trackerid DESC",
                    $types,
                    $params
                );

                $filename = self::buildCsvFilename('process_tracker', $cleanStart, $cleanEnd, $cleanQ !== '');
                $out = self::openCsvOutput($filename);
                fputcsv($out, ['ID', 'Date', 'Card / Account', 'Pharmacy Name', 'Invoice #', 'Processed Amount', 'Authorization / Rep', 'Transaction #', 'Status', 'Email', 'Notes']);
                foreach ($rows as $r) {
                    fputcsv($out, mdash_sanitize_csv_row([
                        $r['proc_trackerid'] ?? '',
                        $r['date'] ?? '',
                        $r['ccdigit'] ?? '',
                        $r['pharmacy_name'] ?? '',
                        $r['inv_number'] ?? '',
                        $r['processed_amount'] ?? '',
                        $r['authorization_form'] ?? '',
                        $r['trans_number'] ?? '',
                        InvoiceSyncService::canonicalizePaidAlias((string)($r['status'] ?? '')),
                        $r['email'] ?? '',
                        $r['notes'] ?? '',
                    ]));
                }
                fclose($out);
                exit;
            }

            if ($cleanTab === 'transactions') {
                $where = ['1=1'];
                $types = '';
                $params = [];

                if ($cleanQ !== '') {
                    $like = '%' . $cleanQ . '%';
                    $where[] = '(t.trans_no LIKE ? OR t.trans_invoice LIKE ? OR c.customer_name LIKE ? OR t.customer_name LIKE ? OR t.trans_status LIKE ? OR t.card_used LIKE ?)';
                    array_push($params, $like, $like, $like, $like, $like, $like);
                    $types .= 'ssssss';
                }
                if ($cleanStart !== '') {
                    $where[] = 'DATE(t.trans_date) >= ?';
                    $params[] = $cleanStart;
                    $types .= 's';
                }
                if ($cleanEnd !== '') {
                    $where[] = 'DATE(t.trans_date) <= ?';
                    $params[] = $cleanEnd;
                    $types .= 's';
                }

                $whereSql = 'WHERE ' . implode(' AND ', $where);
                $rows = Connection::fetchAll(
                    $conn,
                    "SELECT t.trans_id, t.trans_date, t.trans_no, t.trans_invoice,
                            COALESCE(NULLIF(TRIM(c.customer_name), ''), t.customer_name, '') AS pharmacy_name,
                            t.trans_sales, t.card_used, t.trans_cc, t.trans_status, t.ar_comment
                    FROM `transaction` t
                    LEFT JOIN customer c ON t.customer_id = c.customer_id
                    {$whereSql}
                    ORDER BY t.trans_date DESC, t.trans_id DESC",
                    $types,
                    $params
                );

                $filename = self::buildCsvFilename('transactions', $cleanStart, $cleanEnd, $cleanQ !== '');
                $out = self::openCsvOutput($filename);
                fputcsv($out, ['ID', 'Date', 'Trans #', 'Invoice #', 'Pharmacy Name', 'Amount', 'Payment Method', 'Last 4', 'Status', 'AR Comment']);
                foreach ($rows as $r) {
                    fputcsv($out, mdash_sanitize_csv_row([
                        $r['trans_id'] ?? '',
                        $r['trans_date'] ?? '',
                        $r['trans_no'] ?? '',
                        $r['trans_invoice'] ?? '',
                        $r['pharmacy_name'] ?? '',
                        $r['trans_sales'] ?? '',
                        $r['card_used'] ?? '',
                        $r['trans_cc'] ?? '',
                        InvoiceSyncService::canonicalizePaidAlias((string)($r['trans_status'] ?? '')),
                        $r['ar_comment'] ?? '',
                    ]));
                }
                fclose($out);
                exit;
            }

            throw new \InvalidArgumentException('Unsupported tracker CSV tab.');
        }

        private static function buildCsvFilename(string $prefix, string $startDate, string $endDate, bool $isFiltered): string
        {
            $name = $prefix;
            if ($startDate !== '' && $endDate !== '') {
                $name .= '_' . $startDate . '_to_' . $endDate;
            }
            if ($isFiltered) {
                $name .= '_filtered';
            }
            return $name . '_' . date('Y-m-d_H-i-s') . '.csv';
        }

        /**
         * Emit standard CSV headers and return output stream seeded with UTF-8 BOM.
         *
         * @return resource
         */
        private static function openCsvOutput(string $filename)
        {
            self::sendCsvHeaders($filename);
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            return $out;
        }

        private static function sendCsvHeaders(string $filename): void
        {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Pragma: no-cache');
            header('Expires: 0');
        }

        public static function fetchMainTrackerHistory(mysqli $conn, int $id): array
        {
            return TrackerMutationService::fetchMainTrackerHistory($conn, $id);
        }

        public static function addMainTrackerEntry(mysqli $conn, array $input): array
        {
            return TrackerMutationService::addMainTrackerEntry($conn, $input);
        }

        public static function updateMainTrackerEntry(mysqli $conn, array $input): array
        {
            return TrackerMutationService::updateMainTrackerEntry($conn, $input);
        }

        public static function deleteMainTrackerEntry(mysqli $conn, int $trackerId): array
        {
            return TrackerMutationService::deleteMainTrackerEntry($conn, $trackerId);
        }

        public static function handleProcessTrackerAction(mysqli $conn, string $action, array $input): array
        {
            return TrackerMutationService::handleProcessTrackerAction($conn, $action, $input);
        }

        public static function fetchProcessTrackerDataTable(mysqli $conn, array $req): array
        {
            return TrackerMutationService::fetchProcessTrackerDataTable($conn, $req);
        }

        public static function sendPaidInvoiceEmail(mysqli $conn, array $input, array $files = []): array
        {
            return TrackerMutationService::sendPaidInvoiceEmail($conn, $input, $files);
        }
    }
