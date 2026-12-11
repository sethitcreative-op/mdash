import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormUrlEncoded } from '../lib/api';
import type { PaymentRow } from '../types';

export const paymentService = {
  list: (params: { q: string; status: string; mop: string; page: number; limit: number }) =>
    apiGet<{ success: boolean; data: { summary: any; rows: PaymentRow[]; total: number } }>(
      API_ENDPOINTS.payments.list,
      params
    ),

  reveal: (payId: number, password: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.payments.reveal, { pay_id: payId, password }),

  getNotes: (payId: number) => apiGet<{ success: boolean; notes: any[] }>(API_ENDPOINTS.payments.notes, { pay_id: payId }),

  addNote: (payId: number, notes: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.payments.addNote, { pay_id: payId, notes }),

  addPayment: (fields: Record<string, string>) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.payments.add, fields),

  updatePayment: (fields: Record<string, string | number>) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.payments.update, fields),

  deletePayment: (payId: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.payments.delete, { pay_id: payId }),

  runBulkPasswordResetStep: (action: string, extra: Record<string, string> = {}) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.payments.bulkPasswordReset, { action, ...extra }),

  getChargeHistory: (customerId: number) =>
    apiGet<{ success: boolean; history: any[] }>(API_ENDPOINTS.payments.chargeHistory, { customer_id: customerId }),
};
