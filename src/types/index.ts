export type UserRole = 'ADMIN' | 'ACCOUNTING' | 'EMPLOYEE';

export interface AuthUser {
  id: number;
  username: string;
  full_name: string;
  email: string;
  role: UserRole;
  photo: string;
  photo_url: string;
  portal_prefix: string;
}

export interface SessionResponse {
  success: boolean;
  authenticated: boolean;
  expired?: boolean;
  csrf_token: string;
  user: AuthUser | null;
}

export interface NotificationItem {
  notif_id: number;
  type: string;
  title: string;
  message: string;
  link: string;
  is_read: number;
  date: string;
  formatted_us_time?: string;
}

export interface CustomerRow {
  customer_id: number;
  customer_no: string;
  customer_name: string;
  dba?: string;
  sales_rep?: string;
  direct_number?: string;
  customer_phone?: string;
  customer_email?: string;
  customer_fax?: string;
  shipping_address?: string;
  billing_address?: string;
  acct_payable?: string;
  customer_contact?: string;
  pharmacy_status?: string;
  payment_terms_label?: string;
  display_label?: string;
}

export interface PaymentRow {
  pay_id: number;
  customer_id: number;
  customer_name: string;
  customer_no?: string;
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
}

export interface ErpLineItem {
  product_id?: number | null;
  sku?: string;
  description: string;
  pack_qty: number;
  qty: number;
  outstanding_qty?: number;
  unit_price: number;
  discount_pct: number;
  line_total?: number;
  location?: string;
}

export interface ErpVendor {
  vendor_id: number;
  vendor_code: string;
  vendor_name: string;
  contact_person?: string;
  email?: string;
  phone?: string;
  billing_address?: string;
  payment_terms_label?: string;
}

export interface ErpProduct {
  id: number;
  sku?: string;
  name: string;
  description?: string;
  collection?: string;
  final_price: number;
  stock_qty: number;
  default_location?: string;
}
