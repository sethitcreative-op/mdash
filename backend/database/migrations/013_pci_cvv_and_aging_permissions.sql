-- Migration 013: PCI CVV cleanup, widened system_settings value, & DB-backed Aging Period permission
-- Idempotent for MariaDB / MySQL 8+

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

-- 1. Ensure system_settings.setting_value can store full company/support/admin JSON payloads
ALTER TABLE `system_settings`
    MODIFY COLUMN `setting_value` TEXT NULL;

-- 2. Add DB-backed Aging Period closing/reopening permission on user accounts
ALTER TABLE `user`
    ADD COLUMN IF NOT EXISTS `can_manage_aging_periods` TINYINT(1) NOT NULL DEFAULT 0 AFTER `emp_type`;

-- Preserve existing Accounting Aging Period Lead permissions during initial migration
UPDATE `user`
SET `can_manage_aging_periods` = 1
WHERE UPPER(TRIM(COALESCE(`emp_type`, ''))) = 'ACCOUNTING'
  AND (
      REPLACE(REPLACE(UPPER(TRIM(COALESCE(`emp_name`, ''))), '  ', ' '), '  ', ' ') IN ('ALY JAVIER', 'ANGEL RUIZ')
      OR REPLACE(REPLACE(UPPER(TRIM(COALESCE(`emp_user`, ''))), '  ', ' '), '  ', ' ') IN ('ALY JAVIER', 'ANGEL RUIZ')
  );

-- 3. Purge any legacy CVV / CVC values stored at rest (PCI-DSS alignment)
UPDATE `payment`
SET `security_code` = NULL,
    `security_code_encrypted` = 0
WHERE `security_code` IS NOT NULL
   OR `security_code_encrypted` <> 0;
