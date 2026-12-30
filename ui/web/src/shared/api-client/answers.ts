import { isAxiosError } from 'axios'
import type { PaginatedResponseMeta } from './gen/endpoints'
import { retryOnce } from './query-time-limit'

export interface ItemResponse<T> {
  data: T
}

export interface PageResponse<T> {
  data: T[]
  meta: PaginatedResponseMeta
}

/** Whether the server knows no such item, or none that the member may see. */
export function isGone(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 404
}

export function retryRead(count: number, error: unknown): boolean {
  return !isGone(error) && retryOnce(count, error)
}
