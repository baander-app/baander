import type { BookSummary } from '../api/types'

export type BookCorrectionKind = 'correct' | 'cover' | 'join' | 'split' | 'no-author'

/** The corrections that every book offers, in the order of the menus. */
export const BOOK_CORRECTIONS: { kind: BookCorrectionKind; label: string }[] = [
  { kind: 'correct', label: 'Correct details' },
  { kind: 'cover', label: 'Choose cover' },
  { kind: 'join', label: 'Join with another book' },
  { kind: 'split', label: 'Split book' },
]

export interface OpenBookCorrection {
  kind: BookCorrectionKind
  book: BookSummary
}
