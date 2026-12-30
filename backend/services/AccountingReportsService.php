<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

/**
 * Operational & Financial Accounting Reports Service
 * Powers Customer Statements, Payment Breakdown, Income Breakdown,
 * Purchasing Payable Report, Operating Expenses, Cash Adjustments, P&L, Cash Flow & Balance Sheet.
 */
class AccountingReportsService
{
    public const EXPENSE_CATEGORIES = [
        'COGS / Shipping',
        'Payroll',
        'Rent & Utilities',
        'Merchant & Bank Fees',
        'Software & IT',
        'Marketing',
        'Taxes & Licenses',
        'Other Operating',
    ];

    public const CASH_ADJUSTMENT_TYPES = [
        'Opening Cash',
        'Owner Capital / Equity',
        'Owner Draw',
        'Loan / Financing In',
        'Loan Repayment Out',
        'Fixed / Other Asset',
        'Other Liability',
        'Manual Cash Adjustment',
    ];

    /**
     * Customer Statement with opening balance, chronological ledger, running balance, and Store Credit summary.
     */
    public static function getCustomerStatement(
        mysqli $conn,
        int $customerId,
        string $fromDate = '',
        string $toDate = ''
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Please select a Customer / Pharmacy.');
        }

        $cust = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_no, customer_name, billing_address, shipping_address, customer_email, customer_phone, payment_terms_label, payment_terms_days
             FROM customer WHERE customer_id = ? LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$cust) {
            throw new \RuntimeException('Customer not found.', 404);
        }

        $tz = new \DateTimeZone('America/New_York');
        $nowNy = new \DateTimeImmutable('now', $tz);
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($toDate)) ? trim($toDate) : $nowNy->format('Y-m-d');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($fromDate)) ? trim($fromDate) : substr($to, 0, 7) . '-01';
        if ($from > $to) {
            $from = $to;
        }

        $events = [];
        $custNameUpper = strtoupper(trim((string)$cust['customer_name']));

        // 1. OneUp ERP Invoices (non-Draft)
        if (Connection::tableExists($conn, 'erp_invoices')) {
            foreach (Connection::fetchAll(
                $conn,
                "SELECT erp_invoice_id, invoice_no, invoice_date, due_date, total_amount, status, source_so_code
                 FROM erp_invoices
                 WHERE customer_id = ? AND LOWER(COALESCE(status, '')) != 'draft'
                   AND invoice_date <= ?",
                'is',
                [$customerId, $to]
            ) as $inv) {
                $isCancelled = strcasecmp((string)$inv['status'], 'Cancelled') === 0;
                $amt = $isCancelled ? 0.0 : round((float)$inv['total_amount'], 2);
                $events[] = [
                    'date'       => (string)$inv['invoice_date'],
                    'sort_order' => 1,
                    'type'       => 'Invoice',
                    'ref_no'     => (string)$inv['invoice_no'],
                    'details'    => $isCancelled
                        ? 'Invoice Cancelled (excluded from balance)'
                        : ('Due ' . ($inv['due_date'] ?: '--') . ($inv['source_so_code'] ? ' · SO ' . $inv['source_so_code'] : '')),
                    'status'     => (string)$inv['status'],
                    'debit'      => $amt,
                    'credit'     => 0.0,
                ];
            }
        }

        // 2. Non-ERP Main Tracker Invoices (historical / manual tracker entries)
        if (Connection::tableExists($conn, 'mgp_maintracker')) {
            $hasMtErpId = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
            $erpFilter = $hasMtErpId ? ' AND (erp_invoice_id IS NULL OR erp_invoice_id = 0)' : '';
            foreach (Connection::fetchAll(
                $conn,
                "SELECT mgptracker_id, date, inv_no, total_amount, payment_status
                 FROM mgp_maintracker
                 WHERE (customerID = ? OR UPPER(TRIM(account_name)) = ?)
                   AND (is_deleted = 0 OR is_deleted IS NULL)
                   {$erpFilter}
                   AND date IS NOT NULL AND DATE(date) <= ?
                   AND UPPER(TRIM(COALESCE(inv_no, ''))) NOT IN ('', 'PENDING', 'N/A', '0')
                   AND UPPER(TRIM(COALESCE(inv_no, ''))) NOT LIKE '#SORD%'",
                'iss',
                [$customerId, $custNameUpper, $to]
            ) as $mt) {
                $st = strtoupper(trim((string)($mt['payment_status'] ?? '')));
                if (strpos($st, 'CANCEL') !== false || $st === 'DECLINE' || $st === 'DRAFT') {
                    continue;
                }
                $amt = round((float)($mt['total_amount'] ?? 0), 2);
                if ($amt <= 0) {
                    continue;
                }
                $events[] = [
                    'date'       => substr((string)$mt['date'], 0, 10),
                    'sort_order' => 1,
                    'type'       => 'Invoice (Tracker)',
                    'ref_no'     => (string)$mt['inv_no'],
                    'details'    => 'Invoice (' . ($st ?: 'OPEN') . ')',
                    'status'     => $st ?: 'OPEN',
                    'debit'      => $amt,
                    'credit'     => 0.0,
                ];
            }
        }

        // 3. Confirmed Payments from Process Tracker (excludes VOID / Pending / Declined)
        if (Connection::tableExists($conn, 'process_tracker')) {
            $collectedList = "'" . implode("','", InvoiceSyncService::COLLECTED_STATUSES) . "'";
            $hasMethod = Connection::columnExists($conn, 'process_tracker', 'payment_method');
            $methodSel = $hasMethod ? 'payment_method' : "'' AS payment_method";
            foreach (Connection::fetchAll(
                $conn,
                "SELECT proc_trackerid, date, inv_number, processed_amount, trans_number, status, {$methodSel}, ccdigit
                 FROM process_tracker
                 WHERE (customer_id = ? OR UPPER(TRIM(pharmacy_name)) = ?)
                   AND UPPER(TRIM(COALESCE(status, ''))) IN ({$collectedList})
                   AND date IS NOT NULL AND DATE(date) <= ?",
                'iss',
                [$customerId, $custNameUpper, $to]
            ) as $pt) {
                $amt = round((float)($pt['processed_amount'] ?? 0), 2);
                if ($amt <= 0) {
                    continue;
                }
                $m = trim((string)($pt['payment_method'] ?? ''));
                $cc = trim((string)($pt['ccdigit'] ?? ''));
                $tx = trim((string)($pt['trans_number'] ?? ''));
                $detailParts = [];
                if ($pt['inv_number']) {
                    $detailParts[] = 'Inv ' . $pt['inv_number'];
                }
                if ($m !== '') {
                    $detailParts[] = $m;
                }
                if ($cc !== '') {
                    $detailParts[] = '••••' . $cc;
                }
                if ($tx !== '' && $tx !== '0') {
                    $detailParts[] = 'Tx #' . $tx;
                }
                $events[] = [
                    'date'       => substr((string)$pt['date'], 0, 10),
                    'sort_order' => 2,
                    'type'       => 'Payment',
                    'ref_no'     => ($tx !== '' && $tx !== '0') ? ('TX-' . $tx) : ('PT-' . (int)$pt['proc_trackerid']),
                    'details'    => implode(' · ', $detailParts) ?: (string)$pt['status'],
                    'status'     => (string)$pt['status'],
                    'debit'      => 0.0,
                    'credit'     => $amt,
                ];
            }
        }

        // 4. Applied Credit Memos
        if (Connection::tableExists($conn, 'erp_credit_memo_applications')) {
            foreach (Connection::fetchAll(
                $conn,
                "SELECT a.*, cm.credit_no, cm.reason
                 FROM erp_credit_memo_applications a
                 LEFT JOIN credit_memo cm ON cm.creditmemo_id = a.creditmemo_id
                 WHERE a.customer_id = ? AND a.is_reversed = 0 AND DATE(a.applied_at) <= ?",
                'is',
                [$customerId, $to]
            ) as $cma) {
                $amt = round((float)$cma['applied_amount'], 2);
                if ($amt <= 0) {
                    continue;
                }
                $events[] = [
                    'date'       => substr((string)$cma['applied_at'], 0, 10),
                    'sort_order' => 3,
                    'type'       => 'Credit Memo Applied',
                    'ref_no'     => (string)($cma['credit_no'] ?: ('CM-' . $cma['creditmemo_id'])),
                    'details'    => ($cma['application_type'] ?: 'Credit Applied') . ' on ' . $cma['invoice_no'] . ($cma['reason'] ? ' (' . $cma['reason'] . ')' : ''),
                    'status'     => 'Applied',
                    'debit'      => 0.0,
                    'credit'     => $amt,
                ];
            }
        }

        usort($events, static function ($a, $b) {
            $d = strcmp((string)$a['date'], (string)$b['date']);
            if ($d !== 0) {
                return $d;
            }
            return ($a['sort_order'] <=> $b['sort_order']);
        });

        $openingBalance = 0.0;
        $periodInvoiced = 0.0;
        $periodPaid = 0.0;
        $periodCredits = 0.0;
        $statementRows = [];
        $running = 0.0;

        foreach ($events as $ev) {
            if ($ev['date'] < $from) {
                $openingBalance = round($openingBalance + $ev['debit'] - $ev['credit'], 2);
                continue;
            }
            if ($statementRows === [] && abs($openingBalance) >= 0.0) {
                $running = $openingBalance;
            }
            $running = round($running + $ev['debit'] - $ev['credit'], 2);
            $periodInvoiced = round($periodInvoiced + $ev['debit'], 2);
            if ($ev['type'] === 'Payment') {
                $periodPaid = round($periodPaid + $ev['credit'], 2);
            } elseif ($ev['type'] === 'Credit Memo Applied') {
                $periodCredits = round($periodCredits + $ev['credit'], 2);
            }
            $ev['running_balance'] = $running;
            $statementRows[] = $ev;
        }

        $endingBalance = empty($statementRows) ? $openingBalance : $running;
        $availableCredits = CreditMemoService::listCustomerAvailableCredits($conn, $customerId);
        $availableCreditTotal = 0.0;
        foreach ($availableCredits as $ac) {
            $availableCreditTotal = round($availableCreditTotal + (float)($ac['remaining_credit'] ?? 0), 2);
        }

        return [
            'customer'               => $cust,
            'from_date'              => $from,
            'to_date'                => $to,
            'opening_balance'        => $openingBalance,
            'period_invoiced'        => $periodInvoiced,
            'period_paid'            => $periodPaid,
            'period_credits_applied' => $periodCredits,
            'ending_balance'         => $endingBalance,
            'available_store_credit' => $availableCreditTotal,
            'net_exposure'           => round($endingBalance - $availableCreditTotal, 2),
            'available_credit_memos' => $availableCredits,
            'rows'                   => $statementRows,
        ];
    }

    /**
     * Payment Breakdown by method, status, month & voided reversals.
     */
    public static function getPaymentBreakdown(mysqli $conn, string $fromDate = '', string $toDate = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        [$from, $to] = self::resolveDateRange($fromDate, $toDate);

        $byMethod = [];
        $byStatus = [];
        $byMonth = [];
        $totalCollected = 0.0;
        $collectedCount = 0;
        $pendingTotal = 0.0;
        $pendingCount = 0;
        $voidOrDeclinedTotal = 0.0;
        $voidOrDeclinedCount = 0;
        $recentItems = [];

        if (Connection::tableExists($conn, 'process_tracker')) {
            $hasMethod = Connection::columnExists($conn, 'process_tracker', 'payment_method');
            $hasRevert = Connection::columnExists($conn, 'process_tracker', 'revert_reason');
            $extSel = ($hasMethod ? 'pt.payment_method' : "'' AS payment_method") . ', '
                . ($hasRevert ? 'pt.revert_reason' : "'' AS revert_reason");

            $rows = Connection::fetchAll(
                $conn,
                "SELECT pt.proc_trackerid, pt.date, pt.pharmacy_name, pt.inv_number, pt.processed_amount,
                        pt.status, pt.ccdigit, pt.trans_number, pt.authorization_form, {$extSel},
                        COALESCE((
                            SELECT p.customer_mop FROM payment p
                            WHERE p.customer_id = pt.customer_id AND UPPER(COALESCE(p.customer_status,'')) = 'AVAILABLE'
                            ORDER BY p.pay_id DESC LIMIT 1
                        ), '') AS fallback_mop
                 FROM process_tracker pt
                 WHERE pt.date IS NOT NULL AND DATE(pt.date) >= ? AND DATE(pt.date) <= ?
                 ORDER BY pt.date DESC, pt.proc_trackerid DESC",
                'ss',
                [$from, $to]
            );

            foreach ($rows as $r) {
                $amt = round((float)($r['processed_amount'] ?? 0), 2);
                $rawStUpper = strtoupper(trim((string)($r['status'] ?? 'PENDING'))) ?: 'PENDING';
                $stUpper = strtoupper(InvoiceSyncService::canonicalizePaidAlias($rawStUpper));
                $isCollected = in_array($stUpper, InvoiceSyncService::COLLECTED_STATUSES, true);

                $method = strtoupper(trim((string)($r['payment_method'] ?? '')));
                if ($method === '') {
                    if ($stUpper === 'WEBSITE PAID' || $stUpper === 'WEBSITE') {
                        $method = 'WEBSITE';
                    } elseif ($stUpper === 'PAYLINK PAID' || $stUpper === 'PAYLINK') {
                        $method = 'PAYLINK';
                    } elseif ($r['fallback_mop'] !== '') {
                        $method = strtoupper(trim((string)$r['fallback_mop']));
                    } elseif ($r['ccdigit'] !== '') {
                        $method = 'CREDIT CARD';
                    } else {
                        $method = 'UNSPECIFIED';
                    }
                }

                if (!isset($byStatus[$stUpper])) {
                    $byStatus[$stUpper] = ['status' => $stUpper, 'count' => 0, 'amount' => 0.0, 'is_collected' => $isCollected];
                }
                $byStatus[$stUpper]['count']++;
                $byStatus[$stUpper]['amount'] = round($byStatus[$stUpper]['amount'] + $amt, 2);

                if ($isCollected) {
                    $totalCollected = round($totalCollected + $amt, 2);
                    $collectedCount++;

                    if (!isset($byMethod[$method])) {
                        $byMethod[$method] = ['method' => $method, 'count' => 0, 'amount' => 0.0];
                    }
                    $byMethod[$method]['count']++;
                    $byMethod[$method]['amount'] = round($byMethod[$method]['amount'] + $amt, 2);

                    $ym = substr((string)$r['date'], 0, 7);
                    if (!isset($byMonth[$ym])) {
                        $byMonth[$ym] = ['month' => $ym, 'count' => 0, 'amount' => 0.0];
                    }
                    $byMonth[$ym]['count']++;
                    $byMonth[$ym]['amount'] = round($byMonth[$ym]['amount'] + $amt, 2);
                } elseif (in_array($stUpper, ['PENDING', 'UNPAID', 'PAST DUE', 'TO PROCESS'], true)) {
                    $pendingTotal = round($pendingTotal + $amt, 2);
                    $pendingCount++;
                } elseif (in_array($stUpper, ['DECLINED', 'DECLINE', 'CANCELLED'], true) || !empty($r['revert_reason'])) {
                    $voidOrDeclinedTotal = round($voidOrDeclinedTotal + $amt, 2);
                    $voidOrDeclinedCount++;
                }

                if (count($recentItems) < 100) {
                    $recentItems[] = [
                        'id'             => (int)$r['proc_trackerid'],
                        'date'           => (string)$r['date'],
                        'pharmacy_name'  => (string)$r['pharmacy_name'],
                        'inv_number'     => (string)$r['inv_number'],
                        'method'         => $method,
                        'status'         => $stUpper,
                        'amount'         => $amt,
                        'trans_number'   => (string)$r['trans_number'],
                        'revert_reason'  => (string)($r['revert_reason'] ?? ''),
                    ];
                }
            }
        }

        // Count VOID / DECLINED rows from `transaction` log table
        $txVoided = ['count' => 0, 'amount' => 0.0];
        if (Connection::tableExists($conn, 'transaction')) {
            $txRow = Connection::fetchOne(
                $conn,
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(CAST(REPLACE(REPLACE(trans_sales, ',', ''), '$', '') AS DECIMAL(14,2))), 0) AS tot
                 FROM `transaction`
                 WHERE UPPER(TRIM(trans_status)) IN ('VOID', 'DECLINED')
                   AND trans_date IS NOT NULL AND DATE(trans_date) >= ? AND DATE(trans_date) <= ?",
                'ss',
                [$from, $to]
            );
            $txVoided = [
                'count'  => (int)($txRow['cnt'] ?? 0),
                'amount' => round((float)($txRow['tot'] ?? 0), 2),
            ];
        }

        usort($byMethod, static fn($a, $b) => $b['amount'] <=> $a['amount']);
        usort($byStatus, static fn($a, $b) => $b['amount'] <=> $a['amount']);
        ksort($byMonth);

        return [
            'from_date'             => $from,
            'to_date'               => $to,
            'total_collected'       => $totalCollected,
            'collected_count'       => $collectedCount,
            'pending_total'         => $pendingTotal,
            'pending_count'         => $pendingCount,
            'void_declined_total'   => $voidOrDeclinedTotal,
            'void_declined_count'   => $voidOrDeclinedCount,
            'tx_voided_summary'     => $txVoided,
            'by_method'             => array_values($byMethod),
            'by_status'             => array_values($byStatus),
            'by_month'              => array_values($byMonth),
            'recent'                => $recentItems,
        ];
    }

    /**
     * Income / Revenue Breakdown by month, customer, product & sales rep.
     */
    public static function getIncomeBreakdown(mysqli $conn, string $fromDate = '', string $toDate = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        [$from, $to] = self::resolveDateRange($fromDate, $toDate);

        $grossBilled = 0.0;
        $discounts = 0.0;
        $cogsTotal = 0.0;
        $byMonth = [];
        $byCustomer = [];
        $byRep = [];
        $byProduct = [];

        if (Connection::tableExists($conn, 'erp_invoices')) {
            $invRows = Connection::fetchAll(
                $conn,
                "SELECT i.erp_invoice_id, i.invoice_date, i.subtotal, i.discount_amount, i.total_amount, i.status,
                        i.customer_id, COALESCE(c.customer_name, 'Unknown') AS customer_name,
                        COALESCE(NULLIF(TRIM(c.sales_rep), ''), 'UNASSIGNED') AS sales_rep
                 FROM erp_invoices i
                 LEFT JOIN customer c ON c.customer_id = i.customer_id
                 WHERE LOWER(COALESCE(i.status, '')) NOT IN ('draft', 'cancelled')
                   AND i.invoice_date >= ? AND i.invoice_date <= ?",
                'ss',
                [$from, $to]
            );
            foreach ($invRows as $ir) {
                $sub = round((float)$ir['subtotal'], 2);
                $disc = round((float)$ir['discount_amount'], 2);
                $tot = round((float)$ir['total_amount'], 2);
                $grossBilled = round($grossBilled + $sub, 2);
                $discounts = round($discounts + $disc, 2);

                $ym = substr((string)$ir['invoice_date'], 0, 7);
                if (!isset($byMonth[$ym])) {
                    $byMonth[$ym] = ['month' => $ym, 'invoices' => 0, 'billed' => 0.0, 'credit_memos' => 0.0, 'net_revenue' => 0.0];
                }
                $byMonth[$ym]['invoices']++;
                $byMonth[$ym]['billed'] = round($byMonth[$ym]['billed'] + $tot, 2);

                $ck = (int)$ir['customer_id'] . '::' . $ir['customer_name'];
                if (!isset($byCustomer[$ck])) {
                    $byCustomer[$ck] = ['customer_id' => (int)$ir['customer_id'], 'customer_name' => (string)$ir['customer_name'], 'invoices' => 0, 'billed' => 0.0];
                }
                $byCustomer[$ck]['invoices']++;
                $byCustomer[$ck]['billed'] = round($byCustomer[$ck]['billed'] + $tot, 2);

                $rep = (string)$ir['sales_rep'];
                if (!isset($byRep[$rep])) {
                    $byRep[$rep] = ['sales_rep' => $rep, 'invoices' => 0, 'billed' => 0.0];
                }
                $byRep[$rep]['invoices']++;
                $byRep[$rep]['billed'] = round($byRep[$rep]['billed'] + $tot, 2);
            }

            if (Connection::tableExists($conn, 'erp_invoice_items') && Connection::tableExists($conn, 'products')) {
                $hasCost = Connection::columnExists($conn, 'products', 'unit_cost');
                $costSel = $hasCost ? 'COALESCE(p.unit_cost, 0)' : '0';
                $itemRows = Connection::fetchAll(
                    $conn,
                    "SELECT it.sku, it.description, COALESCE(p.collection, 'GENERAL') AS collection,
                            SUM(it.qty) AS qty_sold, SUM(it.line_total) AS revenue,
                            SUM(it.qty * {$costSel}) AS item_cogs
                     FROM erp_invoice_items it
                     INNER JOIN erp_invoices i ON i.erp_invoice_id = it.erp_invoice_id
                     LEFT JOIN products p ON p.id = it.product_id
                     WHERE LOWER(COALESCE(i.status, '')) NOT IN ('draft', 'cancelled')
                       AND i.invoice_date >= ? AND i.invoice_date <= ?
                     GROUP BY it.sku, it.description, COALESCE(p.collection, 'GENERAL')
                     ORDER BY revenue DESC LIMIT 100",
                    'ss',
                    [$from, $to]
                );
                foreach ($itemRows as $it) {
                    $rev = round((float)$it['revenue'], 2);
                    $ic = round((float)$it['item_cogs'], 2);
                    $cogsTotal = round($cogsTotal + $ic, 2);
                    $byProduct[] = [
                        'sku'        => (string)$it['sku'],
                        'name'       => (string)$it['description'],
                        'collection' => (string)$it['collection'],
                        'qty_sold'   => round((float)$it['qty_sold'], 2),
                        'revenue'    => $rev,
                        'cogs'       => $ic,
                        'margin'     => round($rev - $ic, 2),
                    ];
                }
            }
        }

        // Also include non-ERP Main Tracker invoices
        if (Connection::tableExists($conn, 'mgp_maintracker')) {
            $hasMtErpId = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
            $erpFilter = $hasMtErpId ? ' AND (m.erp_invoice_id IS NULL OR m.erp_invoice_id = 0)' : '';
            foreach (Connection::fetchAll(
                $conn,
                "SELECT m.date, m.total_amount, m.customerID, m.account_name,
                        COALESCE(NULLIF(TRIM(c.sales_rep), ''), 'UNASSIGNED') AS sales_rep
                 FROM mgp_maintracker m
                 LEFT JOIN customer c ON c.customer_id = m.customerID
                 WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
                   {$erpFilter}
                   AND UPPER(TRIM(COALESCE(m.payment_status, ''))) NOT IN ('CANCELLED', 'DECLINE', 'DRAFT')
                   AND UPPER(TRIM(COALESCE(m.inv_no, ''))) NOT IN ('', 'PENDING', 'N/A', '0')
                   AND UPPER(TRIM(COALESCE(m.inv_no, ''))) NOT LIKE '#SORD%'
                   AND m.date IS NOT NULL AND DATE(m.date) >= ? AND DATE(m.date) <= ?",
                'ss',
                [$from, $to]
            ) as $mt) {
                $tot = round((float)($mt['total_amount'] ?? 0), 2);
                if ($tot <= 0) {
                    continue;
                }
                $grossBilled = round($grossBilled + $tot, 2);
                $ym = substr((string)$mt['date'], 0, 7);
                if (!isset($byMonth[$ym])) {
                    $byMonth[$ym] = ['month' => $ym, 'invoices' => 0, 'billed' => 0.0, 'credit_memos' => 0.0, 'net_revenue' => 0.0];
                }
                $byMonth[$ym]['invoices']++;
                $byMonth[$ym]['billed'] = round($byMonth[$ym]['billed'] + $tot, 2);

                $cname = (string)($mt['account_name'] ?: 'Unknown');
                $ck = (int)$mt['customerID'] . '::' . $cname;
                if (!isset($byCustomer[$ck])) {
                    $byCustomer[$ck] = ['customer_id' => (int)$mt['customerID'], 'customer_name' => $cname, 'invoices' => 0, 'billed' => 0.0];
                }
                $byCustomer[$ck]['invoices']++;
                $byCustomer[$ck]['billed'] = round($byCustomer[$ck]['billed'] + $tot, 2);

                $rep = (string)$mt['sales_rep'];
                if (!isset($byRep[$rep])) {
                    $byRep[$rep] = ['sales_rep' => $rep, 'invoices' => 0, 'billed' => 0.0];
                }
                $byRep[$rep]['invoices']++;
                $byRep[$rep]['billed'] = round($byRep[$rep]['billed'] + $tot, 2);
            }
        }

        // Credit Memos issued in period
        $cmTotal = 0.0;
        if (Connection::tableExists($conn, 'credit_memo')) {
            $hasStatus = Connection::columnExists($conn, 'credit_memo', 'status');
            $stFilter = $hasStatus ? " AND COALESCE(status, '') != 'Void'" : '';
            foreach (Connection::fetchAll(
                $conn,
                "SELECT date, balance_credit FROM credit_memo WHERE date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ? {$stFilter}",
                'ss',
                [$from, $to]
            ) as $cm) {
                $amt = round((float)$cm['balance_credit'], 2);
                $cmTotal = round($cmTotal + $amt, 2);
                $ym = substr((string)$cm['date'], 0, 7);
                if (!isset($byMonth[$ym])) {
                    $byMonth[$ym] = ['month' => $ym, 'invoices' => 0, 'billed' => 0.0, 'credit_memos' => 0.0, 'net_revenue' => 0.0];
                }
                $byMonth[$ym]['credit_memos'] = round($byMonth[$ym]['credit_memos'] + $amt, 2);
            }
        }

        foreach ($byMonth as &$bm) {
            $bm['net_revenue'] = round($bm['billed'] - $bm['credit_memos'], 2);
        }
        unset($bm);
        ksort($byMonth);
        usort($byCustomer, static fn($a, $b) => $b['billed'] <=> $a['billed']);
        usort($byRep, static fn($a, $b) => $b['billed'] <=> $a['billed']);

        $netSales = round(($grossBilled - $discounts) - $cmTotal, 2);
        $grossProfit = round($netSales - $cogsTotal, 2);
        $marginPct = $netSales > 0.004 ? round(($grossProfit / $netSales) * 100, 2) : 0.0;

        return [
            'from_date'    => $from,
            'to_date'      => $to,
            'gross_billed' => round($grossBilled - $discounts, 2),
            'discounts'    => $discounts,
            'credit_memos' => $cmTotal,
            'net_revenue'  => $netSales,
            'cogs_total'   => $cogsTotal,
            'gross_profit' => $grossProfit,
            'margin_pct'   => $marginPct,
            'by_month'     => array_values($byMonth),
            'by_customer'  => array_slice(array_values($byCustomer), 0, 25),
            'by_rep'       => array_values($byRep),
            'by_product'   => $byProduct,
        ];
    }

    /**
     * Purchasing Payable Report (Vendor Bills / Receiving Notes + AP Aging + Vendor Totals).
     */
    public static function getPayableReport(
        mysqli $conn,
        string $statusFilter = 'all',
        string $q = '',
        string $asOfDate = ''
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $tz = new \DateTimeZone('America/New_York');
        $nowNy = new \DateTimeImmutable('now', $tz);
        $asOf = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($asOfDate)) ? trim($asOfDate) : $nowNy->format('Y-m-d');
        $asOfDt = \DateTimeImmutable::createFromFormat('!Y-m-d', $asOf, $tz) ?: $nowNy->setTime(0, 0, 0);

        $rows = [];
        $byVendor = [];
        $buckets = ['current' => 0.0, 'days_1_30' => 0.0, 'days_31_60' => 0.0, 'days_60_plus' => 0.0];
        $totalPayable = 0.0;
        $totalPaid = 0.0;

        if (Connection::tableExists($conn, 'erp_receiving_notes')) {
            $hasAp = Connection::columnExists($conn, 'erp_receiving_notes', 'payment_status');
            $apCols = $hasAp
                ? 'rn.payment_terms, rn.due_date, rn.payment_status, rn.amount_paid, rn.paid_date, rn.payment_method, rn.payment_ref, rn.paid_by_name'
                : "COALESCE(po.payment_terms, 'Due on receipt') AS payment_terms, NULL AS due_date, 'Unpaid' AS payment_status, 0.00 AS amount_paid, NULL AS paid_date, NULL AS payment_method, NULL AS payment_ref, NULL AS paid_by_name";

            $where = ['1=1'];
            $types = '';
            $params = [];
            if ($statusFilter === 'to_bill') {
                $where[] = "rn.status = 'To Bill'";
            } elseif ($hasAp && $statusFilter === 'unpaid') {
                $where[] = "rn.payment_status IN ('Unpaid', 'Partial')";
            } elseif ($hasAp && $statusFilter === 'paid') {
                $where[] = "rn.payment_status = 'Paid'";
            }
            if (trim($q) !== '') {
                $like = '%' . trim($q) . '%';
                $where[] = '(rn.rn_code LIKE ? OR po.po_code LIKE ? OR rn.supplier_invoice_no LIKE ? OR v.vendor_name LIKE ?)';
                array_push($params, $like, $like, $like, $like);
                $types .= 'ssss';
            }

            $whereSql = 'WHERE ' . implode(' AND ', $where);
            $rawRows = Connection::fetchAll(
                $conn,
                "SELECT rn.rn_id, rn.rn_code, rn.po_id, rn.vendor_id, rn.supplier_invoice_no, rn.receive_date,
                        rn.total_amount, rn.status, {$apCols},
                        COALESCE(po.po_code, '') AS po_code,
                        COALESCE(v.vendor_name, 'Unknown Vendor') AS vendor_name
                 FROM erp_receiving_notes rn
                 LEFT JOIN erp_purchase_orders po ON po.po_id = rn.po_id
                 LEFT JOIN erp_vendors v ON v.vendor_id = rn.vendor_id
                 {$whereSql}
                 ORDER BY rn.receive_date DESC, rn.rn_id DESC",
                $types,
                $params
            );

            foreach ($rawRows as $r) {
                $tot = round((float)$r['total_amount'], 2);
                $paid = round((float)($r['amount_paid'] ?? 0), 2);
                $bal = max(0.0, round($tot - $paid, 2));
                $dueStr = (string)($r['due_date'] ?: InvoiceSyncService::resolveTermsAndDueDate((string)$r['receive_date'], (string)($r['payment_terms'] ?? ''))['due_date']);
                $dueDt = preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($dueStr, 0, 10))
                    ? \DateTimeImmutable::createFromFormat('!Y-m-d', substr($dueStr, 0, 10), $tz)
                    : false;
                $daysPastDue = ($dueDt !== false)
                    ? (int)$dueDt->diff($asOfDt)->format('%r%a')
                    : 0;

                $bucket = 'Paid';
                if ($bal > 0.004) {
                    $totalPayable = round($totalPayable + $bal, 2);
                    if ($daysPastDue <= 0) {
                        $buckets['current'] = round($buckets['current'] + $bal, 2);
                        $bucket = 'Current';
                    } elseif ($daysPastDue <= 30) {
                        $buckets['days_1_30'] = round($buckets['days_1_30'] + $bal, 2);
                        $bucket = '1-30 Days';
                    } elseif ($daysPastDue <= 60) {
                        $buckets['days_31_60'] = round($buckets['days_31_60'] + $bal, 2);
                        $bucket = '31-60 Days';
                    } else {
                        $buckets['days_60_plus'] = round($buckets['days_60_plus'] + $bal, 2);
                        $bucket = '60+ Days';
                    }
                }
                $totalPaid = round($totalPaid + $paid, 2);

                $vid = (int)$r['vendor_id'];
                if (!isset($byVendor[$vid])) {
                    $byVendor[$vid] = ['vendor_id' => $vid, 'vendor_name' => (string)$r['vendor_name'], 'bill_count' => 0, 'total_billed' => 0.0, 'total_paid' => 0.0, 'balance_due' => 0.0];
                }
                $byVendor[$vid]['bill_count']++;
                $byVendor[$vid]['total_billed'] = round($byVendor[$vid]['total_billed'] + $tot, 2);
                $byVendor[$vid]['total_paid'] = round($byVendor[$vid]['total_paid'] + $paid, 2);
                $byVendor[$vid]['balance_due'] = round($byVendor[$vid]['balance_due'] + $bal, 2);

                $r['due_date'] = $dueStr;
                $r['balance_due'] = $bal;
                $r['days_past_due'] = $bal > 0.004 ? max(0, $daysPastDue) : 0;
                $r['ap_bucket'] = $bucket;
                $rows[] = $r;
            }
        }

        $openPoRow = Connection::tableExists($conn, 'erp_purchase_orders')
            ? Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS tot FROM erp_purchase_orders WHERE status IN ('Not Received', 'Partially Received')")
            : ['cnt' => 0, 'tot' => 0];
        $toBillRow = Connection::tableExists($conn, 'erp_receiving_notes')
            ? Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_receiving_notes WHERE status = 'To Bill'")
            : ['cnt' => 0];

        usort($byVendor, static fn($a, $b) => $b['balance_due'] <=> $a['balance_due']);

        return [
            'as_of_date'         => $asOf,
            'total_payable'      => $totalPayable,
            'total_paid'         => $totalPaid,
            'to_bill_count'      => (int)($toBillRow['cnt'] ?? 0),
            'buckets'            => $buckets,
            'open_po_count'      => (int)($openPoRow['cnt'] ?? 0),
            'open_po_commitment' => round((float)($openPoRow['tot'] ?? 0), 2),
            'by_vendor'          => array_values($byVendor),
            'rows'               => $rows,
        ];
    }

    public static function listExpenses(mysqli $conn, string $fromDate = '', string $toDate = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_expenses')) {
            return ['rows' => [], 'total_paid' => 0.0, 'total_unpaid' => 0.0];
        }
        $where = ['is_deleted = 0'];
        $types = '';
        $params = [];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($fromDate))) {
            $where[] = 'expense_date >= ?';
            $types .= 's';
            $params[] = trim($fromDate);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($toDate))) {
            $where[] = 'expense_date <= ?';
            $types .= 's';
            $params[] = trim($toDate);
        }
        $rows = Connection::fetchAll(
            $conn,
            'SELECT * FROM erp_expenses WHERE ' . implode(' AND ', $where) . ' ORDER BY expense_date DESC, expense_id DESC LIMIT 500',
            $types,
            $params
        );
        $paid = 0.0;
        $unpaid = 0.0;
        foreach ($rows as $r) {
            if (strcasecmp((string)$r['status'], 'Paid') === 0) {
                $paid = round($paid + (float)$r['amount'], 2);
            } else {
                $unpaid = round($unpaid + (float)$r['amount'], 2);
            }
        }
        return ['rows' => $rows, 'total_paid' => $paid, 'total_unpaid' => $unpaid];
    }

    public static function saveExpense(mysqli $conn, array $input): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $id = (int)($input['expense_id'] ?? 0);
        $expDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($input['expense_date'] ?? ''))) ? trim((string)$input['expense_date']) : date('Y-m-d');
        $cat = trim((string)($input['category'] ?? 'Other Operating')) ?: 'Other Operating';
        $desc = trim((string)($input['description'] ?? ''));
        if ($desc === '') {
            throw new \InvalidArgumentException('Expense description is required.');
        }
        $amount = round(max(0.0, (float)($input['amount'] ?? 0)), 2);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Expense amount must be greater than zero.');
        }
        $status = strcasecmp((string)($input['status'] ?? 'Paid'), 'Unpaid') === 0 ? 'Unpaid' : 'Paid';
        $dueDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($input['due_date'] ?? ''))) ? trim((string)$input['due_date']) : $expDate;
        $paidDate = ($status === 'Paid')
            ? (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($input['paid_date'] ?? ''))) ? trim((string)$input['paid_date']) : $expDate)
            : null;
        $vendorId = !empty($input['vendor_id']) ? (int)$input['vendor_id'] : null;
        $vendorName = trim((string)($input['vendor_name'] ?? ''));
        $method = trim((string)($input['payment_method'] ?? 'ACH'));
        $refNo = trim((string)($input['reference_no'] ?? ''));
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

        if ($id > 0) {
            Connection::execute(
                $conn,
                'UPDATE erp_expenses SET expense_date = ?, category = ?, vendor_id = ?, vendor_name = ?, description = ?, amount = ?, status = ?, due_date = ?, paid_date = ?, payment_method = ?, reference_no = ? WHERE expense_id = ?',
                'ssissssssssi',
                [$expDate, $cat, $vendorId, $vendorName, $desc, $amount, $status, $dueDate, $paidDate, $method, $refNo, $id]
            );
        } else {
            $id = Connection::insert(
                $conn,
                'INSERT INTO erp_expenses (expense_date, category, vendor_id, vendor_name, description, amount, status, due_date, paid_date, payment_method, reference_no, created_by, created_by_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'ssissssssssis',
                [$expDate, $cat, $vendorId, $vendorName, $desc, $amount, $status, $dueDate, $paidDate, $method, $refNo, $userId, $actor]
            );
        }

        AuditLogService::writeActivity($conn, "{$actor} saved expense ({$cat}: {$desc}, $" . number_format($amount, 2) . ", {$status}).", 'Expense');
        return Connection::fetchOne($conn, 'SELECT * FROM erp_expenses WHERE expense_id = ? LIMIT 1', 'i', [$id]) ?: [];
    }

    public static function deleteExpense(mysqli $conn, int $id): bool
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($id <= 0) {
            throw new \InvalidArgumentException('Invalid Expense ID.');
        }
        $row = Connection::fetchOne($conn, 'SELECT * FROM erp_expenses WHERE expense_id = ? LIMIT 1', 'i', [$id]);
        Connection::execute($conn, 'UPDATE erp_expenses SET is_deleted = 1 WHERE expense_id = ?', 'i', [$id]);
        if ($row) {
            RecycleBinService::recordDeletion(
                $conn,
                'expense',
                $id,
                trim((string)($row['description'] ?? '')) ?: "Expense #{$id}",
                [
                    'Category' => $row['category'] ?? '',
                    'Vendor'   => $row['vendor_name'] ?? '',
                    'Amount'   => isset($row['amount']) ? '$' . number_format((float)$row['amount'], 2) : '',
                    'Date'     => $row['expense_date'] ?? '',
                    'Status'   => $row['status'] ?? '',
                ]
            );
        }
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} deleted expense #{$id}.", 'Expense');
        return true;
    }

    public static function listCashAdjustments(mysqli $conn): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_cash_adjustments')) {
            return [];
        }
        return Connection::fetchAll($conn, 'SELECT * FROM erp_cash_adjustments WHERE is_deleted = 0 ORDER BY adj_date DESC, adj_id DESC LIMIT 300');
    }

    public static function saveCashAdjustment(mysqli $conn, array $input): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $adjDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($input['adj_date'] ?? ''))) ? trim((string)$input['adj_date']) : date('Y-m-d');
        $type = trim((string)($input['entry_type'] ?? 'Opening Cash'));
        $label = trim((string)($input['label'] ?? ''));
        if ($label === '') {
            throw new \InvalidArgumentException('Adjustment description / label is required.');
        }
        $amount = round((float)($input['amount'] ?? 0), 2);
        if (abs($amount) < 0.005) {
            throw new \InvalidArgumentException('Amount must be non-zero.');
        }
        $bucket = trim((string)($input['account_bucket'] ?? ''));
        if (!in_array($bucket, ['Asset', 'Liability', 'Equity'], true)) {
            if ($type === 'Fixed / Other Asset') {
                $bucket = 'Asset';
            } elseif (in_array($type, ['Loan / Financing In', 'Loan Repayment Out', 'Other Liability'], true)) {
                $bucket = 'Liability';
            } else {
                $bucket = 'Equity';
            }
        }
        $cashImpact = isset($input['cash_impact']) && is_numeric($input['cash_impact'])
            ? round((float)$input['cash_impact'], 2)
            : self::deriveDefaultCashImpact($type, $amount);
        $notes = trim((string)($input['notes'] ?? ''));
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

        $id = Connection::insert(
            $conn,
            'INSERT INTO erp_cash_adjustments (adj_date, entry_type, account_bucket, label, amount, cash_impact, notes, created_by, created_by_name)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'ssssddsis',
            [$adjDate, $type, $bucket, $label, $amount, $cashImpact, $notes, $userId, $actor]
        );
        AuditLogService::writeActivity($conn, "{$actor} recorded cash/balance adjustment ({$type}: {$label}, $" . number_format($amount, 2) . ').', 'Accounting Setup');
        return Connection::fetchOne($conn, 'SELECT * FROM erp_cash_adjustments WHERE adj_id = ? LIMIT 1', 'i', [$id]) ?: [];
    }

    public static function deleteCashAdjustment(mysqli $conn, int $id): bool
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($id <= 0) {
            throw new \InvalidArgumentException('Invalid adjustment ID.');
        }
        $row = Connection::fetchOne($conn, 'SELECT * FROM erp_cash_adjustments WHERE adj_id = ? LIMIT 1', 'i', [$id]);
        Connection::execute($conn, 'UPDATE erp_cash_adjustments SET is_deleted = 1 WHERE adj_id = ?', 'i', [$id]);
        if ($row) {
            RecycleBinService::recordDeletion(
                $conn,
                'cash_adjustment',
                $id,
                trim((string)($row['label'] ?? '')) ?: "Adjustment #{$id}",
                [
                    'Type'   => $row['entry_type'] ?? '',
                    'Bucket' => $row['account_bucket'] ?? '',
                    'Amount' => isset($row['amount']) ? '$' . number_format((float)$row['amount'], 2) : '',
                    'Date'   => $row['adj_date'] ?? '',
                ]
            );
        }
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} deleted cash/balance adjustment #{$id}.", 'Accounting Setup');
        return true;
    }

    /**
     * Profit & Loss Statement over [fromDate, toDate].
     */
    public static function getProfitAndLoss(mysqli $conn, string $fromDate = '', string $toDate = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        [$from, $to] = self::resolveDateRange($fromDate, $toDate);

        $inc = self::getIncomeBreakdown($conn, $from, $to);
        $netRevenue = (float)$inc['net_revenue'];
        $itemCogs = (float)$inc['cogs_total'];

        $billedPurchases = 0.0;
        if (Connection::tableExists($conn, 'erp_receiving_notes')) {
            $purRow = Connection::fetchOne(
                $conn,
                "SELECT COALESCE(SUM(total_amount), 0) AS tot FROM erp_receiving_notes WHERE receive_date >= ? AND receive_date <= ?",
                'ss',
                [$from, $to]
            );
            $billedPurchases = round((float)($purRow['tot'] ?? 0), 2);
        }
        $effectiveCogs = ($itemCogs > 0.004) ? $itemCogs : $billedPurchases;
        $cogsMethodNote = ($itemCogs > 0.004)
            ? 'Computed from sold invoice items × catalog Unit Cost'
            : ($billedPurchases > 0.004 ? 'Estimated from Receiving Notes (no catalog Unit Cost entered yet)' : 'No product costs or purchases recorded in period');

        $grossProfit = round($netRevenue - $effectiveCogs, 2);

        $expensesByCat = [];
        $totalOpEx = 0.0;
        if (Connection::tableExists($conn, 'erp_expenses')) {
            foreach (Connection::fetchAll(
                $conn,
                "SELECT category, SUM(amount) AS tot, COUNT(*) AS cnt
                 FROM erp_expenses
                 WHERE is_deleted = 0 AND expense_date >= ? AND expense_date <= ?
                 GROUP BY category
                 ORDER BY tot DESC",
                'ss',
                [$from, $to]
            ) as $ex) {
                $amt = round((float)$ex['tot'], 2);
                $totalOpEx = round($totalOpEx + $amt, 2);
                $expensesByCat[] = [
                    'category' => (string)$ex['category'],
                    'count'    => (int)$ex['cnt'],
                    'amount'   => $amt,
                ];
            }
        }

        $netProfit = round($grossProfit - $totalOpEx, 2);

        return [
            'from_date'          => $from,
            'to_date'            => $to,
            'gross_sales'        => round((float)$inc['gross_billed'] + (float)$inc['discounts'], 2),
            'sales_discounts'    => (float)$inc['discounts'],
            'credit_memos'       => (float)$inc['credit_memos'],
            'net_revenue'        => $netRevenue,
            'cogs_amount'        => $effectiveCogs,
            'cogs_item_level'    => $itemCogs,
            'cogs_purchases'     => $billedPurchases,
            'cogs_method_note'   => $cogsMethodNote,
            'gross_profit'       => $grossProfit,
            'gross_margin_pct'   => $netRevenue > 0.004 ? round(($grossProfit / $netRevenue) * 100, 2) : 0.0,
            'expenses_by_cat'    => $expensesByCat,
            'total_expenses'     => $totalOpEx,
            'net_profit'         => $netProfit,
            'net_margin_pct'     => $netRevenue > 0.004 ? round(($netProfit / $netRevenue) * 100, 2) : 0.0,
        ];
    }

    /**
     * Cash Flow Statement over [fromDate, toDate].
     */
    public static function getCashFlowStatement(mysqli $conn, string $fromDate = '', string $toDate = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        [$from, $to] = self::resolveDateRange($fromDate, $toDate);

        $dayBeforeFrom = date('Y-m-d', strtotime($from . ' -1 day'));
        $openingCash = self::computeEndingCashAt($conn, $dayBeforeFrom);

        $customerCashIn = self::sumCollectedPayments($conn, $from, $to);
        $vendorPaidOut = self::sumPaidVendorBills($conn, $from, $to);
        $expensePaidOut = self::sumPaidExpenses($conn, $from, $to);
        $netOperating = round($customerCashIn - $vendorPaidOut - $expensePaidOut, 2);

        $investingNet = 0.0;
        $financingNet = 0.0;
        $adjustmentRows = [];
        if (Connection::tableExists($conn, 'erp_cash_adjustments')) {
            foreach (Connection::fetchAll(
                $conn,
                'SELECT * FROM erp_cash_adjustments WHERE is_deleted = 0 AND adj_date >= ? AND adj_date <= ? ORDER BY adj_date ASC',
                'ss',
                [$from, $to]
            ) as $adj) {
                $ci = round((float)$adj['cash_impact'], 2);
                if ($adj['entry_type'] === 'Fixed / Other Asset') {
                    $investingNet = round($investingNet + $ci, 2);
                } else {
                    $financingNet = round($financingNet + $ci, 2);
                }
                $adjustmentRows[] = $adj;
            }
        }

        $netCashChange = round($netOperating + $investingNet + $financingNet, 2);
        $endingCash = round($openingCash + $netCashChange, 2);

        return [
            'from_date'          => $from,
            'to_date'            => $to,
            'opening_cash'       => $openingCash,
            'customer_cash_in'   => $customerCashIn,
            'vendor_cash_out'    => $vendorPaidOut,
            'expense_cash_out'   => $expensePaidOut,
            'net_operating_cash' => $netOperating,
            'investing_net'      => $investingNet,
            'financing_net'      => $financingNet,
            'net_cash_change'    => $netCashChange,
            'ending_cash'        => $endingCash,
            'adjustments'        => $adjustmentRows,
        ];
    }

    /**
     * Balance Sheet snapshot as of $asOfDate.
     */
    public static function getBalanceSheet(mysqli $conn, string $asOfDate = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $asOf = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($asOfDate)) ? trim($asOfDate) : date('Y-m-d');

        // ASSETS
        $cashAsset = self::computeEndingCashAt($conn, $asOf);
        $arTotal = self::computeOpenAccountsReceivableAsOf($conn, $asOf);

        $inventoryAsset = 0.0;
        if (Connection::tableExists($conn, 'products') && Connection::columnExists($conn, 'products', 'unit_cost') && Connection::columnExists($conn, 'products', 'stock_qty')) {
            $invRow = Connection::fetchOne(
                $conn,
                'SELECT COALESCE(SUM(GREATEST(0, stock_qty) * GREATEST(0, unit_cost)), 0) AS val FROM products'
            );
            $inventoryAsset = round((float)($invRow['val'] ?? 0), 2);
        }

        $otherAssets = 0.0;
        $otherLiabilities = 0.0;
        $capitalEquity = 0.0;
        if (Connection::tableExists($conn, 'erp_cash_adjustments')) {
            foreach (Connection::fetchAll(
                $conn,
                'SELECT entry_type, account_bucket, amount FROM erp_cash_adjustments WHERE is_deleted = 0 AND adj_date <= ?',
                's',
                [$asOf]
            ) as $adj) {
                $amt = round((float)$adj['amount'], 2);
                if ($adj['account_bucket'] === 'Asset' && $adj['entry_type'] !== 'Opening Cash') {
                    $otherAssets = round($otherAssets + $amt, 2);
                } elseif ($adj['account_bucket'] === 'Liability') {
                    $sign = ($adj['entry_type'] === 'Loan Repayment Out') ? -1 : 1;
                    $otherLiabilities = round($otherLiabilities + ($sign * $amt), 2);
                } elseif ($adj['account_bucket'] === 'Equity') {
                    $sign = ($adj['entry_type'] === 'Owner Draw') ? -1 : 1;
                    $capitalEquity = round($capitalEquity + ($sign * $amt), 2);
                }
            }
        }

        $totalAssets = round($cashAsset + $arTotal + $inventoryAsset + $otherAssets, 2);

        // LIABILITIES
        $apRow = (Connection::tableExists($conn, 'erp_receiving_notes') && Connection::columnExists($conn, 'erp_receiving_notes', 'payment_status'))
            ? Connection::fetchOne(
                $conn,
                "SELECT COALESCE(SUM(GREATEST(0, total_amount - amount_paid)), 0) AS ap FROM erp_receiving_notes WHERE receive_date <= ? AND payment_status IN ('Unpaid', 'Partial')",
                's',
                [$asOf]
            )
            : ['ap' => 0];
        $apTotal = round((float)($apRow['ap'] ?? 0), 2);

        $unpaidExpRow = Connection::tableExists($conn, 'erp_expenses')
            ? Connection::fetchOne($conn, "SELECT COALESCE(SUM(amount), 0) AS ue FROM erp_expenses WHERE is_deleted = 0 AND status = 'Unpaid' AND expense_date <= ?", 's', [$asOf])
            : ['ue' => 0];
        $unpaidExpenses = round((float)($unpaidExpRow['ue'] ?? 0), 2);

        $storeCreditLiab = 0.0;
        if (Connection::tableExists($conn, 'credit_memo') && Connection::columnExists($conn, 'credit_memo', 'remaining_credit')) {
            $scRow = Connection::fetchOne(
                $conn,
                "SELECT COALESCE(SUM(remaining_credit), 0) AS sc FROM credit_memo WHERE status IN ('Available', 'Partially Applied') AND date <= ?",
                's',
                [$asOf]
            );
            $storeCreditLiab = round((float)($scRow['sc'] ?? 0), 2);
        }

        $totalLiabilities = round($apTotal + $unpaidExpenses + $storeCreditLiab + $otherLiabilities, 2);

        // EQUITY (Retained / Cumulative Net Earnings + Capital)
        $allTimePnl = self::getProfitAndLoss($conn, '2000-01-01', $asOf);
        $retainedEarnings = round((float)$allTimePnl['net_profit'], 2);
        $totalEquity = round($capitalEquity + $retainedEarnings, 2);
        $liabPlusEquity = round($totalLiabilities + $totalEquity, 2);
        $unreconciledDiff = round($totalAssets - $liabPlusEquity, 2);

        return [
            'as_of_date' => $asOf,
            'assets'     => [
                'cash_and_bank'       => $cashAsset,
                'accounts_receivable' => $arTotal,
                'inventory_on_hand'   => $inventoryAsset,
                'other_assets'        => $otherAssets,
                'total_assets'        => $totalAssets,
            ],
            'liabilities' => [
                'accounts_payable'      => $apTotal,
                'unpaid_expenses'       => $unpaidExpenses,
                'customer_store_credit' => $storeCreditLiab,
                'other_liabilities'     => $otherLiabilities,
                'total_liabilities'     => $totalLiabilities,
            ],
            'equity' => [
                'capital_and_draws' => $capitalEquity,
                'retained_earnings' => $retainedEarnings,
                'total_equity'      => $totalEquity,
            ],
            'total_liabilities_and_equity' => $liabPlusEquity,
            'balance_difference'           => $unreconciledDiff,
        ];
    }

    private static function resolveDateRange(string $fromDate, string $toDate): array
    {
        $tz = new \DateTimeZone('America/New_York');
        $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($toDate)) ? trim($toDate) : $today;
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($fromDate)) ? trim($fromDate) : (substr($to, 0, 7) . '-01');
        if ($from > $to) {
            $from = $to;
        }
        return [$from, $to];
    }

    private static function deriveDefaultCashImpact(string $type, float $amount): float
    {
        if (in_array($type, ['Owner Draw', 'Loan Repayment Out', 'Fixed / Other Asset'], true)) {
            return -abs($amount);
        }
        if ($type === 'Other Liability') {
            return 0.0;
        }
        return abs($amount);
    }

    private static function sumCollectedPayments(mysqli $conn, string $from, string $to): float
    {
        if (!Connection::tableExists($conn, 'process_tracker')) {
            return 0.0;
        }
        $list = "'" . implode("','", InvoiceSyncService::COLLECTED_STATUSES) . "'";
        $row = Connection::fetchOne(
            $conn,
            "SELECT COALESCE(SUM(processed_amount), 0) AS tot FROM process_tracker
             WHERE UPPER(TRIM(COALESCE(status, ''))) IN ({$list})
               AND date IS NOT NULL AND DATE(date) >= ? AND DATE(date) <= ?",
            'ss',
            [$from, $to]
        );
        return round((float)($row['tot'] ?? 0), 2);
    }

    private static function sumPaidVendorBills(mysqli $conn, string $from, string $to): float
    {
        if (!Connection::tableExists($conn, 'erp_receiving_notes') || !Connection::columnExists($conn, 'erp_receiving_notes', 'payment_status')) {
            return 0.0;
        }
        $row = Connection::fetchOne(
            $conn,
            "SELECT COALESCE(SUM(amount_paid), 0) AS tot FROM erp_receiving_notes
             WHERE payment_status IN ('Paid', 'Partial')
               AND COALESCE(paid_date, receive_date) >= ? AND COALESCE(paid_date, receive_date) <= ?",
            'ss',
            [$from, $to]
        );
        return round((float)($row['tot'] ?? 0), 2);
    }

    private static function sumPaidExpenses(mysqli $conn, string $from, string $to): float
    {
        if (!Connection::tableExists($conn, 'erp_expenses')) {
            return 0.0;
        }
        $row = Connection::fetchOne(
            $conn,
            "SELECT COALESCE(SUM(amount), 0) AS tot FROM erp_expenses
             WHERE is_deleted = 0 AND status = 'Paid'
               AND COALESCE(paid_date, expense_date) >= ? AND COALESCE(paid_date, expense_date) <= ?",
            'ss',
            [$from, $to]
        );
        return round((float)($row['tot'] ?? 0), 2);
    }

    private static function computeEndingCashAt(mysqli $conn, string $asOfDate): float
    {
        $in = self::sumCollectedPayments($conn, '2000-01-01', $asOfDate);
        $vendorOut = self::sumPaidVendorBills($conn, '2000-01-01', $asOfDate);
        $expOut = self::sumPaidExpenses($conn, '2000-01-01', $asOfDate);
        $adj = 0.0;
        if (Connection::tableExists($conn, 'erp_cash_adjustments')) {
            $row = Connection::fetchOne(
                $conn,
                'SELECT COALESCE(SUM(cash_impact), 0) AS tot FROM erp_cash_adjustments WHERE is_deleted = 0 AND adj_date <= ?',
                's',
                [$asOfDate]
            );
            $adj = round((float)($row['tot'] ?? 0), 2);
        }
        return round($in - $vendorOut - $expOut + $adj, 2);
    }

    private static function computeOpenAccountsReceivableAsOf(mysqli $conn, string $asOfDate): float
    {
        require_once MDASH_BACKEND_ROOT . '/services/AgingReportService.php';
        agingSyncMysqlTimezone($conn);

        $parsedAsOf = agingParseDate($asOfDate) ?? agingGetToday();
        $cleanAsOf = $parsedAsOf->format('Y-m-d');
        $targetMonth = substr($cleanAsOf, 0, 7);

        $inputs = agingFetchLiveInputsFromDb($conn);
        $report = agingBuildMonthlyReportData(
            $inputs['customers'],
            $inputs['invoices'],
            $inputs['payments'],
            $targetMonth,
            $cleanAsOf,
            $parsedAsOf,
            [],
            agingGetDefaultAsOfDay($conn),
            $inputs['file_map'] ?? [],
            $cleanAsOf,
            null,
            $inputs['credit_memos'] ?? [],
            $inputs['credit_applications'] ?? []
        );

        return round((float)($report['grand_totals']['balance'] ?? 0.0), 2);
    }
}
