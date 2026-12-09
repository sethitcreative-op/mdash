import { API_ENDPOINTS } from '../config/endpoints';
import { ApiError, apiGet, apiPostFormUrlEncoded, apiPostJson, getCsrfToken, setCsrfToken } from '../lib/api';
import type { LoginResponse, SessionResponse } from '../types';

async function refreshCsrfToken(): Promise<void> {
  const session = await apiGet<SessionResponse>(API_ENDPOINTS.auth.session);
  if (session?.csrf_token) {
    setCsrfToken(session.csrf_token);
  }
}

async function postLoginWithCsrf(fields: Record<string, string>): Promise<LoginResponse> {
  if (!getCsrfToken()) {
    await refreshCsrfToken();
  }
  try {
    return await apiPostFormUrlEncoded<LoginResponse>(API_ENDPOINTS.auth.login, fields);
  } catch (err) {
    if (err instanceof ApiError && err.status === 403) {
      await refreshCsrfToken();
      return apiPostFormUrlEncoded<LoginResponse>(API_ENDPOINTS.auth.login, fields);
    }
    throw err;
  }
}

export const authService = {
  getSession: () => apiGet<SessionResponse>(API_ENDPOINTS.auth.session),

  logout: () => apiPostJson<{ csrf_token?: string }>(API_ENDPOINTS.auth.logout, { action: 'logout' }),

  loginWithCredentials: (email: string, password: string) =>
    postLoginWithCsrf({ email, password }),

  verifyOtp: (otpCode: string) =>
    postLoginWithCsrf({ otp_code: otpCode }),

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
