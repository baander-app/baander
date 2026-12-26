import { apiErrorReason } from '@/features/auth/lib/parse-api-error'

/** Whether the database cancelled the request's query at its time limit, so that the same request would run as long again. */
export function isQueryTimeLimit(error: unknown): boolean {
  return apiErrorReason(error) === 'query_time_limit'
}

/** One more attempt for a failed read, unless the server said that it would fail the same way. */
export function retryOnce(failureCount: number, error: unknown): boolean {
  return failureCount < 1 && !isQueryTimeLimit(error)
}
