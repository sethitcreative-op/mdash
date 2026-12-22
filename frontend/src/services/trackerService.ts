import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostFormUrlEncoded } from '../lib/api';

export interface ProcessTrackerSummary {
  pending_count: number;
  paid_count: number;
  declined_count: number;
  processed_amount: number;
  pending_amount: number;
  declined_amount: number;
  mtd_processed_amount: number;
  mtd_processed_count: number;
  mtd_label: string;
}

export interface PharmacyAvailableCard {
  pay_id: number;
  last4: string;
  mop: string;
  card_name: string;
  card_brand?: string;
  expiration?: string;
  status: string;
}

export interface PharmacyInvoiceOption {
  inv_no: string;
  erp_invoice_id?: number | null;
  date?: string;
  due_date?: string;
  total_amount: string;
  balance_due: string;
  formatted_amount: string;
  formatted_balance: string;
  payment_status: string;
  is_paid: boolean;
  contains_paid?: boolean;
  source: 'erp' | 'tracker';
  invoice_view_url?: string;
  invoice_download_url?: string;
}

export const trackerService = {
  list: (action: string, params: Record<string, string | number | boolean | null | undefined>) =>
    apiGet<{
      success: boolean;
      data: {
        rows: any[];
        total: number;
        resolved_page?: number;
        located_id?: number;
        summary?: ProcessTrackerSummary;
      };
    }>(API_ENDPOINTS.trackers.list, {
      action,
      ...params,
    }),

  getPharmacyCards: (pharmacyName: string) =>
    apiPostFormUrlEncoded<{ success: boolean; cards: PharmacyAvailableCard[]; unavailable_count?: number }>(
      API_ENDPOINTS.trackers.processTracker,
      { action: 'get_pharmacy_cards', pharmacy_name: pharmacyName }
    ),

  getPharmacyInvoices: (pharmacyName: string) =>
    apiPostFormUrlEncoded<{ success: boolean; customer_email?: string; invoices: PharmacyInvoiceOption[]; open_count?: number; closed_count?: number }>(
      API_ENDPOINTS.trackers.processTracker,
      { action: 'get_pharmacy_invoices', pharmacy_name: pharmacyName }
    ),

  saveMainTracker: (payload: Record<string, string>) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.updateMain, payload),

  deleteMainTracker: (trackerId: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.deleteMain, { tracker_id: trackerId }),

  fetchMainTrackerHistory: (id: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.updateMain, { action: 'fetch_history', id }),

  exportMainTrackerCsvUrl: (
    q: string,
    startDate: string,
    endDate: string,
    mode: 'all' | 'open' | 'processed' = 'all',
    format: 'xlsx' | 'xls' | 'csv' = 'csv'
  ) =>
    `${API_ENDPOINTS.trackers.list}?action=export_csv&tab=main&mode=${encodeURIComponent(mode)}&format=${encodeURIComponent(format)}&q=${encodeURIComponent(q)}&start_date=${encodeURIComponent(startDate)}&end_date=${encodeURIComponent(endDate)}`,

  mainTrackerExportUrl: (options?: {
    mode?: 'all' | 'open' | 'processed';
    q?: string;
    startDate?: string;
    endDate?: string;
    format?: 'xlsx' | 'xls' | 'csv';
  }) => {
    const params = new URLSearchParams();
    params.set('action', 'main_export');
    params.set('mode', options?.mode || 'all');
    params.set('format', options?.format || 'xlsx');
    if (options?.q && options.q.trim() !== '') {
      params.set('q', options.q.trim());
    }
    if (options?.startDate && options.startDate.trim() !== '') {
      params.set('start_date', options.startDate.trim());
    }
    if (options?.endDate && options.endDate.trim() !== '') {
      params.set('end_date', options.endDate.trim());
    }
    return `${API_ENDPOINTS.trackers.list}?${params.toString()}`;
  },

  downloadMainTrackerExport: async (options?: {
    mode?: 'all' | 'open' | 'processed';
    q?: string;
    startDate?: string;
    endDate?: string;
    format?: 'xlsx' | 'xls' | 'csv';
  }) => {
    const fmt = options?.format || 'xlsx';
    const mode = options?.mode || 'all';
    const url = trackerService.mainTrackerExportUrl(options);
    const res = await fetch(url, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!res.ok) {
      let msg = `Export failed (${res.status}).`;
      try {
        const text = await res.text();
        const json = JSON.parse(text);
        if (json && typeof json.message === 'string' && json.message.trim() !== '') {
          msg = json.message;
        }
      } catch {
        // Ignore parse failure and fall back to status message
      }
      throw new Error(msg);
    }

    const blob = await res.blob();
    const disp = res.headers.get('content-disposition') || '';
    const match = disp.match(/filename="?([^";\n]+)"?/i);
    const fallbackDate = new Date().toISOString().slice(0, 10);
    const prefix =
      mode === 'open'
        ? 'MGP_Open_Invoices'
        : mode === 'processed'
          ? 'MGP_Processed_Invoices'
          : 'MGP_Main_Tracker';
    const filename = (match?.[1] || `${prefix}_${fallbackDate}.${fmt}`).trim();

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

  exportProcessTrackerCsvUrl: (filterStatus: string, q: string, startDate: string, endDate: string) =>
    `${API_ENDPOINTS.trackers.list}?action=export_csv&tab=process&filter_status=${encodeURIComponent(filterStatus)}&q=${encodeURIComponent(q)}&start_date=${encodeURIComponent(startDate)}&end_date=${encodeURIComponent(endDate)}`,

  exportTransactionsCsvUrl: (q: string, startDate: string, endDate: string) =>
    `${API_ENDPOINTS.trackers.list}?action=export_csv&tab=transactions&q=${encodeURIComponent(q)}&start_date=${encodeURIComponent(startDate)}&end_date=${encodeURIComponent(endDate)}`,

  saveProcessTracker: (payload: Record<string, string | number>) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.processTracker, { action: 'save', ...payload }),

  deleteProcessTracker: (id: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.processTracker, { action: 'delete', id }),

  addTransaction: (payload: Record<string, string>) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.addTransaction, payload),

  sendPaidEmail: (formData: FormData) =>
    apiPostFormData<{
      success: boolean;
      message?: string;
      data?: { sent_to: string; cc?: string; attachments?: string[] };
    }>(API_ENDPOINTS.trackers.sendPaidEmail, formData),

  exportSalesOrdersCsvUrl: (q = '', startDate = '', endDate = '') =>
    `${API_ENDPOINTS.trackers.list}?action=export_csv&tab=sales_orders&q=${encodeURIComponent(q)}&start_date=${encodeURIComponent(startDate)}&end_date=${encodeURIComponent(endDate)}`,
};
