import { API_ENDPOINTS } from '../config/endpoints';
import {
  apiGet,
  apiPostFormData,
  apiPostFormUrlEncoded,
  apiPostJson,
  getCsrfToken,
} from '../lib/api';
import type {
  CardValidationResult,
  CardValidatorConfig,
  ChargeHistoryResponse,
  CustomerPaymentProfile,
  ImportPreviewRow,
  ManualAuthPayload,
  PaymentRow,
  PaymentSecurityStatus,
} from '../types';

export const paymentService = {
  securityStatus: () =>
    apiGet<{ success: boolean; data: PaymentSecurityStatus }>(API_ENDPOINTS.payments.list, {
      action: 'security_status',
    }),

  verifySecurityCode: (code: string) =>
    apiPostJson<{ success: boolean; unlocked?: boolean; message?: string }>(
      `${API_ENDPOINTS.payments.list}?action=verify_security_code`,
      { action: 'verify_security_code', code }
    ),

  setOwnSecurityCode: (loginPassword: string, newCode: string) =>
    apiPostJson<{ success: boolean; has_code?: boolean; unlocked?: boolean; message?: string }>(
      `${API_ENDPOINTS.payments.list}?action=set_security_code`,
      { action: 'set_security_code', login_password: loginPassword, new_code: newCode }
    ),

  lockGate: () =>
    apiPostJson<{ success: boolean }>(
      `${API_ENDPOINTS.payments.list}?action=lock_gate`,
      { action: 'lock_gate' }
    ),

  list: (params: { q: string; status: string; mop: string; page: number; limit: number; customer_id?: number }) =>
    apiGet<{ success: boolean; data: { summary: any; rows: PaymentRow[]; total: number } }>(
      API_ENDPOINTS.payments.list,
      { action: 'list', ...params }
    ),

  getCustomerProfile: (customerId: number) =>
    apiGet<{ success: boolean; data: CustomerPaymentProfile }>(API_ENDPOINTS.payments.list, {
      action: 'customer_profile',
      customer_id: customerId,
    }),

  getMethodDetail: (payId: number) =>
    apiGet<{ success: boolean; data: PaymentRow }>(API_ENDPOINTS.payments.list, {
      action: 'method_detail',
      pay_id: payId,
    }),

  reveal: (payId: number, password: string) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.payments.reveal, { pay_id: payId, password }),

  getNotes: (payId: number) =>
    apiGet<{ success: boolean; notes: any[] }>(API_ENDPOINTS.payments.notes, { pay_id: payId }),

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

  getChargeHistory: (
    customerId: number,
    filters?: {
      pay_id?: number;
      last4?: string;
      q?: string;
      status?: string;
      start_date?: string;
      end_date?: string;
      doc_type?: string;
    }
  ) =>
    apiGet<{ success: boolean } & ChargeHistoryResponse>(API_ENDPOINTS.payments.chargeHistory, {
      customer_id: customerId,
      ...(filters || {}),
    }),

  manualAuthorization: (payload: ManualAuthPayload) =>
    apiPostJson<{
      success: boolean;
      message?: string;
      data: {
        proc_trackerid: number;
        trans_id?: number | null;
        trans_number: string;
        auth_code: string;
        amount: number;
        status: string;
        card_validation?: CardValidationResult | null;
        email_sent: boolean;
        email_to: string;
        email_error?: string;
        receipt_pdf_url: string;
      };
    }>(`${API_ENDPOINTS.payments.list}?action=manual_authorization`, {
      action: 'manual_authorization',
      ...payload,
    }),

  resendReceiptEmail: (payload: {
    proc_trackerid: number;
    recipient_email: string;
    cc_emails?: string;
    email_subject?: string;
    email_message?: string;
  }) =>
    apiPostJson<{ success: boolean; message?: string; data: { sent_to: string; attachments: string[] } }>(
      `${API_ENDPOINTS.payments.list}?action=resend_receipt_email`,
      { action: 'resend_receipt_email', ...payload }
    ),

  receiptPdfUrl: (procTrackerId: number, download = false) =>
    `${API_ENDPOINTS.payments.list}?action=receipt_pdf&proc_trackerid=${procTrackerId}${download ? '&download=1' : ''}`,

  parseImport: (file: File, customerId = 0) => {
    const fd = new FormData();
    fd.append('action', 'import_parse');
    fd.append('file', file);
    if (customerId > 0) {
      fd.append('customer_id', String(customerId));
    }
    return apiPostFormData<{ success: boolean; data: { rows: ImportPreviewRow[] } }>(
      `${API_ENDPOINTS.payments.list}?action=import_parse`,
      fd
    );
  },

  commitImport: (records: ImportPreviewRow[]) =>
    apiPostJson<{
      success: boolean;
      message?: string;
      data: { imported_count: number; skipped_count: number; errors: string[] };
    }>(`${API_ENDPOINTS.payments.list}?action=import_commit`, {
      action: 'import_commit',
      records,
    }),

  importTemplateUrl: () => `${API_ENDPOINTS.payments.list}?action=import_template`,

  exportAuthFormUrl: (payId: number, includeFull = false, download = true) =>
    `${API_ENDPOINTS.payments.list}?action=export_auth_form&pay_id=${payId}${includeFull ? '&include_full=1' : ''}${download ? '&download=1' : ''}`,

  getValidatorConfig: () =>
    apiGet<{ success: boolean; data: CardValidatorConfig }>(API_ENDPOINTS.payments.list, {
      action: 'validator_config',
    }),

  saveValidatorConfig: (payload: {
    api_key?: string;
    block_test_cards?: boolean;
    block_high_risk?: boolean;
  }) =>
    apiPostJson<{ success: boolean; message?: string; data: CardValidatorConfig }>(
      `${API_ENDPOINTS.payments.list}?action=save_validator_config`,
      { action: 'save_validator_config', ...payload }
    ),

  validateCard: (payload: {
    ccnum?: string;
    expiration?: string;
    pay_id?: number;
    customer_id?: number;
    force_refresh?: boolean;
  }) =>
    apiPostJson<{ success: boolean; message?: string; data: CardValidationResult }>(
      `${API_ENDPOINTS.payments.list}?action=validate_card`,
      { action: 'validate_card', ...payload }
    ),

  exportAuthFormFromInput: async (fields: Record<string, string | number | boolean>) => {
    const res = await fetch(`${API_ENDPOINTS.payments.list}?action=export_auth_form`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json; charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': getCsrfToken(),
      },
      body: JSON.stringify({ action: 'export_auth_form', ...fields }),
    });
    if (!res.ok) {
      let msg = `Export failed (${res.status})`;
      try {
        const j = await res.json();
        if (j?.message) msg = j.message;
      } catch {
        // ignore
      }
      throw new Error(msg);
    }
    const blob = await res.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    const disp = res.headers.get('Content-Disposition') || '';
    const match = disp.match(/filename="([^"]+)"/i);
    a.download = match ? match[1] : 'CC_ACH_Authorization_Form.pdf';
    document.body.appendChild(a);
    a.click();
    a.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 10000);
  },
};
