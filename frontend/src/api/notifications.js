import { api } from './client';

export const notificationsApi = {
    list: (params = {}) => api.get('/notifications', { params }).then((r) => r.data),
    markRead: (id) => api.post(`/notifications/${id}/read`).then((r) => r.data.data),
    markAllRead: () => api.post('/notifications/read-all').then((r) => r.data.data),
    remove: (id) => api.delete(`/notifications/${id}`),
};
