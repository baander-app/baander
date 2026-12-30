import type { BookChapter, BookFile, BookSummary } from '../api/types'

/** The title and the authors in one line, for a page title or a screen reader. */
export function bookFullName({ title, authors }: Pick<BookSummary, 'title' | 'authors'>): string {
  return authors.length === 0 ? title : `${title} by ${authors.join(', ')}`
}

/** The place of a book in its series, or null where nothing tells it. */
export function placeText({ seriesPlace }: Pick<BookSummary, 'seriesPlace'>): string | null {
  return seriesPlace === null ? null : `Book ${seriesPlace}`
}

export function bookCountText(count: number): string {
  return `${count} ${count === 1 ? 'book' : 'books'}`
}

export function fileCountText(count: number): string {
  return `${count} ${count === 1 ? 'file' : 'files'}`
}

export function fileName({ path }: Pick<BookFile, 'path'>): string {
  return path.slice(path.lastIndexOf('/') + 1)
}

/** The folder of a file below that of the library, or null for a file beside the folders. */
export function folderName({ path }: Pick<BookFile, 'path'>): string | null {
  const end = path.lastIndexOf('/')
  return end === -1 ? null : path.slice(0, end)
}

export function chapterName({ title }: Pick<BookChapter, 'title'>, index: number): string {
  return title ?? `Chapter ${index + 1}`
}
