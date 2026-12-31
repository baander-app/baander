import type { Book, BookFile } from '../api/types'

/** The corrections that every book offers, in the order of the menus. */
export const BOOK_CORRECTIONS = [
  { kind: 'correct', label: 'Correct details' },
  { kind: 'join', label: 'Join with another book' },
] as const

export type OpenBookCorrection =
  | { kind: 'correct'; book: Book }
  /** `other` is the book that is offered first, when one is known to be the same. */
  | { kind: 'join'; book: Book; other?: Book }
  | { kind: 'separate'; book: Book; file: BookFile }
  /** Both take a book off the review list without a change. */
  | { kind: 'no-author'; book: Book }
  | { kind: 'keep-apart'; book: Book; other: Book }
