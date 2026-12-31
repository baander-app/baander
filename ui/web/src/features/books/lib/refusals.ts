import { isAxiosError } from 'axios'
import { apiErrorReason } from '@/features/auth/lib/parse-api-error'
import type { BookState } from '../api/types'

/** No access, no such book, one that cannot be opened, and one that is gone. */
const FINAL = [403, 404, 409, 410]

/** Whether the server has said for good that it does not open the book, so that asking again changes nothing. */
export function isRefused(error: unknown): boolean {
  return isAxiosError(error) && FINAL.includes(error.response?.status ?? 0)
}

/** Why the server does not open the book, when it says so. */
export function refusedState(error: unknown): BookState | null {
  const reason = apiErrorReason(error)

  return reason === 'damaged' || reason === 'protected' || reason === 'unsupported' ? reason : null
}

/** Whether the book has another text now than the one whose places the client counts. */
export function hasBookChanged(error: unknown): boolean {
  return apiErrorReason(error) === 'book_changed'
}

/** Whether the words stand in so many places that the server does not look them up in all books. */
export function areWordsTooCommon(error: unknown): boolean {
  return apiErrorReason(error) === 'words_too_common'
}
