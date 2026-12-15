-- Migration 012: Invoice Payment Verification audit columns (Accounting & Admin only)
-- Idempotent ADD COLUMN IF NOT EXISTS for MariaDB / MySQL 8+

ALTER TABLE `erp_invoices`
    ADD COLUMN IF NOT EXISTS `payment_verified_by` INT NULL AFTER `paid_at`,
    ADD COLUMN IF NOT EXISTS `payment_verified_by_name` VARCHAR(150) NULL AFTER `payment_verified_by`,
    ADD COLUMN IF NOT EXISTS `payment_verified_at` DATETIME NULL AFTER `payment_verified_by_name`;
