-- MDash & OneUp ERP Migration 017 (Idempotent / MariaDB-safe)
-- Normalizes legacy 'PAID IN ONE UP' status values to canonical 'PAID'.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

UPDATE `mgp_maintracker`
SET `payment_status` = 'PAID'
WHERE UPPER(TRIM(COALESCE(`payment_status`, ''))) = 'PAID IN ONE UP';

UPDATE `process_tracker`
SET `status` = 'PAID'
WHERE UPPER(TRIM(COALESCE(`status`, ''))) = 'PAID IN ONE UP';

UPDATE `invoice`
SET `status` = 'PAID'
WHERE UPPER(TRIM(COALESCE(`status`, ''))) = 'PAID IN ONE UP';

UPDATE `sales_order`
SET `payment_status` = 'PAID'
WHERE UPPER(TRIM(COALESCE(`payment_status`, ''))) = 'PAID IN ONE UP';

UPDATE `transaction`
SET `trans_status` = 'PAID'
WHERE UPPER(TRIM(COALESCE(`trans_status`, ''))) = 'PAID IN ONE UP';

UPDATE `payment_charge_logs`
SET `status` = 'PAID'
WHERE UPPER(TRIM(COALESCE(`status`, ''))) = 'PAID IN ONE UP';

