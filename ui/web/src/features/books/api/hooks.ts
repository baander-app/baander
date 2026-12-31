import { keepPreviousData, useIsMutating, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { retryRead, type ItemResponse, type PageResponse } from '@/shared/api-client/answers'
import {
  adminBookCorrect,
  adminBookJoin,
  adminBookReview,
  adminBookSeparate,
  adminBookShow,
  bookAuthorIndex,
  bookIndex,
  bookOriginalFile,
  bookRead,
  bookSearch,
  bookSeriesIndex,
  bookShow,
  deleteBookLove,
  getContinueReadingBooks,
  setBookLove,
} from '@/shared/api-client/gen/endpoints'
import { saveFile } from '@/shared/utils/save-file'
import { bookFileName } from '../lib/book-text'
import { areWordsTooCommon } from '../lib/refusals'
import {
  bookKeys,
  type BookListParams,
  type GroupListParams,
  type PageParams,
  type PassageSearchParams,
} from '../query-keys'
import { applyBookReading, invalidateBooks } from './book-cache'
import type { Book, BookCorrection, BookDetail, BookGroup, BookReview, MatchingBook } from './types'

export function useBooks(params: BookListParams, enabled = true) {
  return useQuery({
    queryKey: bookKeys.books(params),
    queryFn: async ({ signal }) => await bookIndex(params, { signal }) as PageResponse<Book>,
    enabled,
    retry: retryRead,
  })
}

export function useBook(bookId: string) {
  return useQuery({
    queryKey: bookKeys.book(bookId),
    queryFn: async ({ signal }) => await bookShow(bookId, { signal }) as ItemResponse<BookDetail>,
    retry: retryRead,
  })
}

export function useBookAuthors(params: GroupListParams, enabled = true) {
  return useQuery({
    queryKey: bookKeys.authors(params),
    queryFn: async ({ signal }) => await bookAuthorIndex(params, { signal }) as PageResponse<BookGroup>,
    enabled,
    retry: retryRead,
  })
}

export function useBookSeries(params: GroupListParams, enabled = true) {
  return useQuery({
    queryKey: bookKeys.series(params),
    queryFn: async ({ signal }) => await bookSeriesIndex(params, { signal }) as PageResponse<BookGroup>,
    enabled,
    retry: retryRead,
  })
}

/** The books that hold the words in their text, those with the most passages first. */
export function usePassageSearch(params: PassageSearchParams) {
  return useQuery({
    queryKey: bookKeys.passages(params),
    queryFn: async ({ signal }) => await bookSearch(params, { signal }) as PageResponse<MatchingBook>,
    // The server takes seconds to find out that words are too common.
    retry: (count, error) => !areWordsTooCommon(error) && retryRead(count, error),
  })
}

/** The books that the member has not finished, the last read first. */
export function useContinueBooks(params: PageParams, enabled = true) {
  return useQuery({
    queryKey: bookKeys.continueReading(params),
    queryFn: async ({ signal }) => await getContinueReadingBooks(params, { signal }) as PageResponse<Book>,
    enabled,
    retry: retryRead,
  })
}

/** The files of a book and what was corrected in it, which the server tells administrators only. */
export function useAdministeredBook(bookId: string) {
  return useQuery({
    queryKey: bookKeys.administered(bookId),
    queryFn: ({ signal }) => adminBookShow(bookId, { signal }),
    retry: retryRead,
  })
}

export function useBookReviews(params: PageParams) {
  return useQuery({
    queryKey: bookKeys.review(params),
    queryFn: async ({ signal }) => await adminBookReview(params, { signal }) as PageResponse<BookReview>,
    placeholderData: keepPreviousData,
    retry: retryRead,
  })
}

export function useMarkBookRead() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, read }: { bookId: string; read: boolean }) => bookRead(bookId, { read }),
    onSuccess: ({ data: reading }, { bookId }) => {
      applyBookReading(client, bookId, reading)
      return invalidateBooks(client)
    },
    onError: (_, { read }) => {
      toast.error(`Could not mark the book as ${read ? 'read' : 'unread'}. Try again.`)
    },
  })
}

/** Whether the member loves a book, which the book says itself, and the way to change it. */
export function useBookLove({ publicId, loved }: Pick<Book, 'publicId' | 'loved'>) {
  const client = useQueryClient()
  const mutationKey = ['love', 'book', publicId]
  const isWriting = useIsMutating({ mutationKey }) > 0
  const write = useMutation({
    mutationKey,
    mutationFn: (love: boolean): Promise<unknown> => love ? setBookLove(publicId) : deleteBookLove(publicId),
    onError: () => {
      toast.error('Could not update Favorites. Try again.')
    },
    onSettled: () => invalidateBooks(client),
  })

  return {
    loved,
    label: loved ? 'Remove from Favorites' : 'Add to Favorites',
    disabled: isWriting,
    toggle: () => write.mutate(!loved),
  }
}

/** Saves the original file. The route takes the client's signed request, which a plain link cannot send. */
export function useDownloadBook() {
  return useMutation({
    mutationFn: async (book: Pick<Book, 'publicId' | 'title' | 'authors'>) => {
      const file = await bookOriginalFile(book.publicId)
      if (file) saveFile(file, bookFileName(book))
    },
    onError: () => {
      toast.error('Could not download the book. Try again.')
    },
  })
}

export function useCorrectBook() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, correction }: { bookId: string; correction: BookCorrection }) =>
      adminBookCorrect(bookId, correction),
    onSuccess: () => invalidateBooks(client),
  })
}

/** Moves the files, places and marks of `joined` into `bookId`, which stays. */
export function useJoinBooks() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, joined }: { bookId: string; joined: string }) =>
      adminBookJoin(bookId, { book: joined }),
    onSuccess: () => invalidateBooks(client),
  })
}

/** Makes a file a book of its own. */
export function useSeparateBookFile() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, fileId }: { bookId: string; fileId: string }) =>
      adminBookSeparate(bookId, { file: fileId }),
    onSuccess: () => invalidateBooks(client),
  })
}
