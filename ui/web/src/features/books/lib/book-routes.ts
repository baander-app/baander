import type { BookPlace } from '../api/types'

export const BOOKS_ROUTE = '/reading/books'
export const BOOK_AUTHORS_ROUTE = '/reading/books/authors'
export const BOOK_SERIES_ROUTE = '/reading/books/series'

/** The page about a book. */
export function bookRoute(bookId: string): string {
  return `${BOOKS_ROUTE}/${encodeURIComponent(bookId)}`
}

/** The open book, where the member stopped. */
export function readBookRoute(bookId: string): string {
  return `${bookRoute(bookId)}/read`
}

interface AskedInBook {
  place: BookPlace
  /** Words whose finds are marked on the pages. */
  words?: string
  /** Opens the list of the finds beside the pages. */
  listsFinds?: boolean
}

/** Opens the book at a place instead of where the member stopped. */
export function bookPlaceRoute(bookId: string, { place, words, listsFinds }: AskedInBook): string {
  const query = new URLSearchParams({
    section: String(place.section),
    character: String(place.character),
    ...(listsFinds && { list: 'finds' }),
    ...(words && { q: words }),
  })

  return `${readBookRoute(bookId)}?${query}`
}

export function bookAuthorRoute(name: string): string {
  return `${BOOK_AUTHORS_ROUTE}/${encodeURIComponent(name)}`
}

export function bookSeriesRoute(name: string): string {
  return `${BOOK_SERIES_ROUTE}/${encodeURIComponent(name)}`
}

/** The books that hold the words in their text, on the home of Reading. */
export function passageSearchRoute(query: string): string {
  return `/reading?q=${encodeURIComponent(query)}`
}

export function booksNamedRoute(query: string): string {
  return `${BOOKS_ROUTE}?q=${encodeURIComponent(query)}`
}
