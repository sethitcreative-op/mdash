# Aging Report Data Reconciliation Package

Generated from `u416162286_mdash_test2 (1).sql` on `2026-12-29` using the live Aging engine (`agingBuildMonthlyReportData()` for `2026-12`, `as_of_date = 2026-12-31`).

> **Important:** Always take a full database backup before executing any SQL script in staging or production. These scripts keep the strict `agingIsCollectedPaymentStatus()` rule intact and do **not** modify any PHP/React code.

## Files in This Folder

| File | Purpose | Count / Amount |
|---|---|---:|
| `00_reconciliation_review.csv` | Full review sheet of every mismatched invoice (`PAID` in `mgp_maintracker` / `erp_invoices`, open in Dec 2026 Aging) | 5,609 invoices (`$1,726,525.43`) |
| `00_manual_review_only.csv` | Filtered Accounting worklist — **not** auto-updated by any SQL script | 821 invoices (`$265,918.25`) |
| `00_duplicates_review.csv` | All active duplicate `mgp_maintracker` rows (kept vs skipped, `erp_invoices.main_tracker_id` pointer, exact-duplicate flag) | 308 skipped rows (241 exact) |
| `01_tier1_triple_confirmed.sql` | **Stage 1 (Highest Confidence):** `#CINV-4606` duplicate/backtick fix, `process_tracker` rows already `PAID` with name/customer mismatch, and `SENT`/`Pending`/`EMAILED` rows confirmed by `transaction` `SUCCESS` (1:1 exact or combined batch) | 3,232 invoices (`$954,483.41`) |
| `02_tier2_pt_status_sync.sql` | **Stage 2 (High Confidence):** Existing `process_tracker` rows (`SENT`/`Pending`/`WEBSITE`) matching exact pharmacy + exact amount + valid date (no single-invoice `transaction` `SUCCESS` match) | 750 invoices (`$241,411.05`) |
| `03_tier3_blank_pt_and_tx_backfill.sql` | **Stage 3 (Medium Confidence):** Unique blank-`inv_number` `process_tracker` links (265 rows) + idempotent `process_tracker` inserts (`idempotency_key = 'RECON_TX_<trans_id>'`) from unique exact-amount `transaction` `SUCCESS` rows (541 rows) | 806 invoices (`$264,712.72`) |
| `04_verify_after_reconciliation.sql` | Read-only SQL checks before and after Stages 1–3 | — |

## Safe Execution Order

1. **Back up the database** (e.g., `mysqldump`).
2. **Review** `00_reconciliation_review.csv` (pay extra attention to `notes` containing `2026_INVOICE_DOUBLE_CHECK` — 13 auto-tier rows from 2026 are included: 9 in Tier 1 already `PAID` in `process_tracker`, 4 in Tier 3 from unique `transaction` `SUCCESS`).
3. Run `04_verify_after_reconciliation.sql` to record baseline counts.
4. Run `01_tier1_triple_confirmed.sql`, verify the Aging Report and `#CINV-4606`.
5. Run `02_tier2_pt_status_sync.sql`, verify.
6. Run `03_tier3_blank_pt_and_tx_backfill.sql`, verify.
7. Run `04_verify_after_reconciliation.sql` again.
8. Work `00_manual_review_only.csv` manually with Accounting:
   - `NO_PT_ROW_NO_TX` (564 invoices, `$185,317.27`) — verify check/ACH/Zelle/OneUp receipts before recording payment.
   - `PT_PHARMACY_MISMATCH_NEEDS_REVIEW` (161 invoices, `$48,368.44`) — typos/DBA abbreviations (plus genuine mismatches like `CINV-9305` `CEDENOS` vs `ABC PHARMACY-MONTCLAIR`).
   - `TX_AMOUNT_MISMATCH` (35 invoices, `$10,718.03`) & `PT_AMOUNT_MISMATCH` (30 invoices, `$10,265.56`) — partial payments, rounding (e.g. `$0.01`), or combined charges.
   - `PT_ONLY_DECLINED` (11 invoices, `$3,986.88`) — verify if a replacement payment was made off-tracker.
   - `MULTIPLE_BLANK_PT_CANDIDATES` (6), `TX_SUCCESS_MISSING_DATE` (5), `MULTIPLE_TX_SUCCESS_CANDIDATES` (3), `PARTIAL_OR_PRIOR_CREDIT` (3), `PT_OTHER_AMBIGUOUS` (2), `MT_ERP_STATUS_CONFLICT` (1).
9. Review `00_duplicates_review.csv` before soft-deleting any other duplicate `mgp_maintracker` rows (only `#CINV-4606` row `977` is soft-deleted in Stage 1).

## Idempotency & Safety Guarantees

- Every `UPDATE` is guarded by expected prior state (`status = '...'`, `proc_trackerid IS NULL`, `customerID = 0`, `credit_applied = 0.00`).
- Every `INSERT` uses `INSERT IGNORE` with a unique `idempotency_key` (`RECON_TX_<trans_id>`), so re-running never creates duplicate `process_tracker` rows.
- Combined batch `transaction` rows (`trans_sales > invoice_balance`) confirm the `process_tracker` row in Stage 1 **without** overwriting `transaction.proc_trackerid` or `erp_invoice_id`.
- Exact penny matching (`<= $0.004` tolerance) prevents `$0.01` residual balances and phantom overpayments.
