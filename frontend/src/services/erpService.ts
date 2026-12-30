import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostJson } from '../lib/api';
import type {
  CustomerRow,
  ErpDocCustomization,
  ErpDocKind,
  ErpDocumentPayload,
  ErpLineItem,
  ErpProduct,
  ErpVendor,
  LegacyInvoiceParseResult,
  ProductImportCommitResult,
  ProductImportParseResponse,
  ProductImportPreviewRow,
} from '../types';

export const erpService = {
  getSummary: () => apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, { action: 'summary' }),

  getMapsConfig: () =>
    apiGet<{
      success: boolean;
      data: {
        provider: 'geoapify' | 'google';
        api_key: string;
        geoapify_api_key: string;
        google_maps_api_key: string;
        geoapify_configured?: boolean;
        google_configured?: boolean;
        configured: boolean;
      };
    }>(API_ENDPOINTS.erp.api, {
      action: 'maps_config',
    }),

  geocodeAutocomplete: (q: string) =>
    apiGet<{
      success: boolean;
      data: { results: any[] };
    }>(API_ENDPOINTS.erp.api, {
      action: 'geocode_autocomplete',
      q,
    }),

  saveMapsConfig: (apiKey: string, provider: 'geoapify' | 'google' = 'geoapify') =>
    apiPostJson<{
      success: boolean;
      message?: string;
      data: {
        provider: 'geoapify' | 'google';
        api_key: string;
        geoapify_api_key: string;
        google_maps_api_key: string;
        geoapify_configured?: boolean;
        google_configured?: boolean;
        configured: boolean;
      };
    }>(`${API_ENDPOINTS.erp.api}?action=save_maps_config`, {
      action: 'save_maps_config',
      api_key: apiKey,
      provider,
    }),

  listCustomers: (q = '', stage = 'All') =>
    apiGet<{ success: boolean; data: CustomerRow[] }>(API_ENDPOINTS.erp.api, { action: 'customers', q, stage }),

  getCustomerDetail: (id: number) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, { action: 'customer_detail', id }),

  saveCustomer: (payload: Record<string, any>) =>
    apiPostJson<{ success: boolean; message?: string; data: CustomerRow }>(
      `${API_ENDPOINTS.erp.api}?action=save_customer`,
      { action: 'save_customer', ...payload }
    ),

  listQuotes: (q = '', status = 'All') =>
    apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.erp.api, { action: 'quotes', q, status }),

  getQuoteDetail: (id: number) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, { action: 'quote_detail', id }),

  saveQuote: (payload: Record<string, any>) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=save_quote`, {
      action: 'save_quote',
      ...payload,
    }),

  convertQuoteToSalesOrder: (quoteId: number) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=convert_quote_to_so`, {
      action: 'convert_quote_to_so',
      quote_id: quoteId,
    }),

  listVendors: (q = '') =>
    apiGet<{ success: boolean; data: ErpVendor[] }>(API_ENDPOINTS.erp.api, { action: 'vendors', q }),

  saveVendor: (payload: Record<string, any>) =>
    apiPostJson<{ success: boolean; message?: string; data: ErpVendor }>(
      `${API_ENDPOINTS.erp.api}?action=save_vendor`,
      { action: 'save_vendor', ...payload }
    ),

  listProductCategories: () =>
    apiGet<{ success: boolean; data: string[] }>(API_ENDPOINTS.erp.api, { action: 'product_categories' }),

  listProducts: (q = '', category = '', limit?: number) =>
    apiGet<{ success: boolean; data: ErpProduct[] }>(API_ENDPOINTS.erp.api, {
      action: 'products',
      q,
      ...(category && category !== 'All' ? { category } : {}),
      ...(limit ? { limit } : {}),
    }),

  saveProduct: (payload: Record<string, any>) =>
    apiPostJson<{ success: boolean; message?: string; data: ErpProduct }>(
      `${API_ENDPOINTS.erp.api}?action=save_product`,
      { action: 'save_product', ...payload }
    ),

  parseProductImport: (file: File, sheetIndex = 0) => {
    const fd = new FormData();
    fd.append('action', 'import_products_parse');
    fd.append('file', file);
    fd.append('sheet_index', String(sheetIndex));
    return apiPostFormData<{ success: boolean; message?: string; data: ProductImportParseResponse }>(
      `${API_ENDPOINTS.erp.api}?action=import_products_parse`,
      fd,
      60000
    );
  },

  commitProductImport: (records: ProductImportPreviewRow[], duplicateMode: 'skip' | 'update' = 'skip') =>
    apiPostJson<{ success: boolean; message?: string; data: ProductImportCommitResult }>(
      `${API_ENDPOINTS.erp.api}?action=import_products_commit`,
      {
        action: 'import_products_commit',
        records,
        duplicate_mode: duplicateMode,
      },
      60000
    ),

  productImportTemplateUrl: () => `${API_ENDPOINTS.erp.api}?action=product_import_template`,

  productsExportUrl: (options?: { q?: string; category?: string; format?: 'xlsx' | 'xls' | 'csv' }) => {
    const params = new URLSearchParams();
    params.set('action', 'products_export');
    params.set('format', options?.format || 'xlsx');
    if (options?.q && options.q.trim() !== '') {
      params.set('q', options.q.trim());
    }
    if (options?.category && options.category !== 'All' && options.category.trim() !== '') {
      params.set('category', options.category.trim());
    }
    return `${API_ENDPOINTS.erp.api}?${params.toString()}`;
  },

  downloadProductsExport: async (options?: { q?: string; category?: string; format?: 'xlsx' | 'xls' | 'csv' }) => {
    const fmt = options?.format || 'xlsx';
    const url = erpService.productsExportUrl(options);
    const { apiGetBlob } = await import('../lib/api');
    const fallbackDate = new Date().toISOString().slice(0, 10);
    const { blob, filename } = await apiGetBlob(url, `MGP_Products_Catalog_${fallbackDate}.${fmt}`);

    const objectUrl = URL.createObjectURL(blob);
    try {
      const a = document.createElement('a');
      a.href = objectUrl;
      a.download = filename;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
    } finally {
      window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
    }
    return { filename };
  },

  listInventoryItems: (q = '') =>
    apiGet<{ success: boolean; data: ErpProduct[] }>(API_ENDPOINTS.erp.api, { action: 'inventory_items', q }),

  saveInventoryItem: (payload: Record<string, any>) =>
    apiPostJson<{ success: boolean; message?: string; data: ErpProduct }>(
      `${API_ENDPOINTS.erp.api}?action=save_inventory_item`,
      { action: 'save_inventory_item', ...payload }
    ),

  listSalesOrders: (q = '', status = 'All') =>
    apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.erp.api, { action: 'sales_orders', q, status }),

  getSalesOrderDetail: (id: number) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, { action: 'sales_order_detail', id }),

  saveSalesOrder: (payload: Record<string, any>) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=save_sales_order`, {
      action: 'save_sales_order',
      ...payload,
    }),

  submitSalesOrder: (soHeaderId: number) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=submit_sales_order`, {
      action: 'submit_sales_order',
      so_header_id: soHeaderId,
    }),

  verifySalesOrder: (soHeaderId: number, decision: 'verify' | 'request_changes', verificationNotes = '') =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=verify_sales_order`, {
      action: 'verify_sales_order',
      so_header_id: soHeaderId,
      decision,
      verification_notes: verificationNotes,
    }),

  listConvertibleSalesOrders: (params: { after: string; before: string; customer_id: string }) =>
    apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.erp.api, { action: 'convertible_so', ...params }),

  convertSalesOrders: (
    soIds: number[],
    conversionDate: string,
    creditPlans?: Record<string, any>
  ) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=convert_sales_orders`, {
      action: 'convert_sales_orders',
      so_ids: soIds,
      conversion_date: conversionDate,
      credit_plans: creditPlans || {},
    }),

  listInvoices: (bucket: string, q = '') =>
    apiGet<{ success: boolean; data: { buckets: any; rows: any[] } }>(API_ENDPOINTS.erp.api, {
      action: 'invoices',
      bucket,
      q,
    }),

  getInvoiceDetail: (id: number) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, { action: 'invoice_detail', id }),

  saveInvoice: (payload: Record<string, any>) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=save_invoice`, {
      action: 'save_invoice',
      ...payload,
    }),

  updateInvoiceTracking: (erpInvoiceId: number, deliveryStatus: string, trackingNumber: string) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=update_invoice_tracking`, {
      action: 'update_invoice_tracking',
      erp_invoice_id: erpInvoiceId,
      delivery_status: deliveryStatus,
      tracking_number: trackingNumber,
    }),

  verifyInvoicePaid: (
    erpInvoiceId: number,
    paymentMethod = '',
    notes = '',
    paymentRef = '',
    emailOptions?: {
      send_email?: boolean;
      to_email?: string;
      cc_emails?: string;
      email_subject?: string;
      email_message?: string;
    },
    paidDate = ''
  ) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=verify_invoice_paid`, {
      action: 'verify_invoice_paid',
      erp_invoice_id: erpInvoiceId,
      payment_method: paymentMethod,
      notes,
      payment_ref: paymentRef,
      paid_date: paidDate,
      ...(emailOptions || {}),
    }),

  previewBulkInvoiceStatus: (payload: {
    target_status: 'Paid' | 'Cancelled';
    invoice_ids?: number[];
    invoice_nos_text?: string;
  }) =>
    apiPostJson<{
      success: boolean;
      message?: string;
      data: {
        target_status: 'Paid' | 'Cancelled';
        rows: Array<{
          input: string;
          classification: 'ready' | 'skip' | 'blocked' | 'not_found' | 'duplicate';
          reason: string;
          invoice_id: number;
          invoice_no: string;
          customer_id: number;
          customer_name: string;
          source_so_code: string;
          invoice_date: string;
          total_amount: number;
          balance_due: number;
          current_status: string;
          tracker_id: number;
          candidates: Array<{
            input: string;
            classification: 'ready' | 'skip' | 'blocked' | 'not_found' | 'duplicate';
            reason: string;
            invoice_id: number;
            invoice_no: string;
            customer_id: number;
            customer_name: string;
            source_so_code: string;
            invoice_date: string;
            total_amount: number;
            balance_due: number;
            current_status: string;
            tracker_id: number;
          }>;
        }>;
        counts: {
          ready: number;
          skip: number;
          blocked: number;
          not_found: number;
          duplicate: number;
        };
      };
    }>(`${API_ENDPOINTS.erp.api}?action=bulk_invoice_status_preview`, {
      action: 'bulk_invoice_status_preview',
      ...payload,
    }),

  bulkUpdateInvoiceStatus: (payload: {
    target_status: 'Paid' | 'Cancelled';
    invoice_ids: number[];
    payment_method?: string;
    paid_date?: string;
    payment_ref?: string;
    notes?: string;
    reason?: string;
    send_email?: boolean;
  }) =>
    apiPostJson<{
      success: boolean;
      message?: string;
      data: {
        batch_id: string;
        target_status: 'Paid' | 'Cancelled';
        updated: Array<{
          invoice_id: number;
          invoice_no: string;
          previous_status: string;
          new_status: string;
          total_amount: number;
        }>;
        skipped: Array<{ invoice_id: number; invoice_no: string; reason: string }>;
        failed: Array<{ invoice_id: number; invoice_no: string; reason: string }>;
        counts: { updated: number; skipped: number; failed: number };
      };
    }>(
      `${API_ENDPOINTS.erp.api}?action=bulk_invoice_status_update`,
      {
        action: 'bulk_invoice_status_update',
        ...payload,
      },
      120000
    ),

  listPurchaseOrders: (q = '', status = 'All') =>
    apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.erp.api, { action: 'purchase_orders', q, status }),

  getPurchaseOrderDetail: (id: number) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, { action: 'purchase_order_detail', id }),

  savePurchaseOrder: (payload: Record<string, any>) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=save_purchase_order`, {
      action: 'save_purchase_order',
      ...payload,
    }),

  receivePoToNote: (payload: { po_id: number; supplier_invoice_no: string; receive_date: string; notes: string }) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=receive_po_to_note`, {
      action: 'receive_po_to_note',
      ...payload,
    }),

  listReceivingNotes: (q = '', status = 'All') =>
    apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.erp.api, { action: 'receiving_notes', q, status }),

  markRnBilled: (rnId: number) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=mark_rn_billed`, {
      action: 'mark_rn_billed',
      rn_id: rnId,
    }),

  markRnPayment: (payload: {
    rn_id: number;
    payment_status: 'Paid' | 'Partial' | 'Unpaid';
    amount_paid?: number;
    paid_date?: string;
    payment_method?: string;
    payment_ref?: string;
  }) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=mark_rn_payment`, {
      action: 'mark_rn_payment',
      ...payload,
    }),

  requestSalesOrderCancel: (soHeaderId: number, reason: string) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=request_so_cancel`, {
      action: 'request_so_cancel',
      so_header_id: soHeaderId,
      reason,
    }),

  respondCancelRequest: (soHeaderId: number, decision: 'approve' | 'reject', notes = '') =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=respond_cancel_request`, {
      action: 'respond_cancel_request',
      so_header_id: soHeaderId,
      decision,
      notes,
    }),

  cancelInvoice: (erpInvoiceId: number, reason: string) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=cancel_invoice`, {
      action: 'cancel_invoice',
      erp_invoice_id: erpInvoiceId,
      reason,
    }),

  listCreditMemos: (q = '', status = 'All', customerId = 0) =>
    apiGet<{ success: boolean; data: { rows: any[]; total: number; summary: any } }>(API_ENDPOINTS.erp.api, {
      action: 'credit_memos',
      q,
      status,
      customer_id: customerId || '',
    }),

  listOpenInvoicesForCredit: (customerId: number) =>
    apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.erp.api, {
      action: 'credit_memo_open_invoices',
      customer_id: customerId,
    }),

  listCustomerAvailableCredits: (customerId: number) =>
    apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.erp.api, {
      action: 'customer_available_credits',
      customer_id: customerId,
    }),

  getCustomerCreditContext: (customerId: number, excludeSoId = 0) =>
    apiGet<{ success: boolean; data: { credits: any[]; reservations: any[] } }>(API_ENDPOINTS.erp.api, {
      action: 'customer_credit_context',
      customer_id: customerId,
      exclude_so_id: excludeSoId || '',
    }),

  saveCreditMemo: (formData: FormData) => {
    if (!formData.has('action')) {
      formData.append('action', 'save_credit_memo');
    }
    return apiPostFormData<any>(`${API_ENDPOINTS.erp.api}?action=save_credit_memo`, formData);
  },

  reviewCreditMemo: (creditmemoId: number, decision: 'approve' | 'reject', notes = '') =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=review_credit_memo`, {
      action: 'review_credit_memo',
      creditmemo_id: creditmemoId,
      decision,
      notes,
    }),

  applyCreditMemo: (payload: {
    creditmemo_id: number;
    target_type: 'ERP_INVOICE' | 'MAIN_TRACKER';
    target_id: number;
    amount: number;
    notes?: string;
    application_type?: string;
  }) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=apply_credit_memo`, {
      action: 'apply_credit_memo',
      ...payload,
    }),

  applyCreditPlan: (payload: {
    target_type: 'ERP_INVOICE' | 'MAIN_TRACKER';
    target_id: number;
    plan: {
      allocation: 'auto' | 'manual';
      requested_amount: number;
      items?: Array<{ creditmemo_id: number; amount: number }>;
    };
    notes?: string;
    application_type?: string;
  }) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=apply_credit_plan`, {
      action: 'apply_credit_plan',
      ...payload,
    }),

  reverseCreditApp: (appId: number, reason: string) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=reverse_credit_app`, {
      action: 'reverse_credit_app',
      app_id: appId,
      reason,
    }),

  activateLegacyCm: (creditmemoId: number) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=activate_legacy_cm`, {
      action: 'activate_legacy_cm',
      creditmemo_id: creditmemoId,
    }),

  getCustomerStatement: (customerId: number, from: string, to: string) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, {
      action: 'customer_statement',
      customer_id: customerId,
      from,
      to,
    }),

  statementPdfUrl: (customerId: number, from: string, to: string) =>
    `${API_ENDPOINTS.erp.pdf}?type=statement&id=${customerId}&from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`,

  getPayableReport: (status = 'all', q = '', asOf = '') =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, {
      action: 'payable_report',
      status,
      q,
      as_of: asOf,
    }),

  getPaymentBreakdown: (from: string, to: string) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, {
      action: 'payment_breakdown',
      from,
      to,
    }),

  getIncomeBreakdown: (from: string, to: string) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, {
      action: 'income_breakdown',
      from,
      to,
    }),

  listExpenses: (from = '', to = '') =>
    apiGet<{ success: boolean; data: { rows: any[]; total_paid: number; total_unpaid: number } }>(API_ENDPOINTS.erp.api, {
      action: 'expenses_list',
      from,
      to,
    }),

  saveExpense: (payload: Record<string, any>) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=save_expense`, {
      action: 'save_expense',
      ...payload,
    }),

  deleteExpense: (expenseId: number) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=delete_expense`, {
      action: 'delete_expense',
      expense_id: expenseId,
    }),

  listCashAdjustments: () =>
    apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.erp.api, { action: 'cash_adjustments_list' }),

  saveCashAdjustment: (payload: Record<string, any>) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=save_cash_adjustment`, {
      action: 'save_cash_adjustment',
      ...payload,
    }),

  deleteCashAdjustment: (adjId: number) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=delete_cash_adjustment`, {
      action: 'delete_cash_adjustment',
      adj_id: adjId,
    }),

  getProfitAndLoss: (from: string, to: string) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, {
      action: 'pl_report',
      from,
      to,
    }),

  getCashFlowReport: (from: string, to: string) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, {
      action: 'cash_flow_report',
      from,
      to,
    }),

  getBalanceSheet: (asOf: string) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.erp.api, {
      action: 'balance_sheet_report',
      as_of: asOf,
    }),

  uploadAttachment: (file: File) => {
    const fd = new FormData();
    fd.append('action', 'upload_attachment');
    fd.append('file', file);
    return apiPostFormData<{ success: boolean; filename: string }>(
      `${API_ENDPOINTS.erp.api}?action=upload_attachment`,
      fd
    );
  },

  commandSearch: (q: string) =>
    apiGet<{ actions: any[]; records: any[] }>(API_ENDPOINTS.erp.commandSearch, { q }),

  attachmentDownloadUrl: (file: string, download = false) =>
    `${API_ENDPOINTS.erp.api}?action=download_attachment&file=${encodeURIComponent(file)}${download ? '&download=1' : ''}`,

  documentPdfUrl: (type: 'so' | 'po' | 'inv' | 'quote' | 'cm', id: number, download = false) =>
    `${API_ENDPOINTS.erp.pdf}?type=${type}&id=${id}${download ? '&download=1' : ''}`,

  getDocumentCustomization: (type: ErpDocKind, id: number) =>
    apiGet<{
      success: boolean;
      data: {
        settings: ErpDocCustomization;
        defaults: ErpDocCustomization;
        document?: ErpDocumentPayload;
      };
    }>(API_ENDPOINTS.erp.api, { action: 'document_customization', type, id }),

  saveDocumentCustomization: (
    type: ErpDocKind,
    id: number,
    settings: ErpDocCustomization,
    scope: 'document' | 'doc_type' | 'global' = 'document'
  ) =>
    apiPostJson<{
      success: boolean;
      message?: string;
      data: { settings: ErpDocCustomization; defaults: ErpDocCustomization };
    }>(`${API_ENDPOINTS.erp.api}?action=save_document_customization`, {
      action: 'save_document_customization',
      type,
      id,
      settings,
      scope,
    }),

  resetDocumentCustomization: (type: ErpDocKind, id: number, section: 'global' | 'document' | 'all' = 'all') =>
    apiPostJson<{
      success: boolean;
      message?: string;
      data: { settings: ErpDocCustomization; defaults: ErpDocCustomization };
    }>(`${API_ENDPOINTS.erp.api}?action=reset_document_customization`, {
      action: 'reset_document_customization',
      type,
      id,
      section,
    }),

  parseLegacyInvoice: (erpInvoiceId: number) =>
    apiGet<{ success: boolean; data: LegacyInvoiceParseResult }>(API_ENDPOINTS.erp.api, {
      action: 'parse_legacy_invoice',
      id: erpInvoiceId,
    }),

  importLegacyInvoice: (payload: {
    erp_invoice_id: number;
    invoice_date: string;
    payment_terms: string;
    source_so_code: string;
    document_note: string;
    status?: 'Paid' | 'Unpaid';
    discount_rate?: number;
    items: ErpLineItem[];
  }) =>
    apiPostJson<{ success: boolean; message?: string; data: any }>(
      `${API_ENDPOINTS.erp.api}?action=import_legacy_invoice`,
      {
        action: 'import_legacy_invoice',
        ...payload,
      }
    ),

  emailDocument: (type: ErpDocKind, id: number, to_email: string, subject: string, message: string) =>
    apiPostJson<{ success: boolean; message?: string; data?: { sent_to: string; filename: string } }>(
      `${API_ENDPOINTS.erp.api}?action=email_document`,
      {
        action: 'email_document',
        type,
        id,
        to_email,
        subject,
        message,
      }
    ),
};
