import { useInfiniteQuery, useQuery } from '@tanstack/react-query'
import { untilReady } from '@/features/reader/services/until-ready'
import type { PageResponse } from '@/shared/api-client/answers'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { bookFiles, bookShow, bookTextSearch } from '@/shared/api-client/gen/endpoints'
import { retryOnce } from '@/shared/api-client/query-time-limit'
import { SectionText } from '../../../../../book-view/src/index.ts'
import type { BookDetail, BookFind } from '../api/types'
import { isRefused } from '../lib/refusals'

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
    queryFn: async ({ signal }) => (await bookShow(bookId, { signal })).data as BookDetail,
    staleTime: Infinity,
    gcTime: 0,
  })
}

/** The address of the prepared files, once the server has them, and a new one before it runs out. */
export function useBookFiles(bookId: string, enabled: boolean) {
  return useQuery({
    queryKey: ['book-files', bookId],
    queryFn: async ({ signal }) => {
      const since = Date.now()
      const { data } = await untilReady(() => bookFiles(bookId, { signal }), signal, () => since)

      return data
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

/**
 * The text of a section, whose characters are those of every place in it. The browser keeps the file, which the pages load
 * as well.
 *
 * @param files the address of the prepared files
 */
export function useSectionText(files: string, section: number) {
  return useQuery({
    queryKey: ['book-section-text', files, section],
    queryFn: async ({ signal }) => {
      const { data } = await AXIOS_INSTANCE.get<string>(`${files}${section}.xhtml`, { responseType: 'text', signal })

      return new SectionText(new DOMParser().parseFromString(data, 'application/xhtml+xml').body)
    },
    staleTime: Infinity,
    retry: false,
  })
}

/** The finds of the words in a book, in its order. They come in parts, up to as many as somebody goes through. */
export function useBookSearch(bookId: string, query: string) {
  return useInfiniteQuery({
    queryKey: ['book-search', bookId, query],
    queryFn: async ({ pageParam: page, signal }) => (
      await bookTextSearch(bookId, { q: query, page, limit: FINDS_AT_ONCE }, { signal }) as PageResponse<BookFind>
    ),
    initialPageParam: 1,
    getNextPageParam: ({ meta: { current_page: page, last_page: last } }) => (
      page < last && page * FINDS_AT_ONCE < MOST_FINDS ? page + 1 : undefined
    ),
    enabled: query !== '',
    staleTime: Infinity,
  })
}
