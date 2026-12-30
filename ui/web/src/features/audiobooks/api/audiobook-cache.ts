import type { QueryClient } from '@tanstack/react-query'
import { expireSpokenItems } from '@/features/spoken-audio/api/spoken-items'
import { isStarted } from '@/features/spoken-audio/lib/listening'
import type { ItemResponse, PageResponse } from '@/shared/api-client/answers'
import { audiobookKeys } from '../query-keys'
import type { Audiobook, AudiobookDetail, ListeningState } from './types'

function pathOf(queryKey: readonly unknown[]): string {
  return typeof queryKey[0] === 'string' ? queryKey[0] : ''
}

/** Shows a member's new place or finished mark wherever the book is cached, before any list is read again. */
export function applyListeningState(client: QueryClient, bookId: string, listening: ListeningState): void {
  const withState = <T extends Audiobook>(book: T): T => (
    book.publicId === bookId ? { ...book, listening } : book
  )

  client.setQueriesData<ItemResponse<AudiobookDetail>>(
    { queryKey: audiobookKeys.book(bookId), exact: true },
    answer => answer && { ...answer, data: withState(answer.data) },
  )
  client.setQueriesData<PageResponse<Audiobook>>(
    { predicate: ({ queryKey }) => pathOf(queryKey) === '/api/audiobooks' },
    answer => answer && { ...answer, data: answer.data.map(withState) },
  )
  client.setQueriesData<PageResponse<Audiobook>>(
    { predicate: ({ queryKey }) => pathOf(queryKey) === '/api/user/continue-listening' },
    answer => answer && { ...answer, data: answer.data.map(withState).filter(book => isStarted(book.listening)) },
  )
}

export function invalidateAudiobooks(client: QueryClient): Promise<void> {
  return client.invalidateQueries({
    predicate: ({ queryKey }) => {
      const path = pathOf(queryKey)
      return path.startsWith('/api/audiobooks')
        || path.startsWith('/api/admin/audiobooks')
        || path === '/api/user/continue-listening'
    },
  })
}

/** After a correction, which also changes what the player opens. */
export async function invalidateCorrectedAudiobooks(client: QueryClient): Promise<void> {
  await Promise.all([invalidateAudiobooks(client), expireSpokenItems(client)])
}
