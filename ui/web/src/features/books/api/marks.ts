import { useMemo } from 'react'
import { isAxiosError } from 'axios'
import {
  keepPreviousData,
  useMutation,
  useMutationState,
  useQuery,
  useQueryClient,
  type QueryClient,
} from '@tanstack/react-query'
import { retryRead, type ItemResponse, type PageResponse } from '@/shared/api-client/answers'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { withBookMarkChange, type BookMarkChange } from '../lib/book-marks'
import { bookKeys, type BookMarkListParams } from '../query-keys'
import type { BookMark, MarkInBook } from './types'

const NO_MARKS: BookMark[] = []

const MARK_CHANGES = 'book-mark-changes'

const markChanges = (bookId: string) => [MARK_CHANGES, bookId] as const

/**
 * A mark that was changed before the server had answered for it is known by its key alone. The changes run
 * one after the other, so its id is there when this one is sent.
 */
function withStoredId(client: QueryClient, bookId: string, change: BookMarkChange): BookMarkChange {
  if (change.action !== 'change' && change.action !== 'remove') return change
  const added = client.getMutationCache().find<BookMark | null, Error, BookMarkChange>({
    mutationKey: markChanges(bookId),
    predicate: ({ state: { variables } }) => {
      const sent = variables as BookMarkChange | undefined

      return sent !== undefined && 'key' in sent && sent.key === change.markId
    },
  })

  return { ...change, markId: added?.state.data?.publicId ?? change.markId }
}

async function fetchMarks(bookId: string, signal?: AbortSignal): Promise<ItemResponse<BookMark[]>> {
  const response = await AXIOS_INSTANCE.get<ItemResponse<BookMark[]>>(apiPath`/api/books/${bookId}/marks`, { signal })

  return response.data
}

/**
 * The member's marks in a book, with the changes that the server has not answered yet. A refused change is
 * gone from them again, whatever was read in the meantime.
 */
export function useBookMarks(bookId: string) {
  const client = useQueryClient()
  const { data, isPending, isLoadingError, refetch } = useQuery({
    queryKey: bookKeys.marks(bookId),
    queryFn: ({ signal }) => fetchMarks(bookId, signal),
    retry: retryRead,
  })
  const changes = useMutationState({
    filters: { mutationKey: markChanges(bookId), status: 'pending' },
    select: ({ state }) => withStoredId(client, bookId, state.variables as BookMarkChange),
  })
  const stored = data?.data ?? NO_MARKS
  const marks = useMemo(
    () => changes.reduce<BookMark[]>((changed, change) => withBookMarkChange(changed, change), [...stored]),
    [stored, changes],
  )

  return { marks, isPending, isLoadingError, refetch }
}

/**
 * Adds a highlight once. Every request adds one, so when it is unclear whether the server took the first
 * one, its marks are read instead of asking again.
 */
async function addHighlight(bookId: string, change: BookMarkChange & { action: 'highlight' }): Promise<BookMark> {
  const { passage: { section, start, end }, color, note } = change
  try {
    const response = await AXIOS_INSTANCE.post<ItemResponse<BookMark>>(
      apiPath`/api/books/${bookId}/highlights`,
      { section, start, end, color, note },
    )

    return response.data.data
  } catch (error) {
    const status = isAxiosError(error) ? error.response?.status : undefined
    if (!isAxiosError(error) || (status !== undefined && status < 500)) throw error
    const { data } = await fetchMarks(bookId).catch(() => ({ data: NO_MARKS }))
    const added = data.find(mark => (
      mark.section === section && mark.start === start && mark.end === end && mark.color === color
    ))
    if (!added) throw error

    return added
  }
}

async function sendChange(bookId: string, change: BookMarkChange): Promise<BookMark | null> {
  switch (change.action) {
    case 'bookmark': {
      const { place: { section, character }, note } = change
      const response = await AXIOS_INSTANCE.put<ItemResponse<BookMark>>(
        apiPath`/api/books/${bookId}/bookmarks/${section}/${character}`,
        note === undefined ? {} : { note },
      )

      return response.data.data
    }
    case 'highlight':
      return addHighlight(bookId, change)
    case 'change': {
      const { markId, note, color } = change
      const response = await AXIOS_INSTANCE.put<ItemResponse<BookMark>>(apiPath`/api/books/marks/${markId}`, { note, color })

      return response.data.data
    }
    case 'remove':
      await AXIOS_INSTANCE.delete(apiPath`/api/books/marks/${change.markId}`)

      return null
  }
}

/** Changes the marks of a book, one after the other, so that the last press counts. */
export function useChangeBookMarks(bookId: string) {
  const client = useQueryClient()
  return useMutation({
    mutationKey: markChanges(bookId),
    scope: { id: markChanges(bookId).join() },
    mutationFn: (change: BookMarkChange) => sendChange(bookId, withStoredId(client, bookId, change)),
    onSuccess: (answer, sent) => {
      const change = withStoredId(client, bookId, sent)
      client.setQueryData<ItemResponse<BookMark[]>>(bookKeys.marks(bookId), stored => (
        stored && { data: withBookMarkChange(stored.data, change, answer) }
      ))
      client.setQueriesData<PageResponse<MarkInBook>>({ queryKey: ['/api/user/book-marks'] }, listed => listed && {
        ...listed,
        data: listed.data.flatMap(mark => {
          if (change.action === 'remove' && change.markId === mark.publicId) return []

          return mark.publicId === answer?.publicId ? { ...mark, ...answer } : mark
        }),
      })
      client.invalidateQueries({ queryKey: bookKeys.marks(bookId) }).catch(() => undefined)
      client.invalidateQueries({ queryKey: ['/api/user/book-marks'] }).catch(() => undefined)
    },
  })
}

/** The member's marks in all books, the last changed first, without those that are being removed. */
export function useAllBookMarks(params: BookMarkListParams) {
  const removed = useMutationState({
    filters: { mutationKey: [MARK_CHANGES], status: 'pending' },
    select: ({ state }) => {
      const change = state.variables as BookMarkChange

      return change.action === 'remove' ? change.markId : null
    },
  })
  const { data, isPending, isLoadingError, refetch } = useQuery({
    queryKey: bookKeys.allMarks(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<MarkInBook>>('/api/user/book-marks', { params, signal })
      return response.data
    },
    placeholderData: keepPreviousData,
    retry: retryRead,
  })
  const marks = useMemo(() => data?.data.filter(({ publicId }) => !removed.includes(publicId)) ?? [], [data, removed])

  return { marks, meta: data?.meta, isPending, isLoadingError, refetch }
}
