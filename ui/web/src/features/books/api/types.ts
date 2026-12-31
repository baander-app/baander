import type { HighlightColor } from '@/features/reader/lib/marks'
import type {
  AdministeredBookResource,
  BookChapterResource,
  BookDetailResource,
  BookFileResource,
  BookFilesAddressResource,
  BookFindResource,
  BookGroupResource,
  BookIndexSort,
  BookMarkResource,
  BookPlaceResource,
  BookProgressResource,
  BookReadingResource,
  BookResource,
  BookResourceState,
  BookReviewResource,
  BookReviewResourceReason,
  BookSectionResource,
  CorrectBookRequest,
} from '@/shared/api-client/gen/endpoints'

export type BookState = BookResourceState
/** Stands before a character of a section. Sections count from 1 and characters from 0. */
export type BookPlace = BookPlaceResource
export type BookProgress = BookProgressResource
export type BookReading = BookReadingResource
export type Book = BookResource
/** The schema gives the size two numbers, which the generated type does not say. */
export type BookSection = Omit<BookSectionResource, 'size'> & { size: [number, number] | null }
export type BookChapter = BookChapterResource
/** A book with what the reader needs beside its files. */
export type BookDetail = Omit<BookDetailResource, 'sections'> & { sections: BookSection[] }
/** Where the prepared files of a book are, which a cookie opens. */
export type BookFilesAddress = BookFilesAddressResource
/** An author or a series, which its name alone identifies. */
export type BookGroup = BookGroupResource
export type BookOrder = BookIndexSort
export type BookMark = BookMarkResource
export type BookHighlight = BookMark & {
  kind: 'highlight'
  end: number
  text: string
  color: HighlightColor
}
export type MarkInBook = BookMark & { book: Book }
/** The schema gives each word its first character and the one behind its last, which the generated type does not say. */
export type BookFind = Omit<BookFindResource, 'words'> & { words: [number, number][] }

/** A book with the best of the passages that hold the searched words. */
export interface MatchingBook {
  book: Book
  passageCount: number
  finds: BookFind[]
}

export type BookFile = BookFileResource
/** A book with its files and what was corrected, for administrators. */
export type AdministeredBook = AdministeredBookResource
/** What a correction changes: a field that is null or empty is emptied, and one that is left out stays. */
export type BookCorrection = CorrectBookRequest
export type BookReviewReason = BookReviewResourceReason
export type BookReview = BookReviewResource
