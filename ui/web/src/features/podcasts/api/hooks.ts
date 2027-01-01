import { keepPreviousData, queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import type { ListeningState } from '@/features/spoken-audio/types'
import { retryRead, type ItemResponse, type PageResponse } from '@/shared/api-client/answers'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { saveFile } from '@/shared/utils/save-file'
import { broughtListText } from '../lib/podcast-text'
import { podcastKeys, type EpisodeListParams, type PageParams, type ShowListParams } from '../query-keys'
import {
  applyEndedList,
  applyListeningState,
  applyShowChoice,
  invalidateCorrectedPodcasts,
  invalidatePodcasts,
  invalidateShow,
  invalidateSubscriptions,
} from './podcast-cache'
import type {
  AdministeredEpisode,
  AdministeredShow,
  BroughtList,
  ContinuedEpisode,
  Episode,
  EpisodeCorrection,
  EpisodeDetail,
  EpisodeReview,
  ListPart,
  NewSubscription,
  Show,
  ShowChoice,
  ShowCorrection,
  ShowDetail,
  Subscriptions,
} from './types'

export function useShows(params: ShowListParams, enabled = true) {
  return useQuery({
    queryKey: podcastKeys.shows(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<Show>>('/api/podcasts/shows', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

function showQuery(showId: string) {
  return queryOptions({
    queryKey: podcastKeys.show(showId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<ShowDetail>>(apiPath`/api/podcasts/shows/${showId}`, { signal })
      return response.data
    },
    retry: retryRead,
  })
}

export function useShow(showId: string) {
  return useQuery(showQuery(showId))
}

/** Whether the member may subscribe to podcasts, into which libraries, and to what they subscribed. */
export function useSubscriptions(enabled = true) {
  return useQuery({
    queryKey: podcastKeys.subscriptions(),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<Subscriptions>>('/api/podcasts/subscriptions', { signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

/** Subscribes, and gives `onSubscribed` the ID of the show once that is read, so that its page opens with it. */
export function useSubscribe(onSubscribed: (show: string) => void) {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async (subscription: NewSubscription) => {
      const response = await AXIOS_INSTANCE.post<ItemResponse<{ show: string }>>('/api/podcasts/subscriptions', subscription)
      return response.data.data.show
    },
    onSuccess: async (show) => {
      await client.prefetchQuery(showQuery(show))
      onSubscribed(show)
      await invalidatePodcasts(client)
    },
  })
}

/** Hands over a list of podcasts from another app. `onBrought` runs before the subscriptions are read again. */
export function useBringList(onBrought: () => void) {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async ({ file, library }: { file: File; library: string }) => {
      const response = await AXIOS_INSTANCE.post<ItemResponse<BroughtList>>('/api/podcasts/subscriptions/list', file, {
        params: { library },
        headers: { 'Content-Type': 'application/octet-stream' },
      })
      return response.data.data
    },
    onSuccess: (list) => {
      toast(broughtListText(list))
      onBrought()
      return invalidateSubscriptions(client)
    },
  })
}

const ENDING_FAILED: Record<ListPart, string> = {
  waiting: 'The list could not be stopped. Try again.',
  refused: 'The note could not be removed. Try again.',
}

/**
 * Gives what stops the podcasts that are still to come, or removes the note about those that could not be added. The
 * cache knows at once that the request is on its way, `isPending` only after the next render.
 */
export function useEndList(part: ListPart) {
  const client = useQueryClient()
  const mutationKey = ['podcast-list-end', part]
  const { mutate } = useMutation({
    mutationKey,
    mutationFn: () => AXIOS_INSTANCE.delete(apiPath`/api/podcasts/subscriptions/list/${part}`),
    onSuccess: () => {
      applyEndedList(client, part)
      return invalidateSubscriptions(client)
    },
    onError: () => {
      toast.error(ENDING_FAILED[part])
    },
  })

  return () => {
    if (client.isMutating({ mutationKey }) === 0) mutate()
  }
}

/** Gives what saves the member's own subscriptions as a file that other podcast apps read. */
export function useSaveSubscriptions() {
  const client = useQueryClient()
  const mutationKey = ['podcast-list-save']
  const { mutate } = useMutation({
    mutationKey,
    mutationFn: async () => {
      const response = await AXIOS_INSTANCE.get<Blob>('/api/podcasts/subscriptions/list', { responseType: 'blob' })
      saveFile(response.data, 'podcasts.opml')
    },
    onError: () => {
      toast.error('Your subscriptions could not be saved. Try again.')
    },
  })

  return () => {
    if (client.isMutating({ mutationKey }) === 0) mutate()
  }
}

/** Ends the subscription to a show, which goes with it; `onEnded` runs before the lists are read again. */
export function useEndSubscription(showId: string, onEnded: () => void) {
  const client = useQueryClient()
  return useMutation({
    mutationFn: () => AXIOS_INSTANCE.delete(apiPath`/api/podcasts/shows/${showId}/subscription`),
    onSuccess: () => {
      onEnded()
      return invalidatePodcasts(client)
    },
    onError: (error) => {
      toast.error('Could not end the subscription.', { description: parseApiError(error, 'Try again.').message })
    },
  })
}

/** The episodes of a show in the order that the member chose for it. */
export function useEpisodesOf(showId: string, params: EpisodeListParams) {
  return useQuery({
    queryKey: podcastKeys.episodesOf(showId, params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<Episode>>(
        apiPath`/api/podcasts/shows/${showId}/episodes`,
        { params, signal },
      )
      return response.data
    },
    retry: retryRead,
  })
}

/** The episodes of all shows, the newest first. */
export function useEpisodes(params: EpisodeListParams, enabled = true) {
  return useQuery({
    queryKey: podcastKeys.episodes(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<Episode>>('/api/podcasts/episodes', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

export async function readEpisode(episodeId: string, signal?: AbortSignal) {
  const response = await AXIOS_INSTANCE.get<ItemResponse<EpisodeDetail>>(
    apiPath`/api/podcasts/episodes/${episodeId}`,
    { signal },
  )
  return response.data
}

export function useEpisode(episodeId: string) {
  return useQuery({
    queryKey: podcastKeys.episode(episodeId),
    queryFn: ({ signal }) => readEpisode(episodeId, signal),
    retry: retryRead,
  })
}

export function useContinueListening(params: PageParams) {
  return useQuery({
    queryKey: podcastKeys.continueListening(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<ContinuedEpisode>>(
        '/api/user/continue-listening/episodes',
        { params, signal },
      )
      return response.data
    },
    retry: retryRead,
  })
}

/** Where a show lies and what was corrected in it, which the server tells administrators only. */
export function useAdministeredShow(showId: string) {
  return useQuery({
    queryKey: podcastKeys.administeredShow(showId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<AdministeredShow>>(
        apiPath`/api/admin/podcasts/shows/${showId}`,
        { signal },
      )
      return response.data
    },
    retry: retryRead,
  })
}

/** The file of an episode and what tells its date, which the server tells administrators only. */
export function useAdministeredEpisode(episodeId: string) {
  return useQuery({
    queryKey: podcastKeys.administeredEpisode(episodeId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<AdministeredEpisode>>(
        apiPath`/api/admin/podcasts/episodes/${episodeId}`,
        { signal },
      )
      return response.data
    },
    retry: retryRead,
  })
}

export function useEpisodeReviews(params: PageParams) {
  return useQuery({
    queryKey: podcastKeys.review(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<EpisodeReview>>('/api/admin/podcasts/review', { params, signal })
      return response.data
    },
    placeholderData: keepPreviousData,
    retry: retryRead,
  })
}

export function useMarkEpisodeFinished() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async ({ episodeId, finished }: { episodeId: string; finished: boolean }) => {
      const response = await AXIOS_INSTANCE.put<ItemResponse<ListeningState>>(
        apiPath`/api/podcasts/episodes/${episodeId}/finished`,
        { finished },
      )
      return response.data
    },
    onSuccess: ({ data }, { episodeId }) => {
      applyListeningState(client, episodeId, data)
      return invalidatePodcasts(client)
    },
    onError: (_, { finished }) => {
      toast.error(finished ? 'Could not mark the episode as finished. Try again.' : 'Could not remove the mark. Try again.')
    },
  })
}

/** Turns the order of a show; `onOrdered` runs before the lists are read again in it. */
export function useOrderShow(showId: string, onOrdered: () => void) {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async (oldestFirst: boolean) => {
      const response = await AXIOS_INSTANCE.put<ItemResponse<ShowChoice>>(
        apiPath`/api/podcasts/shows/${showId}/order`,
        { oldestFirst },
      )
      return response.data
    },
    onSuccess: ({ data }) => {
      applyShowChoice(client, showId, { oldestFirst: data.oldestFirst })
      onOrdered()
      return invalidatePodcasts(client)
    },
    onError: () => {
      toast.error('Could not change the order of the show. Try again.')
    },
  })
}

/** Keeps a speed for the show, or takes the member's default speed for it again. */
export function useSetShowSpeed(showId: string) {
  const client = useQueryClient()
  return useMutation({
    // One after the other: the server keeps the speed that comes last.
    scope: { id: `podcast-show-speed-${showId}` },
    mutationFn: async (speed: number | null) => {
      const response = await AXIOS_INSTANCE.put<ItemResponse<ShowChoice>>(
        apiPath`/api/podcasts/shows/${showId}/speed`,
        { speed },
      )
      return response.data
    },
    onSuccess: ({ data }) => {
      applyShowChoice(client, showId, { speed: data.speed })
      return invalidatePodcasts(client)
    },
    onError: () => {
      toast.error('Could not change the speed of the show. Try again.')
    },
  })
}

/** Chooses whether the member is told about new episodes of the show. */
export function useSetShowMessages(showId: string) {
  const client = useQueryClient()
  return useMutation({
    // One after the other: the server keeps the choice that comes last.
    scope: { id: `podcast-show-messages-${showId}` },
    mutationFn: async (notify: boolean) => {
      const response = await AXIOS_INSTANCE.put<ItemResponse<ShowChoice>>(
        apiPath`/api/podcasts/shows/${showId}/messages`,
        { notify },
      )
      return response.data
    },
    onSuccess: ({ data }) => {
      applyShowChoice(client, showId, { notify: data.notify })
      return invalidateShow(client, showId)
    },
    onError: () => {
      toast.error('Could not change the notifications of the show. Try again.')
    },
  })
}

export function useCorrectShow() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ showId, correction }: { showId: string; correction: ShowCorrection }) =>
      AXIOS_INSTANCE.patch(apiPath`/api/admin/podcasts/shows/${showId}`, correction),
    onSuccess: () => invalidateCorrectedPodcasts(client),
  })
}

export function useChooseShowCover() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ showId, picture }: { showId: string; picture: File }) => {
      const form = new FormData()
      form.append('cover', picture)
      return AXIOS_INSTANCE.post(apiPath`/api/admin/podcasts/shows/${showId}/cover`, form)
    },
    onSuccess: () => invalidateCorrectedPodcasts(client),
  })
}

export function useCorrectEpisode() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ episodeId, correction }: { episodeId: string; correction: EpisodeCorrection }) =>
      AXIOS_INSTANCE.patch(apiPath`/api/admin/podcasts/episodes/${episodeId}`, correction),
    onSuccess: () => invalidateCorrectedPodcasts(client),
  })
}
