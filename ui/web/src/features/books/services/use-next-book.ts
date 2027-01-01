import { useBooks } from '../api/hooks'
import type { Book, BookDetail } from '../api/types'

/** More books than a series has. */
const WHOLE_SERIES = 100

/**
 * The book of the same series and library that follows, leaving out those that cannot be read.
 *
 * @param isWanted whether the end of the book is in sight, before which nobody asks
 * @returns null where none follows, and undefined until that is known
 */
export function useNextBook(
  { publicId, series, libraryPublicId: library }: Pick<BookDetail, 'publicId' | 'series' | 'libraryPublicId'>,
  isWanted: boolean,
): Book | null | undefined {
  const { data, isError } = useBooks(
    { series: series ?? '', library, sort: 'number_asc', limit: WHOLE_SERIES },
    isWanted && series !== null,
  )
  if (series === null || isError) return null
  if (!data) return undefined
  const at = data.data.findIndex(book => book.publicId === publicId)

  return at === -1 ? null : data.data.slice(at + 1).find(({ state }) => state === 'readable') ?? null
}
