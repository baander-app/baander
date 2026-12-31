import { useInfiniteQuery, useQuery } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { apiErrorReason } from '@/features/auth/lib/parse-api-error'
import { untilReady } from '@/features/reader/services/until-ready'
import type { ItemResponse, PageResponse } from '@/shared/api-client/answers'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { retryOnce } from '@/shared/api-client/query-time-limit'
import type { BookDetail, BookFilesAddress, BookFind, BookState } from '../api/types'

/** How long before its end an address is asked for again. */
const AHEAD_MS = 10 * 60_000
/** The least and the most that a new address waits for. A timer holds no more than 24 days. */
const [SOON_MS, LATE_MS] = [60_000, 24 * 3_600_000]

const FINDS_AT_ONCE = 100
/** More finds than anybody goes through. The list says how many there are. */
const MOST_FINDS = 500

/**
 * The book as it stands when the reader opens. Nothing cached answers it, because another device may have
 * reported a later place, and nothing refreshes it, because a report must not turn an open page.
 */
export function useOpenedBook(bookId: string) {
  return useQuery({
    queryKey: ['book-opened', bookId],
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<BookDetail>>(apiPath`/api/books/${bookId}`, { signal })
      return response.data.data
    },
    staleTime: Infinity,
    gcTime: 0,
  })
}

/** Whether the server has said for good that it cannot open the book, or that it is not there. */
export function isRefused(error: unknown): boolean {
  const status = isAxiosError(error) ? error.response?.status : undefined

  return status !== undefined && status < 500
}

/** Why the server does not open the book, when it says so. */
export function refusedState(error: unknown): BookState | null {
  const reason = apiErrorReason(error)

  return reason === 'damaged' || reason === 'protected' || reason === 'unsupported' ? reason : null
}

/** The address of the prepared files, once the server has them, and a new one before it runs out. */
export function useBookFiles(bookId: string, enabled: boolean) {
  return useQuery({
    queryKey: ['book-files', bookId],
    queryFn: async ({ signal }) => {
      const since = Date.now()
      const response = await untilReady(
        () => AXIOS_INSTANCE.get<ItemResponse<BookFilesAddress>>(apiPath`/api/books/${bookId}/files`, { signal }),
        signal,
        () => since,
      )

      return response.data.data
    },
    enabled,
    staleTime: Infinity,
    gcTime: 0,
    refetchInterval: ({ state: { data } }) => (
      data ? Math.max(SOON_MS, Math.min(Date.parse(data.expiresAt) - Date.now() - AHEAD_MS, LATE_MS)) : false
    ),
    refetchIntervalInBackground: true,
    retry: (count, error) => !isRefused(error) && retryOnce(count, error),
  })
}

/** The finds of the words in a book, in its order. They come in parts, up to as many as somebody goes through. */
export function useBookSearch(bookId: string, query: string) {
  return useInfiniteQuery({
    queryKey: ['book-search', bookId, query],
    queryFn: async ({ pageParam: page, signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<BookFind>>(
        apiPath`/api/books/${bookId}/search`,
        { params: { q: query, page, limit: FINDS_AT_ONCE }, signal },
      )

      return response.data
    },
    initialPageParam: 1,
    getNextPageParam: ({ meta: { current_page: page, last_page: last } }) => (
      page < last && page * FINDS_AT_ONCE < MOST_FINDS ? page + 1 : undefined
    ),
    enabled: query !== '',
    staleTime: Infinity,
  })
}
