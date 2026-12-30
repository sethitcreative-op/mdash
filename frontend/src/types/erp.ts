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
  amount?: number;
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

export type ErpDocKind = 'inv' | 'so' | 'po' | 'quote' | 'cm';

export interface ErpDocCustomization {
  colorScheme: string;
  font: 'Arial' | 'Times' | 'Courier';
  fontSize: 'Small' | 'Medium' | 'Large';
  fontColor: string;
  logoPlacement: 'Above' | 'Left';
  logoWidth: number;
  logoHeight: number;
  showCompanyName: boolean;
  showCompanyAddress: boolean;
  companyName: string;
  companyAddress: string;
  showFooter: boolean;
  footerText: string;
  docTitle: string;
  showTerms: boolean;
  showAmountDue: boolean;
  showPaidStamp: boolean;
  colDescLabel: string;
  colQtyLabel: string;
  showQty: boolean;
  colPriceLabel: string;
  showUnitPrice: boolean;
  colUnitLabel: string;
  showMeasurementUnit: boolean;
  showProductNumber: boolean;
  colAmountLabel: string;
  globalDocNotes: string;
}

export interface ErpDocumentPayload {
  docType: ErpDocKind;
  docId: number;
  filename: string;
  title: string;
  docNumber: string;
  date: string;
  terms?: string;
  totalDue: number;
  isPaid?: boolean;
  stampText?: string;
  recipientEmail?: string;
  blocks: Array<{
    label: string;
    name: string;
    recipient?: string;
    address?: string;
  }>;
  refLabel?: string;
  refValue?: string;
  items: ErpLineItem[];
  note?: string;
  subtotal: number;
  discRate: number;
  discAmt: number;
  total: number;
  amountDueLabel?: string;
  creditApplied?: number;
  plannedCredit?: number;
  amountPaid?: number;
  balanceDue?: number;
  creditIssued?: number;
  creditUsed?: number;
  creditRemaining?: number;
  isUploadedPdf?: boolean;
  uploadedFileUrl?: string;
  uploadedDownloadUrl?: string;
  uploadedIsPdfExt?: boolean;
  uploadedFileMissing?: boolean;
  legacyInvoiceId?: number;
  isLegacyInvoice?: boolean;
  hasOwnItems?: boolean;
  hasCustomSettings?: boolean;
  status?: string;
  trackerPaymentStatus?: string;
  canVerifyPaid?: boolean;
  appliedCredits?: Array<{ credit_no: string; amount: number }>;
  paymentTransactions?: Array<{
    id: number;
    date: string;
    amount: number;
    method?: string;
    trans_number?: string;
    status?: string;
  }>;
}

export interface LegacyInvoiceParseResult {
  erp_invoice_id: number;
  invoice_no: string;
  legacy_invoice_id: number;
  legacy_pdf_url: string;
  erp_total: number;
  erp_status: string;
  tracker_payment_status: string;
  effective_status: 'Paid' | 'Unpaid' | 'Cancelled';
  can_verify_paid: boolean;
  invoice_date: string;
  payment_terms: string;
  source_so_code: string;
  document_note: string;
  parsed: {
    invoice_no: string;
    invoice_date: string;
    due_date: string;
    payment_terms: string;
    sent_date: string;
    source_so_code: string;
    amount_due: number | null;
    subtotal: number | null;
    total: number | null;
    items_sum: number;
    items: ErpLineItem[];
    warnings: string[];
    has_text: boolean;
  };
  variance: number | null;
  warnings: string[];
  has_own_items: boolean;
}

export type SoCreditMode = 'use' | 'none' | 'decide_later';

export interface SoCreditPlanItem {
  creditmemo_id: number;
  credit_no?: string;
  amount: number;
}

export interface SoCreditPlan {
  mode: SoCreditMode;
  allocation: 'auto' | 'manual';
  requested_amount: number;
  items: SoCreditPlanItem[];
}

export type ProductImportMatchStatus = 'new' | 'existing_sku' | 'existing_name';

export interface ProductImportPreviewRow {
  row_index: number;
  sku: string;
  name: string;
  description: string;
  collection: string;
  final_price: number;
  unit_cost?: number;
  stock_qty?: number;
  default_location?: string;
  match_status: ProductImportMatchStatus;
  existing_product_id?: number | null;
  existing_name?: string | null;
  existing_price?: number | null;
  duplicate_in_file: boolean;
  warnings: string[];
  valid: boolean;
}

export interface ProductImportSheetInfo {
  index: number;
  name: string;
}

export interface ProductImportParseResponse {
  file_name: string;
  format: string;
  sheets: ProductImportSheetInfo[];
  selected_sheet: number;
  detected_headers: Record<string, string>;
  can_manage_inventory: boolean;
  total_rows: number;
  truncated: boolean;
  rows: ProductImportPreviewRow[];
}

export interface ProductImportCommitResult {
  created_count: number;
  updated_count: number;
  skipped_count: number;
  errors: string[];
}
