-- MDash Aging Report Audit Remediation Migration (MariaDB / MySQL Idempotent)
-- Addresses Audit Findings F1, F11, F13, F14:
--   1. Snapshot versioning, archive flags (non-destructive reopen), CM & Needs Review freezing
--   2. Non-null unique key enforcement on payment_application (prevents duplicate unapplied rows)
--   3. Missing composite indexes across Aging & OneUp ERP ledger tables

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";
SET NAMES utf8mb4;

-- --------------------------------------------------------
-- 1. Snapshot immutability & non-destructive reopen versioning (F1, F13)
-- --------------------------------------------------------

ALTER TABLE `aging_report_period`
  ADD COLUMN IF NOT EXISTS `snapshot_version` int(11) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS `needs_review_json` longtext DEFAULT NULL;

ALTER TABLE `aging_report_snapshot`
  ADD COLUMN IF NOT EXISTS `snapshot_version` int(11) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `archived_at` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `archived_by` varchar(150) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `credit_memo_total` decimal(15,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `available_store_credit_total` decimal(15,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `net_balance_after_cm` decimal(15,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `credit_memo_count` int(11) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `credit_memos_json` longtext DEFAULT NULL;

ALTER TABLE `aging_report_snapshot_line`
  ADD COLUMN IF NOT EXISTS `snapshot_version` int(11) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `archived_at` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `archived_by` varchar(150) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `credit_applied` decimal(15,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `base_due_date` date DEFAULT NULL;

CREATE INDEX IF NOT EXISTS `idx_snapshot_period_active`
  ON `aging_report_snapshot` (`period_id`, `is_archived`, `pharmacy_name`);

CREATE INDEX IF NOT EXISTS `idx_snapshot_line_period_active`
  ON `aging_report_snapshot_line` (`period_id`, `is_archived`, `id`);

-- --------------------------------------------------------
-- 2. Non-null unique constraint on payment_application (F11)
-- --------------------------------------------------------

ALTER TABLE `payment_application`
  ADD COLUMN IF NOT EXISTS `mgptracker_id_key` int(11) NOT NULL DEFAULT 0 AFTER `mgptracker_id`;

UPDATE `payment_application`
SET `mgptracker_id_key` = COALESCE(`mgptracker_id`, 0)
WHERE `mgptracker_id_key` <> COALESCE(`mgptracker_id`, 0);

DELETE pa1
FROM `payment_application` pa1
INNER JOIN `payment_application` pa2
  ON pa1.`proc_trackerid` = pa2.`proc_trackerid`
 AND pa1.`mgptracker_id_key` = pa2.`mgptracker_id_key`
 AND pa1.`id` < pa2.`id`;

CREATE UNIQUE INDEX IF NOT EXISTS `uk_payment_app_proc_inv_nn`
  ON `payment_application` (`proc_trackerid`, `mgptracker_id_key`);

-- --------------------------------------------------------
-- 3. Performance indexes across core ledger tables (F14)
-- --------------------------------------------------------

ALTER TABLE `credit_memo`
  ADD COLUMN IF NOT EXISTS `applied_amount` decimal(12,2) NOT NULL DEFAULT 0.00 AFTER `balance_credit`,
  ADD COLUMN IF NOT EXISTS `remaining_credit` decimal(12,2) NOT NULL DEFAULT 0.00 AFTER `applied_amount`,
  ADD COLUMN IF NOT EXISTS `status` varchar(30) NOT NULL DEFAULT 'Legacy' AFTER `remaining_credit`;

CREATE INDEX IF NOT EXISTS `idx_proc_date_status`
  ON `process_tracker` (`date`, `status`);

CREATE INDEX IF NOT EXISTS `idx_proc_inv_number`
  ON `process_tracker` (`inv_number`);

CREATE INDEX IF NOT EXISTS `idx_proc_cust_date`
  ON `process_tracker` (`customer_id`, `date`);

CREATE INDEX IF NOT EXISTS `idx_inv_cust_inv_del`
  ON `invoice` (`customerID`, `invoice_no`, `is_deleted`);

CREATE INDEX IF NOT EXISTS `idx_cust_del_name`
  ON `customer` (`is_deleted`, `customer_name`);

CREATE INDEX IF NOT EXISTS `idx_mt_cust_del_date`
  ON `mgp_maintracker` (`customerID`, `is_deleted`, `date`);

CREATE INDEX IF NOT EXISTS `idx_cm_date_status`
  ON `credit_memo` (`date`, `status`);

CREATE INDEX IF NOT EXISTS `idx_cm_app_rev_date`
  ON `erp_credit_memo_applications` (`is_reversed`, `applied_at`);

CREATE INDEX IF NOT EXISTS `idx_erp_inv_date_status`
  ON `erp_invoices` (`invoice_date`, `status`);
