import { chaptersOf, HOUR, MINUTE, NOT_BEGUN } from '@/features/spoken-audio/__tests__/fixtures'
import type {
  AdministeredAudiobook,
  Audiobook,
  AudiobookDetail,
  BookFile,
  BookGroup,
} from '../api/types'

export * from '@/features/spoken-audio/__tests__/fixtures'

/** A book of 9 hours and 42 minutes. */
export function aBook(changes: Partial<Audiobook> = {}): Audiobook {
  return {
    publicId: 'salt-road',
    title: 'Salt Road',
    subtitle: null,
    authors: ['Bodil Kjer'],
    narrators: ['Dirch Passer'],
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
    path: `Bodil Kjer/Salt Road/0${number}.mp3`,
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
