import type { BookFind, BookPlace } from '../api/types'

/** Where the first word of a find stands. */
export const placeOfFind = ({ section, words: [[character]] }: BookFind): BookPlace => ({ section, character })
