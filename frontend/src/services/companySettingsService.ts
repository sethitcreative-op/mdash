import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostJson } from '../lib/api';
import type { CompanySettings } from '../types';

export const companySettingsService = {
  get: () =>
    apiGet<{ success: boolean; data: Partial<CompanySettings> }>(API_ENDPOINTS.companySettings.base, {
      action: 'get',
    }),

  save: (formData: FormData) =>
    apiPostFormData<{ success: boolean; data: CompanySettings; message?: string }>(
      `${API_ENDPOINTS.companySettings.base}?action=save`,
      formData
    ),

  requestAdminEmailOtp: (currentPassword: string) =>
    apiPostJson<{
      success: boolean;
      data?: { otp_required?: boolean; target_email_hint?: string };
      message?: string;
    }>(`${API_ENDPOINTS.companySettings.base}?action=request_admin_email_otp`, {
      action: 'request_admin_email_otp',
      current_password: currentPassword,
    }),
};
