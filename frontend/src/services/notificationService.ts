import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormUrlEncoded } from '../lib/api';
import type { NotificationItem } from '../types';

export interface NotificationListResponse {
  success: boolean;
  unread_count: number;
  total_count?: number;
  has_more?: boolean;
  notifications?: NotificationItem[];
}

export const notificationService = {
  list: (limit = 50, offset = 0) =>
    apiGet<NotificationListResponse>(API_ENDPOINTS.notifications.list, { limit, offset }),

  markRead: (notifId?: number) =>
    apiPostFormUrlEncoded(API_ENDPOINTS.notifications.markRead, notifId ? { notif_id: notifId } : { mark_all: 1 }),
};
