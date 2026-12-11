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

  reopenMonth: (month: string, password: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, { action: 'reopen_month', month, password }),

  overrideDueDate: (trackerId: number, dueDate: string, reason: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'override_invoice_due_date',
      mgptracker_id: trackerId,
      due_date_override: dueDate,
      reason,
    }),

  resolveReview: (trackerId: number, payload: { customer_id?: number; account_name: string; inv_no: string; date: string; total_amount: number }) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'resolve_review',
      mgptracker_id: trackerId,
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

  updateAsOfDate: (month: string, asOfDate: string, defaultAsOfDay?: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.aging.base, {
      action: 'update_as_of_date',
      month,
      as_of_date: asOfDate,
      ...(defaultAsOfDay !== undefined ? { default_as_of_day: defaultAsOfDay } : {}),
    }),

  exportCsvUrl: (month: string) =>
    `${API_ENDPOINTS.aging.base}?export=csv&month=${encodeURIComponent(month)}`,

  summaryPdfUrl: (month: string, mode: 'preview' | 'download' = 'preview') =>
    `${API_ENDPOINTS.aging.base}?export=summary_pdf&mode=${mode}&month=${encodeURIComponent(month)}`,
};
