import { useQueryClient } from '@tanstack/react-query'
import { usePositionReports } from '@/features/reader/services/use-position-reports'
import { apiPath } from '@/shared/api-client/api-path'
import { applyBookReading, invalidateBooks } from '../api/book-cache'
import type { BookReading } from '../api/types'
import type { StoodAt } from '../lib/reading-state'

/** Reports the place that the member stands at in a book. It is null until there is something to report. */
export function useBookPosition(bookId: string, stoodAt: StoodAt | null): void {
  const client = useQueryClient()

  usePositionReports(apiPath`/api/books/${bookId}/position`, stoodAt, (reading: BookReading) => {
    applyBookReading(client, bookId, reading)
    invalidateBooks(client).catch(() => undefined)
  })
}
