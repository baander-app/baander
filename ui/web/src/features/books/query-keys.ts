import { apiPath } from '@/shared/api-client/api-path'
import type { BookOrder } from './api/types'

export interface PageParams {
  page: number
  limit: number
}

export interface BookListParams extends Partial<PageParams> {
  q?: string
  library?: string
  author?: string
  series?: string
  loved?: true
  sort?: BookOrder
}

export interface GroupListParams extends Partial<PageParams> {
  q?: string
}

export interface PassageSearchParams extends PageParams {
  q: string
}

export interface BookMarkListParams extends Partial<PageParams> {
  q?: string
}

/** Shaped as the generated client shapes its keys: the path, then the parameters. */
export const bookKeys = {
  books: (params: BookListParams) => ['/api/books', params] as const,
  book: (bookId: string) => [apiPath`/api/books/${bookId}`] as const,
  authors: (params: GroupListParams) => ['/api/books/authors', params] as const,
  series: (params: GroupListParams) => ['/api/books/series', params] as const,
  passages: (params: PassageSearchParams) => ['/api/books/search', params] as const,
  continueReading: (params: PageParams) => ['/api/user/continue-reading/books', params] as const,
  marks: (bookId: string) => [apiPath`/api/books/${bookId}/marks`] as const,
  allMarks: (params: BookMarkListParams) => ['/api/user/book-marks', params] as const,
  administered: (bookId: string) => [apiPath`/api/admin/books/${bookId}`] as const,
  review: (params: PageParams) => ['/api/admin/books/review', params] as const,
}
