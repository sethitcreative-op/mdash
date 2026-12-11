-- MDash & OneUp ERP Extension Migration 005 (Idempotent / MariaDB-safe)
-- Links OneUp ERP invoices (`erp_invoices`) with Main Tracker (`mgp_maintracker`).

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

ALTER TABLE `mgp_maintracker`
    ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `mgptracker_id`;

CREATE INDEX IF NOT EXISTS `idx_mgp_mt_erp_inv` ON `mgp_maintracker` (`erp_invoice_id`);

-- Link any existing Main Tracker rows that already match an active OneUp ERP invoice number
UPDATE `mgp_maintracker` m
INNER JOIN `erp_invoices` e
    ON UPPER(TRIM(LEADING '#' FROM TRIM(m.`inv_no`))) COLLATE utf8mb4_unicode_ci = UPPER(TRIM(e.`invoice_no`)) COLLATE utf8mb4_unicode_ci
   AND (m.`customerID` = e.`customer_id` OR m.`customerID` = 0)
SET m.`erp_invoice_id` = e.`erp_invoice_id`
WHERE (m.`is_deleted` = 0 OR m.`is_deleted` IS NULL)
  AND (m.`erp_invoice_id` IS NULL OR m.`erp_invoice_id` = 0);
