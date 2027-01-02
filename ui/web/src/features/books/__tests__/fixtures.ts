import type { Book, BookDetail, BookHighlight, BookMark, BookProgress } from '../api/types'

export { pageOf, refusedWith, renderAt } from '../../../../tests/pages'

export const NOT_BEGUN: BookProgress = { progress: null, readAt: null, updatedAt: null }
export const READ: BookProgress = { progress: null, readAt: '2026-12-20T10:00:00Z', updatedAt: '2026-12-20T10:00:00Z' }

export function begun(progress: number): BookProgress {
  return { progress, readAt: null, updatedAt: '2026-12-20T10:00:00Z' }
}

export function aBook(publicId: string, changes: Partial<Book> = {}): Book {
  return {
    publicId,
    title: 'Fyrmesteren',
    authors: ['Ghita Nørby'],
    series: null,
    seriesNumber: null,
    year: null,
    publisher: null,
    language: 'da',
    coverUrl: null,
    state: 'readable',
    loved: false,
    reading: NOT_BEGUN,
    libraryPublicId: 'shelf',
    ...changes,
  }
}

const section = (length: number) => ({ length, linear: true, size: null, side: null })

/** A cover, two chapters of 2,800 and 5,600 characters, and notes that a link alone leads to. */
export function detailsOf(book: Book, changes: Partial<BookDetail> = {}): BookDetail {
  return {
    ...book,
    reading: { ...book.reading, place: null },
    description: null,
    rightToLeft: false,
    revision: 'first',
    characterCount: 8401,
    sections: [section(1), section(2800), section(5600), { ...section(300), linear: false }],
    chapters: [
      { title: 'The Road North', depth: 0, place: { section: 2, character: 0 } },
      { title: 'Part two', depth: 0, place: null },
      { title: 'The Harbour', depth: 1, place: { section: 3, character: 0 } },
    ],
    backMatter: null,
    canDownload: false,
    ...changes,
  }
}

export function aBookmark(section: number, start: number, changes: Partial<BookMark> = {}): BookMark {
  return {
    publicId: `bookmark-${section}-${start}`,
    kind: 'bookmark',
    section,
    start,
    end: null,
    text: null,
    color: null,
    words: null,
    note: null,
    chapter: 'The Road North',
    progress: 0.1,
    createdAt: '2026-12-20T10:00:00Z',
    updatedAt: '2026-12-20T10:00:00Z',
    ...changes,
  }
}

export function aHighlight(section: number, start: number, end: number, changes: Partial<BookHighlight> = {}): BookHighlight {
  return {
    ...aBookmark(section, start),
    publicId: `highlight-${section}-${start}`,
    kind: 'highlight',
    end,
    text: 'The lamp was in order',
    color: 'yellow',
    ...changes,
  }
}
