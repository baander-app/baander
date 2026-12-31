import type { QueryClient } from '@tanstack/react-query'
import type { ItemResponse, PageResponse } from '@/shared/api-client/answers'
import { isBeingRead } from '../lib/book-state'
import { bookKeys } from '../query-keys'
import type { Book, BookDetail, BookReading } from './types'

function pathOf(queryKey: readonly unknown[]): string {
  return typeof queryKey[0] === 'string' ? queryKey[0] : ''
}

/** Shows a member's new place or read mark wherever the book is cached, before any list is read again. */
export function applyBookReading(client: QueryClient, bookId: string, { place, ...reading }: BookReading): void {
  const withState = (book: Book): Book => (book.publicId === bookId ? { ...book, reading } : book)

  client.setQueryData<ItemResponse<BookDetail>>(
    bookKeys.book(bookId),
    answer => answer && { ...answer, data: { ...answer.data, reading: { ...reading, place } } },
  )
  client.setQueriesData<PageResponse<Book>>(
    { predicate: ({ queryKey }) => pathOf(queryKey) === '/api/books' },
    answer => answer && { ...answer, data: answer.data.map(withState) },
  )
  client.setQueriesData<PageResponse<Book>>(
    { predicate: ({ queryKey }) => pathOf(queryKey) === '/api/user/continue-reading/books' },
    answer => answer && { ...answer, data: answer.data.map(withState).filter(book => isBeingRead(book.reading)) },
  )
}

const isMarks = (path: string) => path === '/api/user/book-marks' || /^\/api\/books\/[^/]+\/marks$/.test(path)

/** After a turn: what shows how far a member is. */
export function invalidateReadBooks(client: QueryClient): Promise<void> {
  return client.invalidateQueries({
    predicate: ({ queryKey }) => {
      const path = pathOf(queryKey)

      return (path.startsWith('/api/books') && !isMarks(path)) || path === '/api/user/continue-reading/books'
    },
  })
}

/** Forgets the places in a text that the book has no more. */
export async function forgetPlaces(client: QueryClient, bookId: string): Promise<void> {
  await Promise.all([
    client.resetQueries({ queryKey: bookKeys.marks(bookId) }),
    client.resetQueries({ queryKey: ['book-search', bookId] }),
    client.invalidateQueries({ predicate: ({ queryKey }) => pathOf(queryKey) === '/api/user/book-marks' }),
  ])
}

export function invalidateBooks(client: QueryClient): Promise<void> {
  return client.invalidateQueries({
    predicate: ({ queryKey }) => {
      const path = pathOf(queryKey)

      return path.startsWith('/api/books')
        || path.startsWith('/api/admin/books')
        || path === '/api/user/continue-reading/books'
        || path === '/api/user/book-marks'
    },
  })
}
