import type { Book, BookDetail } from '../api/types'

/** File systems take 255 bytes, and a title has up to four for each character. */
const MAX_FILE_NAME_BYTES = 200

/** What a section of pictures has for each of them and for the spaces between them, in characters. */
const CHARACTERS_OF_PICTURES = 4

/** Whether a book has anything to search and to measure the time by. One of pictures alone counts a character for each. */
export function hasWords({ sections }: Pick<BookDetail, 'sections'>): boolean {
  return sections.some(({ length }) => length > CHARACTERS_OF_PICTURES)
}

export function bookCountText(count: number): string {
  return `${count} ${count === 1 ? 'book' : 'books'}`
}

/** The title with the authors, for a page title or a screen reader. */
export function bookFullName({ title, authors }: Pick<Book, 'title' | 'authors'>): string {
  return authors.length === 0 ? title : `${title} by ${authors.join(', ')}`
}

/** Where the book belongs in its series. */
export function numberText({ seriesNumber }: Pick<Book, 'seriesNumber'>): string | null {
  return seriesNumber === null ? null : `Book ${seriesNumber}`
}

/** The name under which the original file is saved. */
export function bookFileName({ title, authors }: Pick<Book, 'title' | 'authors'>): string {
  const name = [...authors.slice(0, 1), title].join(' - ')
  const { read } = new TextEncoder().encodeInto(name, new Uint8Array(MAX_FILE_NAME_BYTES))

  return `${name.slice(0, read).trimEnd()}.epub`
}
