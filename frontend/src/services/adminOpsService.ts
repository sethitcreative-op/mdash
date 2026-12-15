import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostJson } from '../lib/api';

export const adminOpsService = {
  listJunkFiles: () => apiGet<{ success: boolean; data: any[] }>(API_ENDPOINTS.adminOps.base, { action: 'junk_files' }),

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
