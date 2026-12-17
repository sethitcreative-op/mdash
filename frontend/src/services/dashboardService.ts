import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostJson } from '../lib/api';
import type { DashboardData } from '../types';

export const dashboardService = {
  getDashboard: (filterType: 'today' | 'week' | 'month' | 'year', monthValue: string, yearValue = '') =>
    apiGet<{ success: boolean; data: DashboardData }>(API_ENDPOINTS.dashboard.base, {
      filter_type: filterType,
      month_value: monthValue,
      ...(yearValue ? { year_value: yearValue } : {}),
    }),

  updateGoal: (
    filterType: 'today' | 'week' | 'month' | 'year',
    monthValue: string,
    goalAmount: string,
    yearValue = '',
  ) =>
    apiPostJson<{ success: boolean; message?: string }>(API_ENDPOINTS.dashboard.updateGoal, {
      action: 'update_goal',
      filter_type: filterType,
      month_value: monthValue,
      ...(yearValue ? { year_value: yearValue } : {}),
      goal_amount: goalAmount,
    }),

  getRoleDashboard: (roleScope: 'admin' | 'receivable' | 'operations' | 'acc' | 'mem', params: Record<string, any> = {}) =>
    apiGet(API_ENDPOINTS.dashboard.roleAccess, { role: roleScope, action: 'dashboard', ...params }),
};
