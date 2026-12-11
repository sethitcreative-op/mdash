export type ErpView =
  | 'hub'
  | 'customers'
  | 'quotes'
  | 'new_quote'
  | 'sales_orders'
  | 'new_sales_order'
  | 'invoices'
  | 'edit_invoice'
  | 'purchase_orders'
  | 'new_purchase_order'
  | 'receiving_notes'
  | 'vendors'
  | 'products'
  | 'customer_statement'
  | 'credit_memos'
  | 'payment_breakdown'
  | 'income_breakdown'
  | 'accounting_setup'
  | 'profit_loss'
  | 'cash_flow'
  | 'balance_sheet'
  | 'payable_report';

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
  unit_cost?: number;
  stock_qty: number;
  default_location?: string;
}
