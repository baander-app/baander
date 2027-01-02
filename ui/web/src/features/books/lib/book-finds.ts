import type { BookFind, BookPlace } from '../api/types'

/** Where the first word of a find stands. */
export const placeOfFind = ({ section, words: [[character]] }: BookFind): BookPlace => ({ section, character })

/** Words in quotation marks and single words, as the server reads them in a query. */
const TERMS = /["“”„‟«»][^"“”„‟«»]*[\p{L}\p{N}][^"“”„‟«»]*["“”„‟«»]|[\p{L}\p{M}\p{N}]+/gu

/** At most this many characters stand between two words of a phrase: a space, or a comma with one. */
const BETWEEN = 2

/**
 * The parts of a text that a find marks. The server names every sought word within a line or so. Where they stand one after
 * the other as somebody has typed them, the phrase is meant, and not the same small words beside it.
 */
export function soughtParts(words: BookFind['words'], query: string): BookFind['words'] {
  const sought = query.match(TERMS)?.length ?? 0
  const runs: { part: BookFind['words'][number]; count: number }[] = []
  for (const [start, end] of words) {
    const last = runs.at(-1)
    if (last && sought > 1 && start - last.part[1] <= BETWEEN) runs[runs.length - 1] = { part: [last.part[0], end], count: last.count + 1 }
    else runs.push({ part: [start, end], count: 1 })
  }
  const whole = runs.filter(({ count }) => count >= sought)

  return (whole.length > 0 ? whole : runs).map(({ part }) => part)
}
