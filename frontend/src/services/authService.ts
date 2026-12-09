import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormUrlEncoded, apiPostJson } from '../lib/api';
import type { LoginResponse, SessionResponse } from '../types';

export const authService = {
  getSession: () => apiGet<SessionResponse>(API_ENDPOINTS.auth.session),

  logout: () => apiPostJson<{ csrf_token?: string }>(API_ENDPOINTS.auth.logout, { action: 'logout' }),

  loginWithCredentials: (email: string, password: string) =>
    apiPostFormUrlEncoded<LoginResponse>(API_ENDPOINTS.auth.login, { email, password }),

  verifyOtp: (otpCode: string) =>
    apiPostFormUrlEncoded<LoginResponse>(API_ENDPOINTS.auth.login, { otp_code: otpCode }),

  verifyUniversalPassword: (universalPwd: string) =>
    apiPostFormUrlEncoded<{ success: boolean; message?: string }>(API_ENDPOINTS.auth.changePassword, {
      action: 'verify_universal',
      universal_pwd: universalPwd,
    }),

  updateOwnPassword: (newPwd: string) =>
    apiPostFormUrlEncoded<{ success: boolean; message?: string }>(API_ENDPOINTS.auth.changePassword, {
      action: 'update_password',
      new_pwd: newPwd,
    }),
};
