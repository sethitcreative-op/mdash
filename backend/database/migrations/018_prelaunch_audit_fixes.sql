-- MDash & OneUp ERP Migration 018 (Idempotent / MariaDB 10+ & MySQL-safe)
-- Pre-launch audit remediation:
--   1. Widen process_tracker.trans_number to VARCHAR(100) to support alphanumeric wire/ACH/check refs
--   2. Drop unused legacy plaintext-named customer_payment table only when empty
--   3. Conditionally add core relational foreign keys when data is orphan-free

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

-- 1. Support alphanumeric transaction/trace references in process_tracker
ALTER TABLE `process_tracker`
    MODIFY COLUMN `trans_number` VARCHAR(100) NULL DEFAULT NULL;

-- 2. Safely drop unused legacy customer_payment table ONLY when present and empty
SET @has_legacy_cp = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_payment'
);
SET @cp_row_count = 1;
SET @sql_cnt_cp = IF(
    @has_legacy_cp > 0,
    'SELECT COUNT(*) INTO @cp_row_count FROM `customer_payment`',
    'SELECT 0 INTO @cp_row_count'
);
PREPARE stmt_cnt_cp FROM @sql_cnt_cp;
EXECUTE stmt_cnt_cp;
DEALLOCATE PREPARE stmt_cnt_cp;

SET @sql_drop_cp = IF(
    @has_legacy_cp > 0 AND @cp_row_count = 0,
    'DROP TABLE `customer_payment`',
    'SELECT 1'
);
PREPARE stmt_drop_cp FROM @sql_drop_cp;
EXECUTE stmt_drop_cp;
DEALLOCATE PREPARE stmt_drop_cp;

-- 3. Conditional Foreign Keys (only applied if orphan count is 0 and index/constraint missing)
-- 3a. payment.customer_id -> customer.customer_id
SET @fk_pay_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'payment' AND CONSTRAINT_NAME = 'fk_payment_customer'
);
SET @pay_orphans = (
    SELECT COUNT(*) FROM `payment` p
    LEFT JOIN `customer` c ON c.`customer_id` = p.`customer_id`
    WHERE p.`customer_id` IS NOT NULL AND c.`customer_id` IS NULL
);
SET @sql_fk_pay = IF(
    @fk_pay_exists = 0 AND @pay_orphans = 0,
    'ALTER TABLE `payment` ADD CONSTRAINT `fk_payment_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`) ON UPDATE CASCADE ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE stmt_fk_pay FROM @sql_fk_pay;
EXECUTE stmt_fk_pay;
DEALLOCATE PREPARE stmt_fk_pay;

-- 3b. erp_quotes.customer_id -> customer.customer_id
SET @fk_qt_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_quotes' AND CONSTRAINT_NAME = 'fk_erp_quotes_customer'
);
SET @qt_orphans = (
    SELECT COUNT(*) FROM `erp_quotes` q
    LEFT JOIN `customer` c ON c.`customer_id` = q.`customer_id`
    WHERE c.`customer_id` IS NULL
);
SET @sql_fk_qt = IF(
    @fk_qt_exists = 0 AND @qt_orphans = 0,
    'ALTER TABLE `erp_quotes` ADD CONSTRAINT `fk_erp_quotes_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`) ON UPDATE CASCADE ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE stmt_fk_qt FROM @sql_fk_qt;
EXECUTE stmt_fk_qt;
DEALLOCATE PREPARE stmt_fk_qt;

-- 3c. erp_sales_orders.customer_id -> customer.customer_id
SET @fk_so_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_sales_orders' AND CONSTRAINT_NAME = 'fk_erp_so_customer'
);
SET @so_orphans = (
    SELECT COUNT(*) FROM `erp_sales_orders` so
    LEFT JOIN `customer` c ON c.`customer_id` = so.`customer_id`
    WHERE c.`customer_id` IS NULL
);
SET @sql_fk_so = IF(
    @fk_so_exists = 0 AND @so_orphans = 0,
    'ALTER TABLE `erp_sales_orders` ADD CONSTRAINT `fk_erp_so_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`) ON UPDATE CASCADE ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE stmt_fk_so FROM @sql_fk_so;
EXECUTE stmt_fk_so;
DEALLOCATE PREPARE stmt_fk_so;

-- 3d. erp_invoices.customer_id -> customer.customer_id
SET @fk_inv_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_invoices' AND CONSTRAINT_NAME = 'fk_erp_inv_customer'
);
SET @inv_orphans = (
    SELECT COUNT(*) FROM `erp_invoices` i
    LEFT JOIN `customer` c ON c.`customer_id` = i.`customer_id`
    WHERE c.`customer_id` IS NULL
);
SET @sql_fk_inv = IF(
    @fk_inv_exists = 0 AND @inv_orphans = 0,
    'ALTER TABLE `erp_invoices` ADD CONSTRAINT `fk_erp_inv_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`) ON UPDATE CASCADE ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE stmt_fk_inv FROM @sql_fk_inv;
EXECUTE stmt_fk_inv;
DEALLOCATE PREPARE stmt_fk_inv;
