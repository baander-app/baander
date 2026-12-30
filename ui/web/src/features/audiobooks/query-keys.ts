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
  sort?: BookOrder
}

export interface GroupListParams extends Partial<PageParams> {
  q?: string
}

/** Shaped as the generated client shapes its keys: the path, then the parameters. */
export const audiobookKeys = {
  books: (params: BookListParams) => ['/api/audiobooks', params] as const,
  book: (bookId: string) => [apiPath`/api/audiobooks/${bookId}`] as const,
  authors: (params: GroupListParams) => ['/api/audiobooks/authors', params] as const,
  series: (params: GroupListParams) => ['/api/audiobooks/series', params] as const,
  continueListening: (params: PageParams) => ['/api/user/continue-listening', params] as const,
  administered: (bookId: string) => [apiPath`/api/admin/audiobooks/${bookId}`] as const,
  review: (params: PageParams) => ['/api/admin/audiobooks/review', params] as const,
}
