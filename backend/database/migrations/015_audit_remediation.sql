-- Migration 015: Security, Integrity, Schema & Collation Audit Remediation
-- Idempotent for MariaDB 10+ / MySQL 8+

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

-- 1. Auth & Session Hardening: hashed OTP column capacity + session invalidation counter
ALTER TABLE `user`
    MODIFY COLUMN `otp_code` VARCHAR(255) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `session_version` INT NOT NULL DEFAULT 1 AFTER `is_blocked`;

-- 2. Process Tracker Idempotency Protection
ALTER TABLE `process_tracker`
    ADD COLUMN IF NOT EXISTS `idempotency_key` VARCHAR(80) NULL AFTER `pay_id`;

SET @idx_pt_idem_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'process_tracker'
      AND INDEX_NAME = 'uq_pt_idempotency'
);
SET @sql_pt_idem = IF(
    @idx_pt_idem_exists = 0,
    'ALTER TABLE `process_tracker` ADD UNIQUE KEY `uq_pt_idempotency` (`idempotency_key`)',
    'SELECT 1'
);
PREPARE stmt_pt_idem FROM @sql_pt_idem;
EXECUTE stmt_pt_idem;
DEALLOCATE PREPARE stmt_pt_idem;

-- 3. Money Column Precision & Transaction Column Sizing
ALTER TABLE `credit_memo`
    MODIFY COLUMN `balance_credit` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `process_tracker`
    MODIFY COLUMN `processed_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `transaction`
    MODIFY COLUMN `customer_name` VARCHAR(255) NULL DEFAULT NULL;

-- 4. Conditional Unique Constraints (applied automatically only when clean/duplicate-free)
SET @uq_user_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user' AND INDEX_NAME = 'uq_user_emp_user'
);
SET @user_dups = (
    SELECT COUNT(*) FROM (SELECT emp_user FROM `user` GROUP BY emp_user HAVING COUNT(*) > 1) t
);
SET @sql_uq_user = IF(
    @uq_user_exists = 0 AND @user_dups = 0,
    'ALTER TABLE `user` ADD UNIQUE KEY `uq_user_emp_user` (`emp_user`)',
    'SELECT 1'
);
PREPARE stmt_uq_user FROM @sql_uq_user;
EXECUTE stmt_uq_user;
DEALLOCATE PREPARE stmt_uq_user;

SET @uq_email_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user' AND INDEX_NAME = 'uq_user_email'
);
SET @email_dups = (
    SELECT COUNT(*) FROM (SELECT LOWER(TRIM(email)) AS e FROM `user` WHERE TRIM(COALESCE(email, '')) <> '' GROUP BY e HAVING COUNT(*) > 1) t
);
SET @sql_uq_email = IF(
    @uq_email_exists = 0 AND @email_dups = 0,
    'ALTER TABLE `user` ADD UNIQUE KEY `uq_user_email` (`email`)',
    'SELECT 1'
);
PREPARE stmt_uq_email FROM @sql_uq_email;
EXECUTE stmt_uq_email;
DEALLOCATE PREPARE stmt_uq_email;

SET @uq_cm_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_memo' AND INDEX_NAME = 'uq_credit_memo_no'
);
SET @cm_dups = (
    SELECT COUNT(*) FROM (SELECT credit_no FROM `credit_memo` WHERE TRIM(COALESCE(credit_no, '')) <> '' GROUP BY credit_no HAVING COUNT(*) > 1) t
);
SET @sql_uq_cm = IF(
    @uq_cm_exists = 0 AND @cm_dups = 0,
    'ALTER TABLE `credit_memo` ADD UNIQUE KEY `uq_credit_memo_no` (`credit_no`)',
    'SELECT 1'
);
PREPARE stmt_uq_cm FROM @sql_uq_cm;
EXECUTE stmt_uq_cm;
DEALLOCATE PREPARE stmt_uq_cm;

-- 5. Normalize Core Operational Table Collations to utf8mb4_unicode_ci
ALTER TABLE `customer` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `payment` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `process_tracker` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `products` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `transaction` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `user` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
