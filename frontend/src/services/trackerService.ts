import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostFormUrlEncoded } from '../lib/api';

export const trackerService = {
  list: (action: string, params: Record<string, string | number | boolean | null | undefined>) =>
    apiGet<{ success: boolean; data: { rows: any[]; total: number } }>(API_ENDPOINTS.trackers.list, {
      action,
      ...params,
    }),

  saveMainTracker: (payload: Record<string, string>) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.updateMain, payload),

  deleteMainTracker: (trackerId: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.deleteMain, { tracker_id: trackerId }),

  fetchMainTrackerHistory: (id: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.trackers.updateMain, { action: 'fetch_history', id }),

  exportMainTrackerCsvUrl: (q: string, startDate: string, endDate: string, mode: 'all' | 'open' | 'processed' = 'all') =>
    `${API_ENDPOINTS.trackers.list}?action=export_csv&tab=main&mode=${encodeURIComponent(mode)}&q=${encodeURIComponent(q)}&start_date=${encodeURIComponent(startDate)}&end_date=${encodeURIComponent(endDate)}`,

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
