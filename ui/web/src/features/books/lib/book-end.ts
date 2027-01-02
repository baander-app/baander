import type { BookDetail, BookPlace } from '../api/types'
import { isBehind } from './reading-state'

type BookLayout = Pick<BookDetail, 'sections' | 'backMatter'>

const isInOrder = ({ sections }: BookLayout, { section }: BookPlace) => sections[section - 1]?.linear === true

/** How many characters one reads before a place. */
function charactersBefore({ sections }: BookLayout, { section, character }: BookPlace): number {
  return sections.slice(0, section).reduce((count, { linear, length }, index) => (
    linear ? count + (index + 1 < section ? length : Math.min(character, length)) : count
  ), 0)
}

/**
 * Whether the server calls a book read that somebody sees up to `end`: all of its text has been in sight, up to its back
 * matter or else its last page. What only a link reaches does not count.
 */
export function isReadAt(book: BookLayout, end: BookPlace): boolean {
  if (!isInOrder(book, end)) return false
  const { sections, backMatter } = book
  if (backMatter && isInOrder(book, backMatter)) return charactersBefore(book, end) >= charactersBefore(book, backMatter)
  const last = sections.findLastIndex(({ linear, length }) => linear && length > 0)

  return last !== -1 && !isBehind({ section: last + 1, character: sections[last].length }, end)
}

/** Whether a look at some pages can become the place where somebody reads, which the end of the book and a note cannot. */
export function isPlaceToRead(book: BookLayout, { start, end }: { start: BookPlace; end: BookPlace }): boolean {
  return isInOrder(book, start) && !isReadAt(book, end)
}
