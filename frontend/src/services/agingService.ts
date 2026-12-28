import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormUrlEncoded } from '../lib/api';

export const agingService = {
  fetchReport: (month: string) =>
    apiGet<any>(API_ENDPOINTS.aging.base, { action: 'fetch_report', month }),

  fetchPharmacyDetails: (month: string, pharmacyKey: string) =>
    apiGet<any>(API_ENDPOINTS.aging.base, {
      action: 'fetch_pharmacy_details',
      month,
      pharmacy_key: pharmacyKey,
    }),

  closeMonth: (month: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, { action: 'close_month', month }),

  reopenMonth: (month: string, password: string, reason = '') =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'reopen_month',
      month,
      password,
      reason,
    }),

  overrideDueDate: (trackerId: number, dueDate: string, reason: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'override_invoice_due_date',
      mgptracker_id: trackerId,
      due_date_override: dueDate,
      reason,
    }),

  resolveReview: (
    trackerId: number,
    payload: {
      customer_id?: number;
      account_name: string;
      inv_no: string;
      date: string;
      total_amount: number;
      payment_status?: string;
      notes?: string;
    }
  ) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'resolve_review',
      mgptracker_id: trackerId,
      ...payload,
    }),

  dismissReview: (trackerId: number, mode: 'cancel' | 'delete', reason = '') =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'dismiss_review',
      mgptracker_id: trackerId,
      mode,
      reason,
    }),

  updateUnappliedPayment: (
    procTrackerId: number,
    payload: {
      customer_id?: number;
      pharmacy_name: string;
      inv_number: string;
      date: string;
      processed_amount: number;
      status: string;
      notes?: string;
    }
  ) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'update_unapplied_payment',
      proc_trackerid: procTrackerId,
      ...payload,
    }),

  updateCustomerTerms: (customerId: number, termsLabel: string, termsDays: number, reason: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'update_customer_terms',
      customer_id: customerId,
      terms_label: termsLabel,
      terms_days: termsDays,
      reason,
    }),

  bulkUpdateCustomerTerms: (customerIds: number[], termsLabel: string, termsDays: number, reason: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'bulk_update_customer_terms',
      customer_ids: customerIds.join(','),
      terms_label: termsLabel,
      terms_days: termsDays,
      reason,
    }),

  invoiceFileUrl: (file: string, mode: 'preview' | 'download' = 'preview') =>
    `${API_ENDPOINTS.aging.base}?action=invoice_file&file=${encodeURIComponent(file)}&mode=${mode}`,

  creditMemoFileUrl: (file: string, mode: 'preview' | 'download' = 'preview') =>
    `${API_ENDPOINTS.aging.base}?action=credit_memo_file&file=${encodeURIComponent(file)}&mode=${mode}`,

  incidentReportFileUrl: (file: string, mode: 'preview' | 'download' = 'preview') =>
    `${API_ENDPOINTS.aging.base}?action=incident_report_file&file=${encodeURIComponent(file)}&mode=${mode}`,

  updateAsOfDate: (month: string, asOfDate: string, defaultAsOfDay?: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'update_as_of_date',
      month,
      as_of_date: asOfDate,
      ...(defaultAsOfDay !== undefined ? { default_as_of_day: defaultAsOfDay } : {}),
    }),

  exportUrl: (options: {
    month: string;
    format?: 'xlsx' | 'xls' | 'csv';
    search?: string;
    quickFilter?: string;
    onlyNeedsReview?: boolean;
    sortCol?: string;
    sortDir?: 'asc' | 'desc';
  }) => {
    const fmt = options.format || 'xlsx';
    const params = new URLSearchParams();
    params.set('export', fmt);
    params.set('month', options.month);
    if (options.search && options.search.trim() !== '') {
      params.set('search', options.search.trim());
    }
    if (options.quickFilter && options.quickFilter !== 'all') {
      params.set('quick_filter', options.quickFilter);
    }
    if (options.onlyNeedsReview) {
      params.set('only_needs_review', '1');
    }
    if (options.sortCol && options.sortCol !== 'pharmacy_name') {
      params.set('sort_col', options.sortCol);
    }
    if (options.sortDir && options.sortDir !== 'asc') {
      params.set('sort_dir', options.sortDir);
    }
    return `${API_ENDPOINTS.aging.base}?${params.toString()}`;
  },

  downloadExport: async (options: {
    month: string;
    format?: 'xlsx' | 'xls' | 'csv';
    search?: string;
    quickFilter?: string;
    onlyNeedsReview?: boolean;
    sortCol?: string;
    sortDir?: 'asc' | 'desc';
  }) => {
    const fmt = options.format || 'xlsx';
    const url = agingService.exportUrl(options);
    const { apiGetBlob } = await import('../lib/api');
    const { blob, filename } = await apiGetBlob(url, `MGP_Aging_Report_${options.month}.${fmt}`);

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

  exportCsvUrl: (month: string) =>
    `${API_ENDPOINTS.aging.base}?export=csv&month=${encodeURIComponent(month)}`,

  summaryPdfUrl: (options: {
    month: string;
    mode?: 'preview' | 'download';
    search?: string;
    quickFilter?: string;
    onlyNeedsReview?: boolean;
    sortCol?: string;
    sortDir?: 'asc' | 'desc';
  }) => {
    const params = new URLSearchParams();
    params.set('export', 'summary_pdf');
    params.set('mode', options.mode || 'preview');
    params.set('month', options.month);
    if (options.search && options.search.trim() !== '') {
      params.set('search', options.search.trim());
    }
    if (options.quickFilter && options.quickFilter !== 'all') {
      params.set('quick_filter', options.quickFilter);
    }
    if (options.onlyNeedsReview) {
      params.set('only_needs_review', '1');
    }
    if (options.sortCol && options.sortCol !== 'pharmacy_name') {
      params.set('sort_col', options.sortCol);
    }
    if (options.sortDir && options.sortDir !== 'asc') {
      params.set('sort_dir', options.sortDir);
    }
    return `${API_ENDPOINTS.aging.base}?${params.toString()}`;
  },
};
