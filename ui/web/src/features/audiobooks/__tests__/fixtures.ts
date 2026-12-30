import type {
  AdministeredAudiobook,
  Audiobook,
  AudiobookDetail,
  BookChapter,
  BookFile,
  BookGroup,
  ListeningState,
} from '../api/types'

const MINUTE = 60_000
export const HOUR = 60 * MINUTE

export const NOT_BEGUN: ListeningState = { position: null, finishedAt: null, speed: null, updatedAt: null }
export const FINISHED: ListeningState = {
  position: null,
  finishedAt: '2026-12-20T10:00:00Z',
  speed: null,
  updatedAt: '2026-12-20T10:00:00Z',
}

export function stoppedAt(timeMs: number): ListeningState {
  return { ...NOT_BEGUN, position: { file: 'part-1', offsetMs: timeMs, timeMs }, updatedAt: '2026-12-20T10:00:00Z' }
}

/** A book of 9 hours and 42 minutes. */
export function aBook(changes: Partial<Audiobook> = {}): Audiobook {
  return {
    publicId: 'salt-road',
    title: 'Salt Road',
    subtitle: null,
    authors: ['Nora Ellis'],
    narrators: ['Ian Reed'],
    series: null,
    seriesPlace: null,
    year: 2004,
    durationMs: 9 * HOUR + 42 * MINUTE,
    coverUrl: null,
    available: true,
    libraryPublicId: 'shelf',
    listening: NOT_BEGUN,
    ...changes,
  }
}

/** Chapters that follow each other, each as long as the others. */
export function chaptersOf(count: number, lengthMs = 10 * MINUTE): BookChapter[] {
  return Array.from({ length: count }, (_, index) => ({
    title: `Part ${index + 1}`,
    startMs: index * lengthMs,
    endMs: (index + 1) * lengthMs,
  }))
}

export function bookDetails(book: Audiobook, changes: Partial<AudiobookDetail> = {}): AudiobookDetail {
  return {
    ...book,
    publisher: null,
    description: null,
    chapters: chaptersOf(3),
    files: [{ publicId: 'part-1', startMs: 0, durationMs: book.durationMs }],
    ...changes,
  }
}

export function aFile(number: number, changes: Partial<BookFile> = {}): BookFile {
  return {
    publicId: `part-${number}`,
    path: `Nora Ellis/Salt Road/0${number}.mp3`,
    size: 52_428_800,
    durationMs: HOUR,
    position: number,
    condition: 'readable',
    available: true,
    ...changes,
  }
}

export function administered(book: Audiobook, changes: Partial<AdministeredAudiobook> = {}): AdministeredAudiobook {
  return {
    ...book,
    publisher: null,
    description: null,
    asin: null,
    isbn: null,
    chapters: [],
    files: [aFile(1), aFile(2), aFile(3), aFile(4)],
    corrected: [],
    ...changes,
  }
}

export function aGroup(name: string, changes: Partial<BookGroup> = {}): BookGroup {
  return { name, bookCount: 2, coverUrl: null, authors: [], ...changes }
}
