-- MDash & OneUp ERP Extension Migration 008 (Idempotent / MariaDB-safe)
-- Adds per-user Payment Module security codes, Manual Authorization tracking columns,
-- and detailed payment charge & security audit logs.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

-- 1. Personal Payment Security Code per Admin / Accounting user
ALTER TABLE `user`
    ADD COLUMN IF NOT EXISTS `payment_security_code` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `payment_security_code_updated_at` DATETIME NULL;

-- 2. Manual Authorization & Receipt Email tracking on process_tracker
ALTER TABLE `process_tracker`
    ADD COLUMN IF NOT EXISTS `pay_id` INT NULL AFTER `customer_id`,
    ADD COLUMN IF NOT EXISTS `auth_code` VARCHAR(100) NULL AFTER `trans_number`,
    ADD COLUMN IF NOT EXISTS `charged_by` INT NULL,
    ADD COLUMN IF NOT EXISTS `charged_by_name` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `receipt_emailed_to` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `receipt_emailed_at` DATETIME NULL;

-- 3. Detailed Card Charge & Payment Module Audit Logs
CREATE TABLE IF NOT EXISTS `payment_charge_logs` (
    `charge_log_id` INT AUTO_INCREMENT PRIMARY KEY,
    `pay_id` INT NULL,
    `customer_id` INT NOT NULL DEFAULT 0,
    `proc_trackerid` INT NULL,
    `trans_id` INT NULL,
    `erp_invoice_id` INT NULL,
    `invoice_no` VARCHAR(100) NULL,
    `card_last4` VARCHAR(16) NULL,
    `action_type` VARCHAR(60) NOT NULL,
    `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `auth_code` VARCHAR(100) NULL,
    `trans_number` VARCHAR(100) NULL,
    `status` VARCHAR(60) NULL,
    `actor_id` INT NULL,
    `actor_name` VARCHAR(150) NULL,
    `actor_role` VARCHAR(50) NULL,
    `recipient_email` VARCHAR(255) NULL,
    `details` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_pcl_pay_created` (`pay_id`, `created_at`),
    INDEX `idx_pcl_cust_created` (`customer_id`, `created_at`),
    INDEX `idx_pcl_last4_created` (`card_last4`, `created_at`),
    INDEX `idx_pcl_proc` (`proc_trackerid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
