import type { BookDetail, BookPlace } from '../api/types'

type BookLayout = Pick<BookDetail, 'sections' | 'backMatter'>

const isInOrder = ({ sections }: BookLayout, { section }: BookPlace) => sections[section - 1]?.linear === true

function isBefore(one: BookPlace, other: BookPlace): boolean {
  return one.section < other.section || (one.section === other.section && one.character < other.character)
}

/**
 * Whether the server calls a book read that somebody sees up to `end`: something of its back matter is in sight, or
 * else its last page. What only a link reaches does not count.
 */
export function isReadAt(book: BookLayout, end: BookPlace): boolean {
  if (!isInOrder(book, end)) return false
  const { sections, backMatter } = book
  if (backMatter && isInOrder(book, backMatter)) return isBefore(backMatter, end)
  const last = sections.findLastIndex(({ linear, length }) => linear && length > 0)

  return last !== -1 && !isBefore(end, { section: last + 1, character: sections[last].length })
}

/** Whether a look at some pages can become the place where somebody reads, which the end of the book and a note cannot. */
export function isPlaceToRead(book: BookLayout, { start, end }: { start: BookPlace; end: BookPlace }): boolean {
  return isInOrder(book, start) && !isReadAt(book, end)
}
