import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostJson } from '../lib/api';

export interface RecycleBinItem {
  id: number;
  entity_type: string;
  entity_id: string;
  module_label: string;
  display_label: string;
  summary: Record<string, string>;
  related_files: string[];
  is_restorable: boolean;
  restore_mode: 'soft' | 'snapshot' | 'metadata' | string;
  deleted_by_id: number | null;
  deleted_by_name: string;
  deleted_reason: string;
  deleted_at: string;
  expires_at: string | null;
  days_left: number | null;
}

export interface RecycleBinModuleOption {
  entity_type: string;
  module_label: string;
  count: number;
}

export interface RecycleBinListResponse {
  rows: RecycleBinItem[];
  total: number;
  page: number;
  limit: number;
  retention_days: number;
  purged_count: number;
  modules: RecycleBinModuleOption[];
  deleted_by_options: string[];
}

export const adminOpsService = {
  listJunkFiles: () => apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.adminOps.base, { action: 'junk_files' }),

  listRecycleBin: (params: {
    q?: string;
    entity_type?: string;
    deleted_by?: string;
    start_date?: string;
    end_date?: string;
    page?: number;
    limit?: number;
  }) =>
    apiGet<{ success: boolean; data: RecycleBinListResponse }>(API_ENDPOINTS.adminOps.base, {
      action: 'recycle_bin_list',
      q: params.q || '',
      entity_type: params.entity_type || 'ALL',
      deleted_by: params.deleted_by || 'ALL',
      start_date: params.start_date || '',
      end_date: params.end_date || '',
      page: params.page || 1,
      limit: params.limit || 25,
    }),

  getRecycleBinDetail: (id: number) =>
    apiGet<{ success: boolean; data: RecycleBinItem }>(API_ENDPOINTS.adminOps.base, {
      action: 'recycle_bin_detail',
      id,
    }),

  restoreRecycleBinItem: (id: number) =>
    apiPostJson<{ success: boolean; data?: { id: number; display_label: string; module_label: string }; message?: string }>(
      `${API_ENDPOINTS.adminOps.base}?action=recycle_bin_restore`,
      { action: 'recycle_bin_restore', id },
    ),

  bulkRestoreRecycleBin: (ids: number[]) =>
    apiPostJson<{ success: boolean; data?: { restored: number; skipped: number; errors: string[] }; message?: string }>(
      `${API_ENDPOINTS.adminOps.base}?action=recycle_bin_bulk_restore`,
      { action: 'recycle_bin_bulk_restore', ids },
    ),

  deleteRecycleBinItem: (id: number) =>
    apiPostJson<{ success: boolean; data?: { id: number; display_label: string; module_label: string }; message?: string }>(
      `${API_ENDPOINTS.adminOps.base}?action=recycle_bin_delete`,
      { action: 'recycle_bin_delete', id },
    ),

  bulkDeleteRecycleBin: (ids: number[]) =>
    apiPostJson<{ success: boolean; data?: { deleted: number; failed: number }; message?: string }>(
      `${API_ENDPOINTS.adminOps.base}?action=recycle_bin_bulk_delete`,
      { action: 'recycle_bin_bulk_delete', ids },
    ),

  listTraining: () => apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.adminOps.base, { action: 'training_list' }),

  uploadTraining: (title: string, description: string, file: File) => {
    const fd = new FormData();
    fd.append('action', 'training_upload');
    fd.append('title', title || 'Untitled');
    fd.append('description', description);
    fd.append('file', file);
    return apiPostFormData<any>(`${API_ENDPOINTS.adminOps.base}?action=training_upload`, fd);
  },

  deleteTraining: (id: number) =>
    apiPostJson<any>(`${API_ENDPOINTS.adminOps.base}?action=training_delete`, {
      action: 'training_delete',
      id,
    }),

  listUsers: () => apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.adminOps.base, { action: 'users_list' }),

  saveUser: (empId: number, fd: FormData) => {
    const url = empId > 0 ? API_ENDPOINTS.adminOps.updateUser : API_ENDPOINTS.adminOps.addUser;
    return apiPostFormData<any>(url, fd);
  },

  requestVaultCodeOtp: (empId: number) =>
    apiPostJson<{ success: boolean; data?: { emp_id: number; email: string; expires_in: number }; message?: string }>(
      `${API_ENDPOINTS.adminOps.base}?action=request_vault_code_otp`,
      { action: 'request_vault_code_otp', emp_id: empId },
    ),

  changeVaultCodeWithOtp: (empId: number, otpCode: string, newCode: string) =>
    apiPostJson<{ success: boolean; data?: { emp_id: number; has_payment_code: number }; message?: string }>(
      `${API_ENDPOINTS.adminOps.base}?action=change_vault_code`,
      { action: 'change_vault_code', emp_id: empId, otp_code: otpCode, new_code: newCode },
    ),
};
