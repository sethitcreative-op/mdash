import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostJson } from '../lib/api';
import type { CustomerRow, ErpProduct, ErpVendor } from '../types';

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
        configured: boolean;
      };
    }>(API_ENDPOINTS.erp.api, {
      action: 'maps_config',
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

  listProducts: (q = '') =>
    apiGet<{ success: boolean; data: ErpProduct[] }>(API_ENDPOINTS.erp.api, { action: 'products', q }),

  saveProduct: (payload: Record<string, any>) =>
    apiPostJson<{ success: boolean; message?: string; data: ErpProduct }>(
      `${API_ENDPOINTS.erp.api}?action=save_product`,
      { action: 'save_product', ...payload }
    ),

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

  convertSalesOrders: (soIds: number[], conversionDate: string) =>
    apiPostJson<any>(`${API_ENDPOINTS.erp.api}?action=convert_sales_orders`, {
      action: 'convert_sales_orders',
      so_ids: soIds,
      conversion_date: conversionDate,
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

  documentPdfUrl: (type: 'so' | 'po' | 'inv' | 'quote', id: number, download = false) =>
    `${API_ENDPOINTS.erp.pdf}?type=${type}&id=${id}${download ? '&download=1' : ''}`,
};
