-- =====================================================================
-- Stage 4 — Read-Only Post-Reconciliation Verification Queries
-- Run before and after executing Stages 1-3 to confirm expected deltas.
-- =====================================================================

-- 1. Check process_tracker status distribution
SELECT UPPER(TRIM(COALESCE(status, ''))) AS pt_status, COUNT(*) AS cnt, ROUND(SUM(processed_amount), 2) AS total_amt
FROM process_tracker
GROUP BY UPPER(TRIM(COALESCE(status, '')))
ORDER BY cnt DESC;

-- 2. Verify #CINV-4606 across all 4 tables (should show only row 1207 active, customerID=238, PT 431 PAID)
SELECT mgptracker_id, customerID, erp_invoice_id, account_name, inv_no, total_amount, amount_paid, balance_due, payment_status, is_deleted
FROM mgp_maintracker WHERE inv_no LIKE '%4606%';

SELECT erp_invoice_id, invoice_no, customer_id, main_tracker_id, total_amount, amount_paid, balance_due, status
FROM erp_invoices WHERE invoice_no LIKE '%4606%';

SELECT proc_trackerid, customer_id, erp_invoice_id, date, pharmacy_name, inv_number, processed_amount, trans_number, status
FROM process_tracker WHERE proc_trackerid = 431 OR inv_number LIKE '%4606%';

SELECT trans_id, customer_id, proc_trackerid, erp_invoice_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, customer_name
FROM `transaction` WHERE trans_id = 3343;

-- 3. Verify zero duplicate idempotency keys or RECON_TX_ inserts count
SELECT COUNT(*) AS inserted_from_tx_backfill
FROM process_tracker
WHERE idempotency_key LIKE 'RECON_TX_%';

-- 4. Count remaining active mgp_maintracker PAID rows with NO collected process_tracker match by normalized inv_no
SELECT COUNT(*) AS remaining_paid_mt_without_collected_pt,
       ROUND(SUM(m.total_amount), 2) AS remaining_amt
FROM mgp_maintracker m
WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
  AND UPPER(TRIM(COALESCE(m.payment_status, ''))) IN ('PAID', 'COMPLETED', 'WEBSITE PAID', 'PAYLINK PAID', 'PAID IN ONE UP')
  AND NOT EXISTS (
      SELECT 1 FROM process_tracker p
      WHERE UPPER(TRIM(COALESCE(p.status, ''))) IN ('PAID', 'COMPLETED', 'WEBSITE PAID', 'PAYLINK PAID', 'PAID IN ONE UP')
        AND REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(p.inv_number))), ' ', '') =
            REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(m.inv_no))), ' ', '')
  );

-- 5. Count remaining blank-inv Pending rows in process_tracker
SELECT COUNT(*) AS remaining_blank_pending_pt
FROM process_tracker
WHERE TRIM(COALESCE(inv_number, '')) IN ('', '0', 'PENDING', 'N/A')
  AND UPPER(TRIM(COALESCE(status, ''))) = 'PENDING';
