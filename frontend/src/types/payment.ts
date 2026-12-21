export interface PaymentRow {
  pay_id: number;
  customer_id: number;
  customer_name: string;
  customer_no?: string;
  customer_email?: string;
  customer_mop: string;
  payment_terms: string;
  customer_cc_last4?: string;
  card_name?: string;
  expiration?: string;
  exp_ym?: string;
  bank_name?: string;
  routing_number?: string;
  name_on_bank?: string;
  cc_billing_address?: string;
  bank_billing_address?: string;
  customer_status: string;
  payment_date?: string;
  can_reveal?: boolean;
  processed_by?: string;
  card_brand?: string | null;
  card_type?: string | null;
  card_level?: string | null;
  card_issuer?: string | null;
  card_country?: string | null;
  card_bin?: string | null;
  card_is_valid?: boolean | null;
  card_is_test?: boolean;
  card_risk_level?: string | null;
  card_risk_score?: number | null;
  card_validated_at?: string | null;
}

export interface CardValidationResult {
  is_valid: boolean;
  is_potentially_valid?: boolean;
  brand: string;
  type?: string;
  nice_type?: string;
  masked_number?: string;
  bin?: string;
  last4?: string;
  is_test_card?: boolean;
  risk_score?: number | null;
  risk_level?: string;
  issuer_name?: string;
  issuer_country?: string;
  issuer_country_code?: string;
  card_type?: string;
  is_prepaid?: boolean;
  is_commercial?: boolean;
  level?: string;
  expiry_valid?: boolean | null;
  expired?: boolean | null;
  code_name?: string;
  code_size?: number;
  validated_at?: string;
  engine?: string;
  cached?: boolean;
  error?: string | null;
}

export interface CardValidatorConfig {
  engine: 'local';
  configured: boolean;
  source: string;
  block_test_cards: boolean;
}

export interface PaymentSecurityStatus {
  allowed: boolean;
  has_code: boolean;
  unlocked: boolean;
  updated_at?: string | null;
}

export interface ChargeLogEntry {
  log_id: number;
  description: string;
  date: string;
}

export interface ChargeHistoryItem {
  proc_trackerid: number;
  pay_id?: number | null;
  customer_id: number;
  erp_invoice_id?: number | null;
  doc_type?: string;
  doc_type_label?: string;
  date?: string | null;
  ccdigit?: string;
  pharmacy_name?: string;
  inv_number?: string;
  processed_amount: number;
  authorization_form?: string;
  payment_method?: string;
  trans_number?: string;
  auth_code?: string;
  charged_by_name?: string;
  receipt_emailed_to?: string;
  receipt_emailed_at?: string;
  status: string;
  is_voided?: boolean;
  email?: string;
  notes?: string;
  revert_reason?: string;
  reverted_by?: string;
  reverted_at?: string;
  transaction?: any;
  logs: ChargeLogEntry[];
  receipt_pdf_url: string;
}

export interface ChargeAuditLog {
  source: 'charge_log' | 'vault_access';
  id: string;
  action_type: string;
  status: string;
  amount: number;
  invoice_no: string;
  card_last4: string;
  auth_code: string;
  trans_number: string;
  actor_name: string;
  actor_role: string;
  recipient_email: string;
  details: string;
  ip_address: string;
  created_at: string;
  formatted_date: string;
}

export interface ChargeHistoryResponse {
  history: ChargeHistoryItem[];
  pending_invoices?: OpenInvoiceOption[];
  audit_logs: ChargeAuditLog[];
  summary: {
    total_charged: number;
    charge_count: number;
    paid_count: number;
    declined_count: number;
    pending_count: number;
    voided_count?: number;
    voided_amount?: number;
    pending_invoices_count?: number;
    pending_invoices_amount?: number;
    last_charge_date?: string | null;
  };
}

export interface OpenInvoiceOption {
  source: 'erp' | 'tracker';
  erp_invoice_id?: number | null;
  mgptracker_id?: number | null;
  invoice_no: string;
  invoice_date?: string;
  due_date?: string;
  total_amount: number;
  balance_due: number;
  status: string;
}

export interface CustomerPaymentProfile {
  customer: {
    customer_id: number;
    customer_no?: string;
    customer_name: string;
    dba?: string;
    customer_phone?: string;
    customer_email?: string;
    customer_fax?: string;
    shipping_address?: string;
    billing_address?: string;
    customer_contact?: string;
    pharmacy_status?: string;
    payment_terms_label?: string;
    sales_rep?: string;
  };
  payments: PaymentRow[];
  open_invoices: OpenInvoiceOption[];
  charge_history: ChargeHistoryItem[];
  audit_logs: ChargeAuditLog[];
  summary: {
    total_charged: number;
    charge_count: number;
    open_balance: number;
    open_invoices_count: number;
    active_methods: number;
    total_methods: number;
  };
}

export interface ImportPreviewRow {
  row_index: number;
  customer_id: number;
  customer_name: string;
  customer_no?: string;
  modeofpayment: string;
  payment_terms: string;
  status: string;
  ccnum: string;
  expiration: string;
  security_code?: string;
  card_name: string;
  cc_billing_address: string;
  acc_num: string;
  routing_number: string;
  bank_name: string;
  name_on_bank: string;
  bank_billing_address: string;
  last4: string;
  valid: boolean;
  warnings: string[];
  card_brand?: string | null;
  card_type?: string | null;
  card_level?: string | null;
  card_issuer?: string | null;
  card_country?: string | null;
  card_is_valid?: boolean | null;
  card_is_test?: boolean;
  card_risk_level?: string | null;
  card_risk_score?: number | null;
  card_validation_error?: string | null;
}

export interface ManualAuthPayload {
  customer_id: number;
  pay_id: number;
  amount: number;
  charge_date: string;
  inv_number: string;
  erp_invoice_id?: number | null;
  status: string;
  auth_code?: string;
  trans_number?: string;
  authorized_by?: string;
  notes?: string;
  send_email: boolean;
  recipient_email?: string;
  cc_emails?: string;
  email_subject?: string;
  email_message?: string;
  idempotency_key?: string;
}
