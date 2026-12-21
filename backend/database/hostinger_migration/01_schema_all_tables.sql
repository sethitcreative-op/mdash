-- MDash & OneUp ERP Complete Schema Migration (Paste-ready for phpMyAdmin SQL tab)
-- Safe / Idempotent: uses CREATE TABLE IF NOT EXISTS and ADD COLUMN IF NOT EXISTS (MariaDB).
-- No DEFINER, no DELIMITER, no CREATE PROCEDURE.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `aging_report_audit_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `action_type` varchar(50) NOT NULL,
  `target_type` varchar(50) NOT NULL,
  `target_id` int(11) DEFAULT NULL,
  `period_month` char(7) DEFAULT NULL,
  `actor_id` int(11) DEFAULT NULL,
  `actor_name` varchar(150) NOT NULL,
  `actor_role` varchar(50) NOT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `old_value` text DEFAULT NULL,
  `new_value` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_aging_audit_action` (`action_type`,`created_at`),
  KEY `idx_aging_audit_period` (`period_month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `aging_report_period` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `month` char(7) NOT NULL,
  `as_of_date` date NOT NULL,
  `status` enum('open','closed') NOT NULL DEFAULT 'open',
  `closed_at` datetime DEFAULT NULL,
  `closed_by` varchar(150) DEFAULT NULL,
  `reopened_at` datetime DEFAULT NULL,
  `reopened_by` varchar(150) DEFAULT NULL,
  `reopen_reason` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_aging_period_month` (`month`),
  KEY `idx_aging_period_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `aging_report_snapshot` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `period_id` int(11) NOT NULL,
  `customerID` int(11) NOT NULL DEFAULT 0,
  `pharmacy_key` varchar(255) NOT NULL,
  `pharmacy_name` varchar(255) NOT NULL,
  `terms_label` varchar(50) DEFAULT NULL,
  `terms_days` int(11) DEFAULT NULL,
  `terms_is_set` tinyint(1) NOT NULL DEFAULT 0,
  `current_amt` decimal(15,2) NOT NULL DEFAULT 0.00,
  `bucket_1_10` decimal(15,2) NOT NULL DEFAULT 0.00,
  `bucket_11_30` decimal(15,2) NOT NULL DEFAULT 0.00,
  `bucket_31_60` decimal(15,2) NOT NULL DEFAULT 0.00,
  `bucket_61_90` decimal(15,2) NOT NULL DEFAULT 0.00,
  `bucket_90_plus` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total_due` decimal(15,2) NOT NULL DEFAULT 0.00,
  `collected` decimal(15,2) NOT NULL DEFAULT 0.00,
  `balance` decimal(15,2) NOT NULL DEFAULT 0.00,
  `invoice_count` int(11) NOT NULL DEFAULT 0,
  `payment_count` int(11) NOT NULL DEFAULT 0,
  `has_multi_buckets` tinyint(1) NOT NULL DEFAULT 0,
  `row_notes` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_snapshot_period` (`period_id`),
  KEY `idx_snapshot_period_pharmacy` (`period_id`,`pharmacy_key`),
  KEY `idx_snapshot_period_customer` (`period_id`,`customerID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `aging_report_snapshot_line` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `period_id` int(11) NOT NULL,
  `snapshot_id` int(11) NOT NULL,
  `line_type` enum('invoice','payment','future_invoice') NOT NULL DEFAULT 'invoice',
  `mgptracker_id` int(11) DEFAULT NULL,
  `proc_trackerid` int(11) DEFAULT NULL,
  `inv_no` varchar(255) NOT NULL,
  `normalized_inv_no` varchar(100) DEFAULT NULL,
  `invoice_date` date DEFAULT NULL,
  `terms_label` varchar(50) DEFAULT NULL,
  `terms_days` int(11) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `due_date_override` date DEFAULT NULL,
  `orig_month` char(7) DEFAULT NULL,
  `amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `open_amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `paid_amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `age_days` int(11) DEFAULT NULL,
  `bucket` varchar(20) DEFAULT NULL,
  `bucket_label` varchar(30) DEFAULT NULL,
  `paid_status` varchar(30) DEFAULT NULL,
  `payment_date` date DEFAULT NULL,
  `tags_json` text DEFAULT NULL,
  `invoice_file` varchar(255) DEFAULT NULL,
  `ccdigit` varchar(255) DEFAULT NULL,
  `trans_number` varchar(100) DEFAULT NULL,
  `raw_status` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_snapshot_line_period` (`period_id`),
  KEY `idx_snapshot_line_snap` (`snapshot_id`),
  KEY `idx_snapshot_line_type` (`period_id`,`line_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auth_rate_limits` (
  `rate_key` char(64) NOT NULL,
  `scope` varchar(50) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_attempt_at` datetime DEFAULT NULL,
  `locked_until` datetime DEFAULT NULL,
  PRIMARY KEY (`rate_key`),
  KEY `idx_auth_rl_scope` (`scope`),
  KEY `idx_auth_rl_locked` (`locked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `chat` (
  `chat_id` int(11) NOT NULL AUTO_INCREMENT,
  `sender_id` int(11) NOT NULL,
  `recipient_id` int(11) NOT NULL,
  `message` text DEFAULT NULL,
  `file` varchar(255) DEFAULT NULL,
  `date` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `credit_memo` (
  `creditmemo_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `date` date DEFAULT NULL,
  `pharmacy_name` varchar(255) NOT NULL,
  `credit_no` varchar(100) NOT NULL,
  `balance_credit` decimal(14,2) NOT NULL DEFAULT 0.00,
  `creditfile` varchar(255) NOT NULL,
  `uploaded_by` varchar(100) DEFAULT NULL,
  `uploaded_at` datetime DEFAULT current_timestamp(),
  `IRfile` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`creditmemo_id`),
  KEY `customer_id` (`customer_id`),
  KEY `credit_no` (`credit_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer` (
  `customer_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_no` varchar(50) NOT NULL,
  `customer_name` varchar(255) NOT NULL,
  `dba` varchar(255) DEFAULT NULL,
  `customer_phone` varchar(50) DEFAULT NULL,
  `customer_email` varchar(150) DEFAULT NULL,
  `customer_fax` varchar(50) DEFAULT NULL,
  `shipping_address` varchar(255) DEFAULT NULL,
  `billing_address` varchar(255) DEFAULT NULL,
  `customer_contact` varchar(150) DEFAULT NULL,
  `pharmacy_status` enum('ACTIVE','INACTIVE','') DEFAULT '',
  `acct_payable` varchar(255) NOT NULL,
  `direct_number` varchar(255) NOT NULL,
  `ar_comment` text DEFAULT NULL,
  `csr_comment` text DEFAULT NULL,
  `datestamp` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
  `delete_reason` varchar(500) DEFAULT NULL,
  `deleted_by` varchar(150) DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  `sales_rep` varchar(255) DEFAULT NULL,
  `payment_terms_days` int(11) DEFAULT NULL,
  `payment_terms_label` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer_notes` (
  `notes_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `notes` varchar(255) NOT NULL,
  `date` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`notes_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer_payment` (
  `customer_id` int(50) NOT NULL AUTO_INCREMENT,
  `customer_name` varchar(250) NOT NULL,
  `customer_mop` varchar(50) NOT NULL,
  `customer_cc` varchar(50) DEFAULT NULL,
  `customer_exp` varchar(50) DEFAULT NULL,
  `customer_phone` varchar(50) DEFAULT NULL,
  `customer_email` varchar(50) DEFAULT NULL,
  `customer_fax` varchar(50) DEFAULT NULL,
  `customer_street` varchar(60) DEFAULT NULL,
  `customer_city` varchar(50) DEFAULT NULL,
  `customer_state` varchar(50) DEFAULT NULL,
  `customer_zip` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `dashboard_goals` (
  `goal_id` int(11) NOT NULL AUTO_INCREMENT,
  `period_type` varchar(20) NOT NULL,
  `period_value` varchar(50) NOT NULL,
  `goal_amount` decimal(15,2) NOT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`goal_id`),
  UNIQUE KEY `unique_goal` (`period_type`,`period_value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoice` (
  `invoice_id` int(11) NOT NULL AUTO_INCREMENT,
  `customerID` int(11) NOT NULL,
  `invoice_no` varchar(255) NOT NULL,
  `status` varchar(255) DEFAULT NULL,
  `assigned_to` varchar(255) NOT NULL,
  `Notes` varchar(255) DEFAULT NULL,
  `invoice_file` varchar(255) NOT NULL,
  `date_uploaded` date NOT NULL DEFAULT current_timestamp(),
  `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `log_entries` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `date` datetime NOT NULL DEFAULT current_timestamp(),
  `description` text NOT NULL,
  `log_type` text DEFAULT NULL,
  `username` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mgptracker_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `mgptracker_id` int(11) NOT NULL,
  `description` text NOT NULL,
  `date` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mgp_maintracker` (
  `mgptracker_id` int(11) NOT NULL AUTO_INCREMENT,
  `customerID` int(11) NOT NULL,
  `date` date DEFAULT NULL,
  `account_name` varchar(255) NOT NULL,
  `inv_no` varchar(255) NOT NULL,
  `total_amount` decimal(20,2) DEFAULT NULL,
  `payment_status` varchar(255) DEFAULT NULL,
  `delivery_status` varchar(255) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `uploaded_by` varchar(255) DEFAULT NULL,
  `tracking_number` varchar(255) DEFAULT NULL,
  `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
  `needs_review` tinyint(1) NOT NULL DEFAULT 0,
  `review_reason` varchar(255) DEFAULT NULL,
  `terms_days_applied` int(11) DEFAULT NULL,
  `terms_label_applied` varchar(50) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `due_date_override` date DEFAULT NULL,
  `due_date_override_by` varchar(150) DEFAULT NULL,
  `due_date_override_at` datetime DEFAULT NULL,
  `due_date_override_reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`mgptracker_id`),
  KEY `idx_date` (`date`),
  KEY `idx_account` (`account_name`),
  KEY `idx_inv` (`inv_no`),
  KEY `idx_payment` (`payment_status`),
  KEY `idx_delivery` (`delivery_status`),
  KEY `idx_account_name` (`account_name`),
  KEY `idx_inv_no` (`inv_no`),
  KEY `idx_payment_status` (`payment_status`),
  KEY `idx_delivery_status` (`delivery_status`),
  KEY `idx_mgp_maintracker_aging_review` (`is_deleted`,`needs_review`),
  KEY `idx_mgp_maintracker_due_date` (`is_deleted`,`due_date`,`due_date_override`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
  `notif_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `type` varchar(255) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` varchar(255) NOT NULL,
  `link` varchar(255) DEFAULT NULL,
  `created_by` varchar(255) NOT NULL,
  `date` datetime NOT NULL DEFAULT current_timestamp(),
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`notif_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment` (
  `pay_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(255) DEFAULT NULL,
  `bank_name` varchar(255) DEFAULT NULL,
  `name_on_bank` varchar(255) DEFAULT NULL,
  `bank_billing_address` varchar(255) DEFAULT NULL,
  `routing_number` varchar(50) DEFAULT NULL,
  `customer_mop` varchar(255) DEFAULT '',
  `payment_terms` varchar(255) DEFAULT '',
  `pharmacy_name` varchar(255) DEFAULT '',
  `customer_cc` text DEFAULT NULL,
  `customer_cc_last4` varchar(4) DEFAULT NULL,
  `customer_cc_encrypted` tinyint(1) NOT NULL DEFAULT 0,
  `card_name` varchar(255) DEFAULT '',
  `cc_billing_address` varchar(255) DEFAULT NULL,
  `customer_exp` date DEFAULT NULL,
  `customer_status` varchar(255) DEFAULT '',
  `security_code` text DEFAULT NULL,
  `security_code_encrypted` tinyint(1) NOT NULL DEFAULT 0,
  `datestamp` timestamp NOT NULL DEFAULT current_timestamp(),
  `cc_password` varchar(255) NOT NULL DEFAULT '',
  `date_password_change` datetime DEFAULT NULL,
  `payment_date` date DEFAULT NULL,
  PRIMARY KEY (`pay_id`),
  KEY `customer_id` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_application` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `proc_trackerid` int(11) NOT NULL,
  `mgptracker_id` int(11) DEFAULT NULL,
  `customer_id` int(11) NOT NULL DEFAULT 0,
  `pharmacy_key` varchar(255) NOT NULL,
  `normalized_inv_no` varchar(100) NOT NULL,
  `payment_date` date NOT NULL,
  `payment_month` char(7) NOT NULL,
  `applied_month` char(7) DEFAULT NULL,
  `amount_applied` decimal(15,2) NOT NULL DEFAULT 0.00,
  `unapplied_amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `status` enum('applied','unapplied','overpayment') NOT NULL DEFAULT 'applied',
  `applied_date` datetime NOT NULL DEFAULT current_timestamp(),
  `notes` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_payment_app_proc_inv` (`proc_trackerid`,`mgptracker_id`),
  KEY `idx_payment_app_proc` (`proc_trackerid`),
  KEY `idx_payment_app_inv` (`mgptracker_id`),
  KEY `idx_payment_app_status` (`status`,`pharmacy_key`,`normalized_inv_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_notes` (
  `notes_id` int(11) NOT NULL AUTO_INCREMENT,
  `pay_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `notes` varchar(255) NOT NULL,
  `date` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`notes_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_tracker` (
  `proc_trackerid` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) DEFAULT NULL,
  `date` date DEFAULT NULL,
  `ccdigit` varchar(255) DEFAULT NULL,
  `pharmacy_name` varchar(255) DEFAULT NULL,
  `inv_number` varchar(255) NOT NULL,
  `processed_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `authorization_form` varchar(255) NOT NULL,
  `trans_number` bigint(20) NOT NULL DEFAULT 0,
  `status` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `notes` text DEFAULT NULL,
  PRIMARY KEY (`proc_trackerid`),
  KEY `customer_id` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_tracker_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `proc_trackerid` int(11) NOT NULL,
  `description` text NOT NULL,
  `log_date` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `collection` varchar(100) DEFAULT NULL,
  `sku` varchar(50) NOT NULL,
  `final_price` varchar(100) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sku` (`sku`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sales_order` (
  `sales_order` int(11) NOT NULL AUTO_INCREMENT,
  `customerID` int(11) NOT NULL,
  `sales_date` date DEFAULT NULL,
  `account_name` varchar(255) NOT NULL,
  `order_no` varchar(255) NOT NULL,
  `order_file` varchar(255) NOT NULL,
  `total_amount` decimal(20,2) DEFAULT NULL,
  `payment_status` varchar(255) DEFAULT NULL,
  `delivery_status` varchar(255) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `assigned_to` varchar(255) NOT NULL,
  `uploaded_by` varchar(255) DEFAULT NULL,
  `tracking_number` varchar(255) DEFAULT NULL,
  `date_uploaded` datetime NOT NULL DEFAULT current_timestamp(),
  `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`sales_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sensitive_access_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `user_email` varchar(255) DEFAULT NULL,
  `user_role` varchar(50) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `reference_type` varchar(100) NOT NULL,
  `reference_id` int(11) DEFAULT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `status` varchar(50) NOT NULL,
  `details` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(50) NOT NULL,
  `setting_value` varchar(255) DEFAULT NULL,
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `training_uploads` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(150) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `file_name` varchar(255) NOT NULL,
  `uploaded_by` int(11) NOT NULL,
  `uploaded_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transaction` (
  `trans_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) DEFAULT NULL,
  `trans_date` date DEFAULT NULL,
  `trans_invoice` varchar(255) NOT NULL,
  `trans_sales` varchar(255) NOT NULL,
  `trans_no` varchar(255) DEFAULT NULL,
  `trans_status` varchar(50) NOT NULL,
  `trans_cc` varchar(255) NOT NULL,
  `trans_user` varchar(255) NOT NULL,
  `card_used` varchar(50) DEFAULT NULL,
  `customer_name` varchar(255) DEFAULT NULL,
  `ar_comment` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`trans_id`),
  KEY `customer_id` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user` (
  `emp_id` int(50) NOT NULL AUTO_INCREMENT,
  `emp_name` varchar(250) NOT NULL,
  `emp_user` varchar(250) NOT NULL,
  `emp_pass` varchar(250) NOT NULL,
  `emp_type` varchar(50) NOT NULL,
  `email` varchar(255) NOT NULL,
  `otp_code` varchar(255) DEFAULT NULL,
  `otp_expiry` datetime DEFAULT NULL,
  `photo` varchar(255) DEFAULT NULL,
  `is_blocked` tinyint(1) NOT NULL DEFAULT 0,
  `session_version` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`emp_id`),
  UNIQUE KEY `uq_user_emp_user` (`emp_user`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Extension & OneUp ERP tables (from 001_audit_and_oneup_erp.sql)
-- --------------------------------------------------------

CREATE TABLE IF NOT EXISTS `ticket` (
    ticket_id INT AUTO_INCREMENT PRIMARY KEY,
    ticket_note TEXT NOT NULL,
    ticket_status VARCHAR(30) NOT NULL DEFAULT 'Pending',
    ticket_stamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_customer_contacts (
    contact_id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    contact_name VARCHAR(150) NOT NULL,
    role_title VARCHAR(100) NULL,
    email VARCHAR(150) NULL,
    phone VARCHAR(50) NULL,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_erp_cc_cust (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_vendors (
    vendor_id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_code VARCHAR(40) NOT NULL UNIQUE,
    vendor_name VARCHAR(255) NOT NULL,
    contact_person VARCHAR(150) NULL,
    email VARCHAR(150) NULL,
    phone VARCHAR(50) NULL,
    billing_address TEXT NULL,
    payment_terms_label VARCHAR(100) DEFAULT 'Due on receipt',
    is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_sales_orders (
    so_header_id INT AUTO_INCREMENT PRIMARY KEY,
    so_code VARCHAR(40) NOT NULL UNIQUE,
    customer_id INT NOT NULL,
    recipient_contact VARCHAR(150) NULL,
    shipping_address TEXT NULL,
    billing_address TEXT NULL,
    po_number VARCHAR(100) NULL,
    order_date DATE NOT NULL,
    delivery_date DATE NULL,
    payment_terms VARCHAR(100) DEFAULT 'Due on receipt',
    status VARCHAR(40) NOT NULL DEFAULT 'Open',
    discount_rate DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    subtotal DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    document_note TEXT NULL,
    attachment_file VARCHAR(255) NULL,
    converted_invoice_id INT NULL,
    converted_invoice_no VARCHAR(60) NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_erp_so_cust (customer_id),
    INDEX idx_erp_so_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_sales_order_items (
    so_item_id INT AUTO_INCREMENT PRIMARY KEY,
    so_header_id INT NOT NULL,
    product_id INT NULL,
    sku VARCHAR(80) NULL,
    description VARCHAR(255) NOT NULL,
    pack_qty DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    qty DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    discount_pct DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    line_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    location VARCHAR(120) DEFAULT 'MAIN WAREHOUSE',
    INDEX idx_erp_soi_hdr (so_header_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_purchase_orders (
    po_id INT AUTO_INCREMENT PRIMARY KEY,
    po_code VARCHAR(40) NOT NULL UNIQUE,
    vendor_id INT NOT NULL,
    vendor_address TEXT NULL,
    recipient_contact VARCHAR(150) NULL,
    ref_number VARCHAR(150) NULL,
    po_date DATE NOT NULL,
    payment_terms VARCHAR(100) DEFAULT 'Due on receipt',
    status VARCHAR(40) NOT NULL DEFAULT 'Not Received',
    discount_rate DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    subtotal DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    document_note TEXT NULL,
    attachment_file VARCHAR(255) NULL,
    supplier_invoice_no VARCHAR(100) NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_erp_po_vnd (vendor_id),
    INDEX idx_erp_po_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_purchase_order_items (
    po_item_id INT AUTO_INCREMENT PRIMARY KEY,
    po_id INT NOT NULL,
    product_id INT NULL,
    sku VARCHAR(80) NULL,
    description VARCHAR(255) NOT NULL,
    pack_qty DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    qty DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    outstanding_qty DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    discount_pct DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    line_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    INDEX idx_erp_poi_hdr (po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_receiving_notes (
    rn_id INT AUTO_INCREMENT PRIMARY KEY,
    rn_code VARCHAR(40) NOT NULL UNIQUE,
    po_id INT NOT NULL,
    vendor_id INT NOT NULL,
    supplier_invoice_no VARCHAR(100) NOT NULL,
    receive_date DATE NOT NULL,
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    status VARCHAR(40) NOT NULL DEFAULT 'To Bill',
    notes TEXT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_erp_rn_po (po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_invoices (
    erp_invoice_id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_no VARCHAR(60) NOT NULL UNIQUE,
    customer_id INT NOT NULL,
    source_so_id INT NULL,
    source_so_code VARCHAR(40) NULL,
    invoice_date DATE NOT NULL,
    due_date DATE NULL,
    subtotal DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    status VARCHAR(40) NOT NULL DEFAULT 'Unpaid',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_erp_inv_cust (customer_id),
    INDEX idx_erp_inv_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Column upgrades for existing older MDash tables (MariaDB)
-- --------------------------------------------------------

ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `dba` varchar(255) DEFAULT NULL AFTER `customer_name`;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `shipping_address` varchar(255) DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `billing_address` varchar(255) DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `acct_payable` varchar(255) NOT NULL DEFAULT '';
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `direct_number` varchar(255) NOT NULL DEFAULT '';
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `ar_comment` text DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `csr_comment` text DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `is_deleted` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `delete_reason` varchar(500) DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `deleted_by` varchar(150) DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `deleted_at` datetime DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `sales_rep` varchar(255) DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `payment_terms_days` int(11) DEFAULT NULL;
ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `payment_terms_label` varchar(50) DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `mgptracker_id`;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `uploaded_by` varchar(255) DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `tracking_number` varchar(255) DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `is_deleted` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `needs_review` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `review_reason` varchar(255) DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `terms_days_applied` int(11) DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `terms_label_applied` varchar(50) DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `due_date` date DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `due_date_override` date DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `due_date_override_by` varchar(150) DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `due_date_override_at` datetime DEFAULT NULL;
ALTER TABLE `mgp_maintracker` ADD COLUMN IF NOT EXISTS `due_date_override_reason` varchar(255) DEFAULT NULL;
ALTER TABLE `user` ADD COLUMN IF NOT EXISTS `is_blocked` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `bank_name` varchar(255) DEFAULT NULL;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `name_on_bank` varchar(255) DEFAULT NULL;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `bank_billing_address` varchar(255) DEFAULT NULL;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `routing_number` varchar(50) DEFAULT NULL;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `pharmacy_name` varchar(255) DEFAULT '';
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `customer_cc_last4` varchar(4) DEFAULT NULL;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `customer_cc_encrypted` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `cc_billing_address` varchar(255) DEFAULT NULL;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `security_code_encrypted` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `date_password_change` datetime DEFAULT NULL;
ALTER TABLE `payment` ADD COLUMN IF NOT EXISTS `payment_date` date DEFAULT NULL;
ALTER TABLE `chat` ADD COLUMN IF NOT EXISTS `sender_id` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `chat` ADD COLUMN IF NOT EXISTS `recipient_id` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `chat` ADD COLUMN IF NOT EXISTS `is_read` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `credit_memo` ADD COLUMN IF NOT EXISTS `uploaded_by` varchar(100) DEFAULT NULL;
ALTER TABLE `credit_memo` ADD COLUMN IF NOT EXISTS `uploaded_at` datetime DEFAULT current_timestamp();
ALTER TABLE `credit_memo` ADD COLUMN IF NOT EXISTS `IRfile` varchar(255) NOT NULL DEFAULT '';
ALTER TABLE `invoice` ADD COLUMN IF NOT EXISTS `Notes` varchar(255) DEFAULT NULL;
ALTER TABLE `invoice` ADD COLUMN IF NOT EXISTS `date_uploaded` date NOT NULL DEFAULT current_timestamp();
ALTER TABLE `invoice` ADD COLUMN IF NOT EXISTS `is_deleted` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `log_entries` ADD COLUMN IF NOT EXISTS `log_type` text DEFAULT NULL;
ALTER TABLE `log_entries` ADD COLUMN IF NOT EXISTS `username` varchar(255) DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `link` varchar(255) DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `created_by` varchar(255) NOT NULL DEFAULT '0';
ALTER TABLE `process_tracker` ADD COLUMN IF NOT EXISTS `email` varchar(255) NOT NULL DEFAULT '';
ALTER TABLE `process_tracker` ADD COLUMN IF NOT EXISTS `notes` text DEFAULT NULL;
ALTER TABLE `sales_order` ADD COLUMN IF NOT EXISTS `uploaded_by` varchar(255) DEFAULT NULL;
ALTER TABLE `sales_order` ADD COLUMN IF NOT EXISTS `tracking_number` varchar(255) DEFAULT NULL;
ALTER TABLE `sales_order` ADD COLUMN IF NOT EXISTS `date_uploaded` datetime NOT NULL DEFAULT current_timestamp();
ALTER TABLE `sales_order` ADD COLUMN IF NOT EXISTS `is_deleted` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `transaction` ADD COLUMN IF NOT EXISTS `card_used` varchar(50) DEFAULT NULL;
ALTER TABLE `transaction` ADD COLUMN IF NOT EXISTS `customer_name` varchar(50) DEFAULT NULL;
ALTER TABLE `transaction` ADD COLUMN IF NOT EXISTS `ar_comment` varchar(255) DEFAULT NULL;

ALTER TABLE `customer` ADD COLUMN IF NOT EXISTS `customer_stage` varchar(30) NOT NULL DEFAULT 'CUSTOMER';

CREATE TABLE IF NOT EXISTS `erp_quotes` (
    quote_id INT AUTO_INCREMENT PRIMARY KEY,
    quote_code VARCHAR(40) NOT NULL UNIQUE,
    customer_id INT NOT NULL,
    recipient_contact VARCHAR(150) NULL,
    shipping_address TEXT NULL,
    billing_address TEXT NULL,
    quote_date DATE NOT NULL,
    expiry_date DATE NULL,
    payment_terms VARCHAR(100) DEFAULT 'Due on receipt',
    status VARCHAR(40) NOT NULL DEFAULT 'Draft',
    discount_rate DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    subtotal DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    document_note TEXT NULL,
    attachment_file VARCHAR(255) NULL,
    converted_so_id INT NULL,
    converted_so_code VARCHAR(40) NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_erp_quote_cust (customer_id),
    INDEX idx_erp_quote_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `erp_quote_items` (
    quote_item_id INT AUTO_INCREMENT PRIMARY KEY,
    quote_id INT NOT NULL,
    product_id INT NULL,
    sku VARCHAR(80) NULL,
    description VARCHAR(255) NOT NULL,
    pack_qty DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    qty DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    discount_pct DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    line_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    location VARCHAR(120) DEFAULT 'MAIN WAREHOUSE',
    INDEX idx_erp_qi_hdr (quote_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `erp_sales_orders` ADD COLUMN IF NOT EXISTS `submitted_by` INT NULL;
ALTER TABLE `erp_sales_orders` ADD COLUMN IF NOT EXISTS `submitted_by_name` VARCHAR(150) NULL;
ALTER TABLE `erp_sales_orders` ADD COLUMN IF NOT EXISTS `submitted_at` DATETIME NULL;
ALTER TABLE `erp_sales_orders` ADD COLUMN IF NOT EXISTS `verified_by` INT NULL;
ALTER TABLE `erp_sales_orders` ADD COLUMN IF NOT EXISTS `verified_by_name` VARCHAR(150) NULL;
ALTER TABLE `erp_sales_orders` ADD COLUMN IF NOT EXISTS `verified_at` DATETIME NULL;
ALTER TABLE `erp_sales_orders` ADD COLUMN IF NOT EXISTS `verification_notes` TEXT NULL;

ALTER TABLE `erp_invoices` ADD COLUMN IF NOT EXISTS `payment_terms` VARCHAR(100) NULL DEFAULT 'Due on receipt';
ALTER TABLE `erp_invoices` ADD COLUMN IF NOT EXISTS `discount_rate` DECIMAL(6,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `erp_invoices` ADD COLUMN IF NOT EXISTS `document_note` TEXT NULL;
ALTER TABLE `erp_invoices` ADD COLUMN IF NOT EXISTS `is_verified` TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE `erp_invoices` ADD COLUMN IF NOT EXISTS `verified_by` INT NULL;
ALTER TABLE `erp_invoices` ADD COLUMN IF NOT EXISTS `verified_at` DATETIME NULL;
ALTER TABLE `erp_invoices` ADD COLUMN IF NOT EXISTS `updated_by` INT NULL;
ALTER TABLE `erp_invoices` ADD COLUMN IF NOT EXISTS `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP;

CREATE TABLE IF NOT EXISTS `erp_invoice_items` (
    inv_item_id INT AUTO_INCREMENT PRIMARY KEY,
    erp_invoice_id INT NOT NULL,
    product_id INT NULL,
    sku VARCHAR(80) NULL,
    description VARCHAR(255) NOT NULL,
    pack_qty DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    qty DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    discount_pct DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    line_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    location VARCHAR(120) DEFAULT 'MAIN WAREHOUSE',
    INDEX idx_erp_ii_hdr (erp_invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Migrations 004 - 015 Schema Alignment (Idempotent)
-- --------------------------------------------------------

ALTER TABLE `customer`
    ADD COLUMN IF NOT EXISTS `customer_type` VARCHAR(30) NOT NULL DEFAULT 'COMPANY',
    ADD COLUMN IF NOT EXISTS `billing_street` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `billing_line2` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `billing_city` VARCHAR(120) NULL,
    ADD COLUMN IF NOT EXISTS `billing_state` VARCHAR(80) NULL,
    ADD COLUMN IF NOT EXISTS `billing_zip` VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS `billing_country` VARCHAR(100) NULL DEFAULT 'United States',
    ADD COLUMN IF NOT EXISTS `same_delivery_address` TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS `shipping_street` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_line2` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_city` VARCHAR(120) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_state` VARCHAR(80) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_zip` VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_country` VARCHAR(100) NULL DEFAULT 'United States';

ALTER TABLE `user`
    MODIFY COLUMN `otp_code` VARCHAR(255) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `can_manage_aging_periods` TINYINT(1) NOT NULL DEFAULT 0 AFTER `emp_type`,
    ADD COLUMN IF NOT EXISTS `is_blocked` TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `session_version` INT NOT NULL DEFAULT 1 AFTER `is_blocked`,
    ADD COLUMN IF NOT EXISTS `payment_security_code` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `payment_security_code_updated_at` DATETIME NULL;

ALTER TABLE `erp_sales_orders`
    ADD COLUMN IF NOT EXISTS `credit_choice` VARCHAR(20) NOT NULL DEFAULT 'decide_later' AFTER `document_note`,
    ADD COLUMN IF NOT EXISTS `planned_credit_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `credit_choice`,
    ADD COLUMN IF NOT EXISTS `credit_plan_json` LONGTEXT NULL AFTER `planned_credit_amount`,
    ADD COLUMN IF NOT EXISTS `cancel_request_status` VARCHAR(30) NULL AFTER `verification_notes`,
    ADD COLUMN IF NOT EXISTS `cancel_requested_by` INT NULL AFTER `cancel_request_status`,
    ADD COLUMN IF NOT EXISTS `cancel_requested_by_name` VARCHAR(150) NULL AFTER `cancel_requested_by`,
    ADD COLUMN IF NOT EXISTS `cancel_requested_at` DATETIME NULL AFTER `cancel_requested_by_name`,
    ADD COLUMN IF NOT EXISTS `cancel_request_reason` TEXT NULL AFTER `cancel_requested_at`,
    ADD COLUMN IF NOT EXISTS `cancelled_by` INT NULL AFTER `cancel_request_reason`,
    ADD COLUMN IF NOT EXISTS `cancelled_by_name` VARCHAR(150) NULL AFTER `cancelled_by`,
    ADD COLUMN IF NOT EXISTS `cancelled_at` DATETIME NULL AFTER `cancelled_by_name`,
    ADD COLUMN IF NOT EXISTS `cancellation_reason` TEXT NULL AFTER `cancelled_at`;

ALTER TABLE `erp_invoices`
    ADD COLUMN IF NOT EXISTS `main_tracker_id` INT NULL AFTER `source_so_code`,
    ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`,
    ADD COLUMN IF NOT EXISTS `credit_applied` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `amount_paid`,
    ADD COLUMN IF NOT EXISTS `balance_due` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `credit_applied`,
    ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(60) NULL AFTER `status`,
    ADD COLUMN IF NOT EXISTS `paid_at` DATETIME NULL AFTER `payment_method`,
    ADD COLUMN IF NOT EXISTS `payment_verified_by` INT NULL AFTER `paid_at`,
    ADD COLUMN IF NOT EXISTS `payment_verified_by_name` VARCHAR(150) NULL AFTER `payment_verified_by`,
    ADD COLUMN IF NOT EXISTS `payment_verified_at` DATETIME NULL AFTER `payment_verified_by_name`,
    ADD COLUMN IF NOT EXISTS `cancelled_by` INT NULL AFTER `updated_at`,
    ADD COLUMN IF NOT EXISTS `cancelled_by_name` VARCHAR(150) NULL AFTER `cancelled_by`,
    ADD COLUMN IF NOT EXISTS `cancelled_at` DATETIME NULL AFTER `cancelled_by_name`,
    ADD COLUMN IF NOT EXISTS `cancellation_reason` TEXT NULL AFTER `cancelled_at`;

ALTER TABLE `mgp_maintracker`
    ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(20,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`,
    ADD COLUMN IF NOT EXISTS `credit_applied` DECIMAL(20,2) NOT NULL DEFAULT 0.00 AFTER `amount_paid`,
    ADD COLUMN IF NOT EXISTS `balance_due` DECIMAL(20,2) NULL AFTER `credit_applied`;

ALTER TABLE `process_tracker`
    ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `customer_id`,
    ADD COLUMN IF NOT EXISTS `pay_id` INT NULL AFTER `erp_invoice_id`,
    ADD COLUMN IF NOT EXISTS `idempotency_key` VARCHAR(80) NULL AFTER `pay_id`,
    ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(60) NULL AFTER `authorization_form`,
    ADD COLUMN IF NOT EXISTS `auth_code` VARCHAR(100) NULL AFTER `trans_number`,
    ADD COLUMN IF NOT EXISTS `charged_by` INT NULL,
    ADD COLUMN IF NOT EXISTS `charged_by_name` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `receipt_emailed_to` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `receipt_emailed_at` DATETIME NULL,
    ADD COLUMN IF NOT EXISTS `revert_reason` VARCHAR(255) NULL AFTER `notes`,
    ADD COLUMN IF NOT EXISTS `reverted_by` VARCHAR(150) NULL AFTER `revert_reason`,
    ADD COLUMN IF NOT EXISTS `reverted_at` DATETIME NULL AFTER `reverted_by`;

CREATE UNIQUE INDEX IF NOT EXISTS `uq_pt_idempotency` ON `process_tracker` (`idempotency_key`);

ALTER TABLE `transaction`
    ADD COLUMN IF NOT EXISTS `proc_trackerid` INT NULL AFTER `customer_id`,
    ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `proc_trackerid`,
    ADD COLUMN IF NOT EXISTS `void_reason` VARCHAR(255) NULL AFTER `ar_comment`,
    ADD COLUMN IF NOT EXISTS `voided_by` VARCHAR(150) NULL AFTER `void_reason`,
    ADD COLUMN IF NOT EXISTS `voided_at` DATETIME NULL AFTER `voided_by`;

ALTER TABLE `credit_memo`
    ADD COLUMN IF NOT EXISTS `source_invoice_id` INT NULL AFTER `customer_id`,
    ADD COLUMN IF NOT EXISTS `source_invoice_no` VARCHAR(60) NULL AFTER `source_invoice_id`,
    ADD COLUMN IF NOT EXISTS `source_main_tracker_id` INT NULL AFTER `source_invoice_no`,
    ADD COLUMN IF NOT EXISTS `applied_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `balance_credit`,
    ADD COLUMN IF NOT EXISTS `remaining_credit` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `applied_amount`,
    ADD COLUMN IF NOT EXISTS `status` VARCHAR(30) NOT NULL DEFAULT 'Legacy' AFTER `remaining_credit`,
    ADD COLUMN IF NOT EXISTS `reason` VARCHAR(120) NOT NULL DEFAULT 'Damaged Items' AFTER `status`,
    ADD COLUMN IF NOT EXISTS `notes` TEXT NULL AFTER `reason`,
    ADD COLUMN IF NOT EXISTS `recipient_contact` VARCHAR(150) NULL AFTER `notes`,
    ADD COLUMN IF NOT EXISTS `address` TEXT NULL AFTER `recipient_contact`,
    ADD COLUMN IF NOT EXISTS `payment_terms` VARCHAR(100) NULL DEFAULT 'Due on receipt' AFTER `address`,
    ADD COLUMN IF NOT EXISTS `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `payment_terms`,
    ADD COLUMN IF NOT EXISTS `discount_rate` DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER `subtotal`,
    ADD COLUMN IF NOT EXISTS `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `discount_rate`;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `erp_credit_memo_items` (
    `cm_item_id` INT AUTO_INCREMENT PRIMARY KEY,
    `creditmemo_id` INT NOT NULL,
    `product_id` INT NULL,
    `sku` VARCHAR(60) NULL,
    `description` VARCHAR(255) NOT NULL,
    `pack_qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    `qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `discount_pct` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `line_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `location` VARCHAR(120) NULL DEFAULT 'MAIN WAREHOUSE',
    INDEX `idx_cm_items_cm` (`creditmemo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

ALTER TABLE `products`
    ADD COLUMN IF NOT EXISTS `unit_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `final_price`,
    ADD COLUMN IF NOT EXISTS `stock_qty` INT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `default_location` VARCHAR(120) NULL DEFAULT 'MAIN WAREHOUSE';

ALTER TABLE `payment`
    ADD COLUMN IF NOT EXISTS `card_brand` VARCHAR(60) NULL,
    ADD COLUMN IF NOT EXISTS `card_type` VARCHAR(40) NULL,
    ADD COLUMN IF NOT EXISTS `card_level` VARCHAR(60) NULL,
    ADD COLUMN IF NOT EXISTS `card_issuer` VARCHAR(160) NULL,
    ADD COLUMN IF NOT EXISTS `card_country` VARCHAR(16) NULL,
    ADD COLUMN IF NOT EXISTS `card_bin` VARCHAR(12) NULL,
    ADD COLUMN IF NOT EXISTS `card_is_valid` TINYINT(1) NULL,
    ADD COLUMN IF NOT EXISTS `card_is_test` TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `card_risk_level` VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS `card_risk_score` INT NULL,
    ADD COLUMN IF NOT EXISTS `card_validated_at` DATETIME NULL;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `erp_document_settings` (
    `setting_id` INT AUTO_INCREMENT PRIMARY KEY,
    `scope_type` VARCHAR(20) NOT NULL DEFAULT 'document',
    `doc_type` VARCHAR(20) NOT NULL,
    `doc_id` INT NOT NULL DEFAULT 0,
    `settings_json` LONGTEXT NOT NULL,
    `updated_by` INT NULL,
    `updated_by_name` VARCHAR(150) NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_doc_custom_scope` (`scope_type`, `doc_type`, `doc_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES (
    'company_settings',
    '{"website_name":"MDash & OneUp ERP","company_name":"Medical General Products, LLC","address_line1":"7211 Austin Street","address_line2":"","address_line3":"","city":"Forest Hills","state":"New York","zip_code":"11375","country":"United States","phone":"(888) 803-6975","fax":"(917) 512-6124","email":"","website":"www.mgpwholesale.com","ein":"81-2087521","sales_tax_number":"","incorporation_status":"None","logo_filename":"","logo_updated_at":""}'
);
