import { useEffect, useMemo } from 'react'
import type { BookFind } from '../api/types'
import { soughtParts } from '../lib/book-finds'
import { useBookSearch } from './opened-book'

const NO_FINDS: BookFind[] = []

export interface BookFinds {
  finds: readonly BookFind[]
  /** How many the book has, also those that were not asked for. */
  total: number
  isPending: boolean
  isLoadingError: boolean
  refetch: () => unknown
}

/** What a search finds in the open book. The pages mark the finds, so all of them are asked for one part after the other. */
export function useBookFinds(bookId: string, query: string): BookFinds {
  const { data, isPending, isLoadingError, refetch, hasNextPage, isFetching, isError, fetchNextPage } = useBookSearch(bookId, query)

  useEffect(() => {
    if (hasNextPage && !isFetching && !isError) fetchNextPage().catch(() => undefined)
  }, [hasNextPage, isFetching, isError, fetchNextPage])

  const finds = useMemo(() => data?.pages.flatMap(page => (
    page.data.map(find => ({ ...find, words: soughtParts(find.words, query) }))
  )) ?? NO_FINDS, [data, query])

  return { finds, total: data?.pages[0].meta.total ?? 0, isPending: query !== '' && isPending, isLoadingError, refetch }
}
