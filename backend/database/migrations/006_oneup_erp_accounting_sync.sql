-- MDash & OneUp ERP Extension Migration 005 (Idempotent / MariaDB-safe)
-- Unifies OneUp ERP Invoices, Main Tracker, Process Tracker, Transactions, Credit Memos,
-- Purchasing Payables, Product Unit Cost, Operating Expenses, and Cash Adjustments.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

-- 1. ERP Invoices: partial payments, applied credits, balance due, cancellation & tracker link
ALTER TABLE `erp_invoices`
    ADD COLUMN IF NOT EXISTS `main_tracker_id` INT NULL AFTER `source_so_code`,
    ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`,
    ADD COLUMN IF NOT EXISTS `credit_applied` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `amount_paid`,
    ADD COLUMN IF NOT EXISTS `balance_due` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `credit_applied`,
    ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(60) NULL AFTER `status`,
    ADD COLUMN IF NOT EXISTS `paid_at` DATETIME NULL AFTER `payment_method`,
    ADD COLUMN IF NOT EXISTS `cancelled_by` INT NULL AFTER `updated_at`,
    ADD COLUMN IF NOT EXISTS `cancelled_by_name` VARCHAR(150) NULL AFTER `cancelled_by`,
    ADD COLUMN IF NOT EXISTS `cancelled_at` DATETIME NULL AFTER `cancelled_by_name`,
    ADD COLUMN IF NOT EXISTS `cancellation_reason` TEXT NULL AFTER `cancelled_at`;

UPDATE `erp_invoices`
SET `amount_paid` = CASE WHEN LOWER(COALESCE(`status`, '')) = 'paid' THEN `total_amount` ELSE `amount_paid` END,
    `balance_due` = CASE
        WHEN LOWER(COALESCE(`status`, '')) IN ('paid', 'cancelled') THEN 0.00
        ELSE GREATEST(0.00, `total_amount` - `amount_paid` - `credit_applied`)
    END
WHERE `total_amount` >= 0.00;

-- 2. ERP Sales Orders: Sales cancellation requests & synced cancellation audit
ALTER TABLE `erp_sales_orders`
    ADD COLUMN IF NOT EXISTS `cancel_request_status` VARCHAR(30) NULL AFTER `verification_notes`,
    ADD COLUMN IF NOT EXISTS `cancel_requested_by` INT NULL AFTER `cancel_request_status`,
    ADD COLUMN IF NOT EXISTS `cancel_requested_by_name` VARCHAR(150) NULL AFTER `cancel_requested_by`,
    ADD COLUMN IF NOT EXISTS `cancel_requested_at` DATETIME NULL AFTER `cancel_requested_by_name`,
    ADD COLUMN IF NOT EXISTS `cancel_request_reason` TEXT NULL AFTER `cancel_requested_at`,
    ADD COLUMN IF NOT EXISTS `cancelled_by` INT NULL AFTER `cancel_request_reason`,
    ADD COLUMN IF NOT EXISTS `cancelled_by_name` VARCHAR(150) NULL AFTER `cancelled_by`,
    ADD COLUMN IF NOT EXISTS `cancelled_at` DATETIME NULL AFTER `cancelled_by_name`,
    ADD COLUMN IF NOT EXISTS `cancellation_reason` TEXT NULL AFTER `cancelled_at`;

-- 3. Trackers & Transactions: bi-directional ERP link & void/revert audit trail
ALTER TABLE `mgp_maintracker`
    ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `customerID`,
    ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(20,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`,
    ADD COLUMN IF NOT EXISTS `credit_applied` DECIMAL(20,2) NOT NULL DEFAULT 0.00 AFTER `amount_paid`,
    ADD COLUMN IF NOT EXISTS `balance_due` DECIMAL(20,2) NULL AFTER `credit_applied`;

ALTER TABLE `process_tracker`
    ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `customer_id`,
    ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(60) NULL AFTER `authorization_form`,
    ADD COLUMN IF NOT EXISTS `revert_reason` VARCHAR(255) NULL AFTER `notes`,
    ADD COLUMN IF NOT EXISTS `reverted_by` VARCHAR(150) NULL AFTER `revert_reason`,
    ADD COLUMN IF NOT EXISTS `reverted_at` DATETIME NULL AFTER `reverted_by`;

ALTER TABLE `transaction`
    ADD COLUMN IF NOT EXISTS `proc_trackerid` INT NULL AFTER `customer_id`,
    ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `proc_trackerid`,
    ADD COLUMN IF NOT EXISTS `void_reason` VARCHAR(255) NULL AFTER `ar_comment`,
    ADD COLUMN IF NOT EXISTS `voided_by` VARCHAR(150) NULL AFTER `void_reason`,
    ADD COLUMN IF NOT EXISTS `voided_at` DATETIME NULL AFTER `voided_by`;

-- 4. Credit Memos: reasons, no-refund store credit state & invoice link
ALTER TABLE `credit_memo`
    ADD COLUMN IF NOT EXISTS `source_invoice_id` INT NULL AFTER `customer_id`,
    ADD COLUMN IF NOT EXISTS `source_invoice_no` VARCHAR(60) NULL AFTER `source_invoice_id`,
    ADD COLUMN IF NOT EXISTS `source_main_tracker_id` INT NULL AFTER `source_invoice_no`,
    ADD COLUMN IF NOT EXISTS `applied_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `balance_credit`,
    ADD COLUMN IF NOT EXISTS `remaining_credit` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `applied_amount`,
    ADD COLUMN IF NOT EXISTS `status` VARCHAR(30) NOT NULL DEFAULT 'Legacy' AFTER `remaining_credit`,
    ADD COLUMN IF NOT EXISTS `reason` VARCHAR(120) NOT NULL DEFAULT 'Damaged Items' AFTER `status`,
    ADD COLUMN IF NOT EXISTS `notes` TEXT NULL AFTER `reason`;

-- 5. Credit Memo Applications Ledger (Direct Unpaid Invoice Link & Store Credit Carry-Over)
CREATE TABLE IF NOT EXISTS `erp_credit_memo_applications` (
    `app_id` INT AUTO_INCREMENT PRIMARY KEY,
    `creditmemo_id` INT NOT NULL,
    `customer_id` INT NOT NULL DEFAULT 0,
    `target_type` VARCHAR(30) NOT NULL DEFAULT 'ERP_INVOICE',
    `erp_invoice_id` INT NULL,
    `mgptracker_id` INT NULL,
    `invoice_no` VARCHAR(60) NOT NULL,
    `applied_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `application_type` VARCHAR(40) NOT NULL DEFAULT 'Direct Invoice Credit',
    `notes` TEXT NULL,
    `applied_by` INT NULL,
    `applied_by_name` VARCHAR(150) NULL,
    `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_reversed` TINYINT(1) NOT NULL DEFAULT 0,
    `reversed_by` VARCHAR(150) NULL,
    `reversed_at` DATETIME NULL,
    `reverse_reason` VARCHAR(255) NULL,
    INDEX `idx_cm_app_cm` (`creditmemo_id`),
    INDEX `idx_cm_app_cust` (`customer_id`),
    INDEX `idx_cm_app_inv` (`erp_invoice_id`),
    INDEX `idx_cm_app_mt` (`mgptracker_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 6. Purchasing Payables (Vendor Bill Due Dates & Paid Settlement)
ALTER TABLE `erp_receiving_notes`
    ADD COLUMN IF NOT EXISTS `payment_terms` VARCHAR(100) NULL AFTER `receive_date`,
    ADD COLUMN IF NOT EXISTS `due_date` DATE NULL AFTER `payment_terms`,
    ADD COLUMN IF NOT EXISTS `payment_status` VARCHAR(30) NOT NULL DEFAULT 'Unpaid' AFTER `status`,
    ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`,
    ADD COLUMN IF NOT EXISTS `paid_date` DATE NULL AFTER `payment_status`,
    ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(60) NULL AFTER `paid_date`,
    ADD COLUMN IF NOT EXISTS `payment_ref` VARCHAR(120) NULL AFTER `payment_method`,
    ADD COLUMN IF NOT EXISTS `paid_by` INT NULL AFTER `payment_ref`,
    ADD COLUMN IF NOT EXISTS `paid_by_name` VARCHAR(150) NULL AFTER `paid_by`;

UPDATE `erp_receiving_notes` rn
LEFT JOIN `erp_purchase_orders` po ON po.po_id = rn.po_id
SET rn.payment_terms = COALESCE(rn.payment_terms, po.payment_terms, 'Due on receipt'),
    rn.due_date = COALESCE(
        rn.due_date,
        CASE
            WHEN UPPER(COALESCE(rn.payment_terms, po.payment_terms, '')) LIKE '%15%' THEN DATE_ADD(rn.receive_date, INTERVAL 15 DAY)
            WHEN UPPER(COALESCE(rn.payment_terms, po.payment_terms, '')) LIKE '%10%' THEN DATE_ADD(rn.receive_date, INTERVAL 10 DAY)
            WHEN UPPER(COALESCE(rn.payment_terms, po.payment_terms, '')) LIKE '%30%' THEN DATE_ADD(rn.receive_date, INTERVAL 30 DAY)
            WHEN UPPER(COALESCE(rn.payment_terms, po.payment_terms, '')) LIKE '%RECEIPT%'
              OR UPPER(COALESCE(rn.payment_terms, po.payment_terms, '')) LIKE '%COD%' THEN rn.receive_date
            ELSE DATE_ADD(rn.receive_date, INTERVAL 30 DAY)
        END
    )
WHERE rn.due_date IS NULL;

-- 7. Catalog Product Unit Cost & Stock Columns
ALTER TABLE `products`
    ADD COLUMN IF NOT EXISTS `unit_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `final_price`,
    ADD COLUMN IF NOT EXISTS `stock_qty` INT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `default_location` VARCHAR(120) NULL DEFAULT 'MAIN WAREHOUSE';

-- 8. Lightweight Accounting Inputs: Operating Expenses & Opening Cash / Balance Sheet Adjustments
CREATE TABLE IF NOT EXISTS `erp_expenses` (
    `expense_id` INT AUTO_INCREMENT PRIMARY KEY,
    `expense_date` DATE NOT NULL,
    `category` VARCHAR(80) NOT NULL,
    `vendor_id` INT NULL,
    `vendor_name` VARCHAR(255) NULL,
    `description` VARCHAR(255) NOT NULL,
    `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `status` VARCHAR(30) NOT NULL DEFAULT 'Paid',
    `due_date` DATE NULL,
    `paid_date` DATE NULL,
    `payment_method` VARCHAR(60) NULL,
    `reference_no` VARCHAR(100) NULL,
    `created_by` INT NULL,
    `created_by_name` VARCHAR(150) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
    INDEX `idx_exp_date` (`expense_date`),
    INDEX `idx_exp_cat` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `erp_cash_adjustments` (
    `adj_id` INT AUTO_INCREMENT PRIMARY KEY,
    `adj_date` DATE NOT NULL,
    `entry_type` VARCHAR(40) NOT NULL,
    `account_bucket` VARCHAR(60) NOT NULL,
    `label` VARCHAR(255) NOT NULL,
    `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `cash_impact` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `notes` TEXT NULL,
    `created_by` INT NULL,
    `created_by_name` VARCHAR(150) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
    INDEX `idx_cash_adj_date` (`adj_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
