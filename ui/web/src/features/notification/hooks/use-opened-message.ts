import { useQuery } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { retryOnce } from '@/shared/api-client/query-time-limit'
import { useNotificationActions } from './use-notification-actions'

/** The server answers 404 for a message that was deleted, and 403 for one of another account. */
export function isNotHere(error: unknown): boolean {
  return isAxiosError(error) && (error.response?.status === 404 || error.response?.status === 403)
}

/** Reads one message, which marks it as read. The same request again changes nothing. */
export function useOpenedMessage(messageId: string) {
  const { readMessage } = useNotificationActions()

  return useQuery({
    queryKey: ['opened-message', messageId],
    queryFn: () => readMessage(messageId),
    staleTime: Infinity,
    gcTime: 0,
    retry: (count, error) => !isNotHere(error) && retryOnce(count, error),
  })
}
