import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostFormUrlEncoded } from '../lib/api';

export const creditMemoService = {
  list: (params: { q: string; page: number; limit: number }) =>
    apiGet<{ success: boolean; data: { rows: any[]; total: number } }>(API_ENDPOINTS.creditMemos.adminOps, {
      action: 'credit_memos',
      ...params,
    }),

  uploadPdf: (customerName: string, file: File) => {
    const fd = new FormData();
    fd.append('customer_name', customerName);
    fd.append('credit_memo_pdf', file);
    return apiPostFormData<any>(API_ENDPOINTS.creditMemos.upload, fd);
  },

  deleteRow: (id: number) =>
    apiPostFormUrlEncoded<any>(API_ENDPOINTS.creditMemos.delete, { creditmemo_id: id }),
};
