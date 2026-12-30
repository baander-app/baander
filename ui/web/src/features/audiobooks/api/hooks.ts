import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { retryRead, type ItemResponse, type PageResponse } from '@/shared/api-client/answers'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { audiobookKeys, type BookListParams, type GroupListParams, type PageParams } from '../query-keys'
import { applyListeningState, invalidateAudiobooks, invalidateCorrectedAudiobooks } from './audiobook-cache'
import type {
  AdministeredAudiobook,
  Audiobook,
  AudiobookDetail,
  BookCorrection,
  BookGroup,
  BookReview,
  ListeningState,
} from './types'

export function useAudiobooks(params: BookListParams, enabled = true) {
  return useQuery({
    queryKey: audiobookKeys.books(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<Audiobook>>('/api/audiobooks', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

export function useAudiobook(bookId: string) {
  return useQuery({
    queryKey: audiobookKeys.book(bookId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<AudiobookDetail>>(apiPath`/api/audiobooks/${bookId}`, { signal })
      return response.data
    },
    retry: retryRead,
  })
}

export function useAuthors(params: GroupListParams) {
  return useQuery({
    queryKey: audiobookKeys.authors(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<BookGroup>>('/api/audiobooks/authors', { params, signal })
      return response.data
    },
    retry: retryRead,
  })
}

export function useBookSeries(params: GroupListParams) {
  return useQuery({
    queryKey: audiobookKeys.series(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<BookGroup>>('/api/audiobooks/series', { params, signal })
      return response.data
    },
    retry: retryRead,
  })
}

export function useContinueListening(params: PageParams) {
  return useQuery({
    queryKey: audiobookKeys.continueListening(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<Audiobook>>('/api/user/continue-listening', { params, signal })
      return response.data
    },
    retry: retryRead,
  })
}

/** The files of a book and what was corrected in it, which the server tells administrators only. */
export function useAdministeredAudiobook(bookId: string, enabled = true) {
  return useQuery({
    queryKey: audiobookKeys.administered(bookId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<AdministeredAudiobook>>(
        apiPath`/api/admin/audiobooks/${bookId}`,
        { signal },
      )
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

export function useAudiobookReviews(params: PageParams) {
  return useQuery({
    queryKey: audiobookKeys.review(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<BookReview>>('/api/admin/audiobooks/review', { params, signal })
      return response.data
    },
    placeholderData: keepPreviousData,
    retry: retryRead,
  })
}

export function useMarkBookFinished() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async ({ bookId, finished }: { bookId: string; finished: boolean }) => {
      const response = await AXIOS_INSTANCE.put<ItemResponse<ListeningState>>(
        apiPath`/api/audiobooks/${bookId}/finished`,
        { finished },
      )
      return response.data
    },
    onSuccess: ({ data }, { bookId }) => {
      applyListeningState(client, bookId, data)
      return invalidateAudiobooks(client)
    },
    onError: (_, { finished }) => {
      toast.error(finished ? 'Could not mark the audiobook as finished. Try again.' : 'Could not remove the mark. Try again.')
    },
  })
}

export function useCorrectBook() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, correction }: { bookId: string; correction: BookCorrection }) =>
      AXIOS_INSTANCE.patch(apiPath`/api/admin/audiobooks/${bookId}`, correction),
    onSuccess: () => invalidateCorrectedAudiobooks(client),
  })
}

export function useChooseBookCover() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, picture }: { bookId: string; picture: File }) => {
      const form = new FormData()
      form.append('cover', picture)
      return AXIOS_INSTANCE.post(apiPath`/api/admin/audiobooks/${bookId}/cover`, form)
    },
    onSuccess: () => invalidateCorrectedAudiobooks(client),
  })
}

/** Moves the files and places of `joined` into `bookId`, which stays. */
export function useJoinBooks() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ bookId, joined }: { bookId: string; joined: string }) =>
      AXIOS_INSTANCE.post(apiPath`/api/admin/audiobooks/${bookId}/join`, { audiobook: joined }),
    onSuccess: () => invalidateCorrectedAudiobooks(client),
  })
}

/** Makes `files` a book of their own, which it answers. */
export function useSplitBook() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async ({ bookId, files }: { bookId: string; files: string[] }) => {
      const response = await AXIOS_INSTANCE.post<ItemResponse<AdministeredAudiobook>>(
        apiPath`/api/admin/audiobooks/${bookId}/split`,
        { files },
      )
      return response.data.data
    },
    onSuccess: () => invalidateCorrectedAudiobooks(client),
  })
}
