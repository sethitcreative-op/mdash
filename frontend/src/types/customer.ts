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
  customer_stage?: 'LEAD' | 'CUSTOMER' | string;
  payment_terms_label?: string;
  display_label?: string;
}
