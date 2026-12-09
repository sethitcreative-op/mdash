import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet } from '../lib/api';

export const logsService = {
  list: (params: {
    source: string;
    category: string;
    q: string;
    start_date: string;
    end_date: string;
    start: number;
    length: number;
  }) => apiGet<any>(API_ENDPOINTS.logs.base, params),

  exportCsvUrl: (params: { source: string; category: string; q: string; startDate: string; endDate: string }) =>
    `${API_ENDPOINTS.logs.base}?action=export_csv&source=${encodeURIComponent(params.source)}&category=${encodeURIComponent(params.category)}&q=${encodeURIComponent(params.q)}&start_date=${encodeURIComponent(params.startDate)}&end_date=${encodeURIComponent(params.endDate)}`,
};
