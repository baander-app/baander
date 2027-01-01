import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'

export interface NotificationItem {
  publicId: string
  category: 'security' | 'background_jobs' | 'media_changes' | 'admin_operations' | 'party' | 'podcasts'
  eventType: string
  title: string | null
  body: string | null
  parameters: Record<string, unknown> | null
  /** The public ID of the party a party notification invites to; null for any other notification. */
  party: string | null
  /** The public IDs of the show with new episodes and, when it is a single one, of the episode; null for any other notification. */
  podcast: { show: string; episode: string | null } | null
  isRead: boolean
  createdAt: string
}

export interface NotificationListResponse {
  data: NotificationItem[]
  nextCursor: string | null
}

export interface UnreadCountResponse {
  data: { count: number }
}

export const notificationApi = {
  list: (params?: { cursor?: string; limit?: number; category?: string; unread?: boolean }, signal?: AbortSignal) =>
    AXIOS_INSTANCE.get<NotificationListResponse>('/api/notifications/', { params, signal }).then((r) => r.data),

  unreadCount: (signal?: AbortSignal) =>
    AXIOS_INSTANCE.get<UnreadCountResponse>('/api/notifications/unread-count', { signal }).then((r) => r.data.data.count),

  /** Answers the message, also one that the list leaves out. */
  markRead: (publicId: string) =>
    AXIOS_INSTANCE.patch<{ data: NotificationItem }>(apiPath`/api/notifications/${publicId}/read`).then((r) => r.data.data),

  markAllRead: () =>
    AXIOS_INSTANCE.patch('/api/notifications/read-all'),

  delete: (publicId: string) =>
    AXIOS_INSTANCE.delete(apiPath`/api/notifications/${publicId}`),
}
