import { useMemo } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { usePositionReports } from '@/features/reader/services/use-position-reports'
import { apiPath } from '@/shared/api-client/api-path'
import { applyBookReading, invalidateReadBooks } from '../api/book-cache'
import type { BookDetail, BookReading } from '../api/types'
import type { StoodAt } from '../lib/reading-state'
import { hasBookChanged } from '../lib/refusals'

interface BookPositionOptions {
  book: Pick<BookDetail, 'publicId' | 'revision'>
  /** Null until there is something to report. */
  stoodAt: StoodAt | null
  /** The text of the book has changed, and with it every place. */
  onChanged: () => void
}

/**
 * Reports the place that the member stands at in a book.
 *
 * @returns whether the last reports have failed
 */
export function useBookPosition({ book: { publicId, revision }, stoodAt, onChanged }: BookPositionOptions): boolean {
  const client = useQueryClient()
  const place = useMemo(() => stoodAt && { ...stoodAt, revision }, [stoodAt, revision])

  return usePositionReports(apiPath`/api/books/${publicId}/position`, place, (reading: BookReading) => {
    applyBookReading(client, publicId, reading)
    invalidateReadBooks(client).catch(() => undefined)
  }, error => { if (hasBookChanged(error)) onChanged() })
}
