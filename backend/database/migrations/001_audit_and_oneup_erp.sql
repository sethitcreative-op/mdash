-- MDash & OneUp ERP Schema Extensions (Idempotent)

CREATE TABLE IF NOT EXISTS auth_rate_limits (
    rate_key VARCHAR(64) NOT NULL PRIMARY KEY,
    scope VARCHAR(50) NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    last_attempt_at DATETIME NULL,
    locked_until DATETIME NULL,
    INDEX idx_rate_scope (scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dashboard_goals (
    goal_id INT AUTO_INCREMENT PRIMARY KEY,
    period_type VARCHAR(20) NOT NULL,
    period_value VARCHAR(20) NOT NULL,
    goal_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_period (period_type, period_value)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS system_settings (
    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value TEXT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS training_uploads (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    description TEXT NULL,
    file_name VARCHAR(255) NOT NULL,
    uploaded_by INT NOT NULL DEFAULT 0,
    uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ticket (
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
