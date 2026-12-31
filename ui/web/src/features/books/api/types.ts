import type { HighlightColor } from '@/features/reader/lib/marks'

export type BookState = 'readable' | 'damaged' | 'protected' | 'unsupported' | 'unavailable'

/** Stands before a character of a section. Sections count from 1 and characters from 0. */
export interface BookPlace {
  section: number
  character: number
}

export interface BookProgress {
  /** The share of the book before the member's place, or null to open it at its beginning. */
  progress: number | null
  readAt: string | null
  updatedAt: string | null
}

export interface BookReading extends BookProgress {
  place: BookPlace | null
}

export interface Book {
  publicId: string
  title: string
  authors: string[]
  series: string | null
  seriesNumber: string | null
  year: number | null
  publisher: string | null
  /** A language tag. */
  language: string | null
  coverUrl: string | null
  state: BookState
  loved: boolean
  reading: BookProgress
  libraryPublicId: string
}

export interface BookSection {
  length: number
  /** False for a section that only a link leads to. */
  linear: boolean
  /** The width and height of a page with a fixed layout. */
  size: [number, number] | null
  side: 'left' | 'right' | 'center' | null
}

export interface BookChapter {
  title: string
  depth: number
  /** Null for a heading that leads nowhere. */
  place: BookPlace | null
}

/** A book with what the reader needs beside its files. */
export interface BookDetail extends Book {
  reading: BookReading
  description: string | null
  rightToLeft: boolean
  /** Names the text whose characters all places count. */
  revision: string | null
  characterCount: number
  sections: BookSection[]
  chapters: BookChapter[]
  backMatter: BookPlace | null
  canDownload: boolean
}

/** Where the prepared files of a book are, which a cookie opens. */
export interface BookFilesAddress {
  url: string
  expiresAt: string
  revision: string
}

/** An author or a series, which its name alone identifies. */
export interface BookGroup {
  name: string
  bookCount: number
  coverUrl: string | null
  /** Empty for an author. */
  authors: string[]
}

export type BookOrder = 'title_asc' | 'title_desc' | 'author_asc' | 'added_desc' | 'number_asc'

export interface BookMark {
  publicId: string
  kind: 'bookmark' | 'highlight'
  section: number
  start: number
  /** Null for a bookmark, as its words and its color. */
  end: number | null
  text: string | null
  color: HighlightColor | null
  note: string | null
  /** Null before the first chapter. */
  chapter: string | null
  progress: number
  createdAt: string
  updatedAt: string
}

export type BookHighlight = BookMark & {
  kind: 'highlight'
  end: number
  text: string
  color: HighlightColor
}

export type MarkInBook = BookMark & { book: Book }

export interface BookFind {
  section: number
  /** The characters of each word or phrase, up to but not including the second. */
  words: [number, number][]
  chapter: string | null
  progress: number
  line: { text: string; match: boolean }[]
}

/** A book with the best of the passages that hold the searched words. */
export interface MatchingBook {
  book: Book
  passageCount: number
  finds: BookFind[]
}

export interface BookFile {
  publicId: string
  path: string
  size: number
  state: Exclude<BookState, 'unavailable'>
  characterCount: number
  available: boolean
}

/** What an administrator can correct. The series includes the number. */
export type CorrectedField = 'title' | 'authors' | 'series'

/** A book with its files and what was corrected, for administrators. */
export interface AdministeredBook extends Book {
  description: string | null
  corrected: CorrectedField[]
  /** The first is the one that members read. */
  files: BookFile[]
}

/** What a correction changes: a field that is null or empty is emptied, and one that is left out stays. */
export type BookCorrection = Partial<Pick<Book, 'title' | 'authors' | 'series' | 'seriesNumber'>>

export type BookReviewReason = 'damaged' | 'protected' | 'unsupported' | 'no_author' | 'same_edition'

export interface BookReview {
  book: Book
  file: Pick<BookFile, 'publicId' | 'path'>
  reason: BookReviewReason
  /** The book that names the same edition, and null for every other reason. */
  other: Book | null
}
