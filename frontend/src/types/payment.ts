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
  processed_by?: string;
}
