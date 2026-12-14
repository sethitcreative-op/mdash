-- MDash & OneUp ERP Extension Migration 008 (Idempotent / MariaDB-safe)
-- Stores explicit customer Credit Memo election & partial allocation plans on Sales Orders
-- before conversion into Invoices.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

ALTER TABLE `erp_sales_orders`
    ADD COLUMN IF NOT EXISTS `credit_choice` VARCHAR(20) NOT NULL DEFAULT 'decide_later' AFTER `document_note`,
    ADD COLUMN IF NOT EXISTS `planned_credit_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `credit_choice`,
    ADD COLUMN IF NOT EXISTS `credit_plan_json` LONGTEXT NULL AFTER `planned_credit_amount`;
