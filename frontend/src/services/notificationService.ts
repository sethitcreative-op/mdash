import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormUrlEncoded } from '../lib/api';
import type { NotificationItem } from '../types';

export const notificationService = {
  list: (limit = 12) =>
    apiGet<{ success: boolean; unread_count: number; notifications?: NotificationItem[] }>(
      API_ENDPOINTS.notifications.list,
      { limit }
    ),

  markRead: (notifId?: number) =>
    apiPostFormUrlEncoded(API_ENDPOINTS.notifications.markRead, notifId ? { notif_id: notifId } : { mark_all: 1 }),
};
