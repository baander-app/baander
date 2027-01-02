import type { Book, BookProgress, BookState } from '../api/types'

const STATE_LABELS: Record<Exclude<BookState, 'readable'>, string> = {
  damaged: 'Damaged file',
  protected: 'Protected against copying',
  unsupported: 'Not readable on this server',
  unavailable: 'File not available',
}

/** Why a book cannot be read now, or null when it can. */
export function bookProblem(state: BookState): string | null {
  return state === 'readable' ? null : STATE_LABELS[state]
}

/** What can be done about a book that cannot be read, or nothing. */
export function wayOut(state: BookState, isAdmin: boolean): string {
  if (state !== 'damaged') return ''

  return isAdmin ? 'Replace the file in the library and scan again.' : 'An administrator can replace the file.'
}

/** Whether the member has read the book and is not in the middle of it again. */
export function isRead({ reading }: Pick<Book, 'reading'>): boolean {
  return reading.readAt !== null && !isBeingRead(reading)
}

/** The server forgets the place at the end of a book, so there is one only in between. */
export function isBeingRead(reading: BookProgress): reading is BookProgress & { progress: number } {
  return reading.progress !== null
}

/** A share in whole percent. Only the end of the book is 100 %. */
export function percent(share: number): string {
  // A share such as 0.29 is a little less than 29 hundredths.
  return `${Math.floor(share * 100 + 1e-6)}\u00a0%`
}

/** How far the member is, or null for a book that nobody is in the middle of. */
export function progressText({ reading }: Pick<Book, 'reading'>): string | null {
  return isBeingRead(reading) ? `${percent(reading.progress)} read` : null
}
