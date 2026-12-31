import { keepPreviousData, useIsMutating, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { retryRead, type ItemResponse, type PageResponse } from '@/shared/api-client/answers'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { saveFile } from '@/shared/utils/save-file'
import { bookFileName } from '../lib/book-text'
import {
  bookKeys,
  type BookListParams,
  type GroupListParams,
  type PageParams,
  type PassageSearchParams,
} from '../query-keys'
import { applyBookReading, invalidateBooks } from './book-cache'
import type {
  AdministeredBook,
  Book,
  BookCorrection,
  BookDetail,
  BookGroup,
  BookReading,
  BookReview,
  MatchingBook,
} from './types'

export function useBooks(params: BookListParams, enabled = true) {
  return useQuery({
    queryKey: bookKeys.books(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<Book>>('/api/books', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

export function useBook(bookId: string) {
  return useQuery({
    queryKey: bookKeys.book(bookId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<BookDetail>>(apiPath`/api/books/${bookId}`, { signal })
      return response.data
    },
    retry: retryRead,
  })
}

export function useBookAuthors(params: GroupListParams, enabled = true) {
  return useQuery({
    queryKey: bookKeys.authors(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<BookGroup>>('/api/books/authors', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

export function useBookSeries(params: GroupListParams, enabled = true) {
  return useQuery({
    queryKey: bookKeys.series(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<BookGroup>>('/api/books/series', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

/** The books that hold the words in their text, those with the most passages first. */
export function usePassageSearch(params: PassageSearchParams) {
  return useQuery({
    queryKey: bookKeys.passages(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<MatchingBook>>('/api/books/search', { params, signal })
      return response.data
    },
    retry: retryRead,
  })
}

/** The books that the member has not finished, the last read first. */
export function useContinueBooks(params: PageParams, enabled = true) {
  return useQuery({
    queryKey: bookKeys.continueReading(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<Book>>('/api/user/continue-reading/books', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

/** The files of a book and what was corrected in it, which the server tells administrators only. */
export function useAdministeredBook(bookId: string) {
  return useQuery({
    queryKey: bookKeys.administered(bookId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<AdministeredBook>>(apiPath`/api/admin/books/${bookId}`, { signal })
      return response.data
    },
    retry: retryRead,
  })
}

export function useBookReviews(params: PageParams) {
  return useQuery({
    queryKey: bookKeys.review(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<BookReview>>('/api/admin/books/review', { params, signal })
      return response.data
    },
    placeholderData: keepPreviousData,
    retry: retryRead,
  })
}

export function useMarkBookRead() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async ({ bookId, read }: { bookId: string; read: boolean }) => {
      const response = await AXIOS_INSTANCE.put<ItemResponse<BookReading>>(apiPath`/api/books/${bookId}/read`, { read })
      return response.data.data
    },
    onSuccess: (reading, { bookId }) => {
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
    mutationFn: (love: boolean) => {
      const path = apiPath`/api/user/books/loved/${publicId}`
      return love ? AXIOS_INSTANCE.put(path) : AXIOS_INSTANCE.delete(path)
    },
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
      const response = await AXIOS_INSTANCE.get<Blob>(apiPath`/api/books/${book.publicId}/file`, { responseType: 'blob' })
      saveFile(response.data, bookFileName(book))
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
      AXIOS_INSTANCE.patch(apiPath`/api/admin/books/${bookId}`, correction),
    onSuccess: () => invalidateBooks(client),
  })
}

/** Moves the files, places and marks of `joined` into `bookId`, which stays. */
export function useJoinBooks() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, joined }: { bookId: string; joined: string }) =>
      AXIOS_INSTANCE.post(apiPath`/api/admin/books/${bookId}/join`, { book: joined }),
    onSuccess: () => invalidateBooks(client),
  })
}

/** Makes a file a book of its own. */
export function useSeparateBookFile() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, fileId }: { bookId: string; fileId: string }) =>
      AXIOS_INSTANCE.post(apiPath`/api/admin/books/${bookId}/separate`, { file: fileId }),
    onSuccess: () => invalidateBooks(client),
  })
}
