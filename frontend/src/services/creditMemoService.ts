import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostFormUrlEncoded } from '../lib/api';

export const creditMemoService = {
  list: (params: {
    q: string;
    status?: string;
    customer_id?: number;
    page: number;
    limit: number;
    locate_id?: number;
    locate_code?: string;
  }) =>
    apiGet<{
      success: boolean;
      data: { rows: any[]; total: number; resolved_page?: number; located_id?: number; summary?: any };
    }>(
      API_ENDPOINTS.creditMemos.adminOps,
      {
        action: 'credit_memos',
        ...params,
      }
    ),

  uploadPdf: (customerName: string, file: File) => {
    const fd = new FormData();
    fd.append('customer_name', customerName);
    fd.append('credit_memo_pdf', file);
    return apiPostFormData<any>(API_ENDPOINTS.creditMemos.upload, fd);
  },

  updateRow: (payload: {
    creditmemo_id: number;
    pharmacy_name?: string;
    date: string;
    credit_no: string;
    balance_credit: number;
  }) => apiPostFormUrlEncoded<any>(API_ENDPOINTS.creditMemos.update, payload),

  uploadIr: (creditmemoId: number, file: File) => {
    const fd = new FormData();
    fd.append('creditmemo_id', String(creditmemoId));
    fd.append('incident_report_pdf', file);
    return apiPostFormData<any>(API_ENDPOINTS.creditMemos.uploadIr, fd);
  },

  deleteRow: (id: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.creditMemos.delete, { creditmemo_id: id }),
};
