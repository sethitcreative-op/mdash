import { API_ENDPOINTS } from '../config/endpoints';
import { apiGet, apiPostFormData, apiPostFormUrlEncoded } from '../lib/api';

export const chatService = {
  getRoster: () => apiGet<{ success: boolean; users: any[] }>(API_ENDPOINTS.chat.roster),

  getUnreadCount: () => apiGet<{ success: boolean; unread_count?: number; count?: number }>(API_ENDPOINTS.chat.unreadCount),

  getMessages: (userId: number) => apiGet<{ success: boolean; messages: any[] }>(API_ENDPOINTS.chat.messages, { user_id: userId }),

  markAsRead: (senderId: number) =>
    apiPostFormUrlEncoded(API_ENDPOINTS.chat.markRead, { sender_id: senderId }),

  sendMessage: (recipientId: number, message: string, attachment: File | null) => {
    const fd = new FormData();
    fd.append('recipient', String(recipientId));
    fd.append('message', message);
    if (attachment) fd.append('attachment', attachment);
    return apiPostFormData<any>(API_ENDPOINTS.chat.send, fd);
  },
};
