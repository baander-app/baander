import type { BookOrder } from '../api/types'

export const AUDIOBOOKS_HOME = '/audiobooks'
export const BOOKS_ROUTE = '/audiobooks/books'
export const AUTHORS_ROUTE = '/audiobooks/authors'
export const SERIES_ROUTE = '/audiobooks/series'

const LAST_ADDED: BookOrder = 'added_desc'
export const LAST_ADDED_ROUTE = `${BOOKS_ROUTE}?sort=${LAST_ADDED}`

export function bookRoute(bookId: string): string {
  return `${BOOKS_ROUTE}/${encodeURIComponent(bookId)}`
}

export function authorRoute(name: string): string {
  return `${AUTHORS_ROUTE}/${encodeURIComponent(name)}`
}

export function seriesRoute(name: string): string {
  return `${SERIES_ROUTE}/${encodeURIComponent(name)}`
}

export function booksNamedRoute(query: string): string {
  return `${BOOKS_ROUTE}?q=${encodeURIComponent(query)}`
}
