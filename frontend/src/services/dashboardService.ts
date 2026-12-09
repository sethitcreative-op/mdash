import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostJson } from '../lib/api';
import type { DashboardData } from '../types';

export const dashboardService = {
  getDashboard: (filterType: 'today' | 'week' | 'month' | 'year', monthValue: string) =>
    apiGet<{ success: boolean; data: DashboardData }>(API_ENDPOINTS.dashboard.base, {
      filter_type: filterType,
      month_value: monthValue,
    }),

  updateGoal: (filterType: 'today' | 'week' | 'month' | 'year', monthValue: string, goalAmount: string) =>
    apiPostJson<{ success: boolean; message?: string }>(API_ENDPOINTS.dashboard.updateGoal, {
      action: 'update_goal',
      filter_type: filterType,
      month_value: monthValue,
      goal_amount: goalAmount,
    }),

  getRoleDashboard: (roleScope: 'admin' | 'receivable' | 'operations' | 'acc' | 'mem', params: Record<string, any> = {}) =>
    apiGet(API_ENDPOINTS.dashboard.roleAccess, { role: roleScope, action: 'dashboard', ...params }),
};
