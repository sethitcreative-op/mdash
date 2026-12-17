import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostJson } from '../lib/api';
import type { CustomerRow } from '../types';

export const customerService = {
  list: (params: { q: string; status: string; rep: string; stage?: string; page: number; limit: number }) =>
    apiGet<{ success: boolean; data: { rows: CustomerRow[]; total: number; reps: string[] } }>(
      API_ENDPOINTS.customers.base,
      params
    ),

  getDetail: (id: number) =>
    apiGet<{ success: boolean; data: any }>(API_ENDPOINTS.customers.base, { action: 'detail', id }),

  addNote: (customerId: number, notes: string) =>
    apiPostJson<{ success: boolean; message?: string }>(API_ENDPOINTS.customers.base, {
      action: 'add_note',
      customer_id: customerId,
      notes,
    }),

  archive: (customerId: number) =>
    apiPostJson<{ success: boolean; message?: string }>(API_ENDPOINTS.customers.base, {
      action: 'delete',
      customer_id: customerId,
    }),

  restore: (customerId: number) =>
    apiPostJson<{ success: boolean; message?: string }>(API_ENDPOINTS.customers.base, {
      action: 'restore',
      customer_id: customerId,
    }),
};
