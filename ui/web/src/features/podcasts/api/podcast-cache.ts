import type { QueryClient } from '@tanstack/react-query'
import { expireSpokenItems } from '@/features/spoken-audio/api/spoken-items'
import { isStarted } from '@/features/spoken-audio/lib/listening'
import type { ListeningState } from '@/features/spoken-audio/types'
import type { ItemResponse, PageResponse } from '@/shared/api-client/answers'
import { podcastKeys } from '../query-keys'
import type {
  ContinuedEpisode,
  Episode,
  EpisodeDetail,
  ListPart,
  ShowChoice,
  ShowDetail,
  Subscriptions,
} from './types'

const NOTHING_LEFT: Subscriptions['list'] = { waiting: 0, refused: [] }
const EPISODE_LISTS = /^\/api\/podcasts\/(?:shows\/[^/]+\/)?episodes$/

function pathOf(queryKey: readonly unknown[]): string {
  return typeof queryKey[0] === 'string' ? queryKey[0] : ''
}

/** Shows a member's new place or finished mark wherever the episode is cached, before any list is read again. */
export function applyListeningState(client: QueryClient, episodeId: string, listening: ListeningState): void {
  const withState = <T extends Episode>(episode: T): T => (
    episode.publicId === episodeId ? { ...episode, listening } : episode
  )

  client.setQueriesData<ItemResponse<EpisodeDetail>>(
    { queryKey: podcastKeys.episode(episodeId), exact: true },
    answer => answer && { ...answer, data: withState(answer.data) },
  )
  client.setQueriesData<PageResponse<Episode>>(
    { predicate: ({ queryKey }) => EPISODE_LISTS.test(pathOf(queryKey)) },
    answer => answer && { ...answer, data: answer.data.map(withState) },
  )
  client.setQueriesData<PageResponse<ContinuedEpisode>>(
    { predicate: ({ queryKey }) => pathOf(queryKey) === '/api/user/continue-listening/episodes' },
    answer => answer && {
      ...answer,
      data: answer.data.filter(({ publicId }) => publicId !== episodeId || isStarted(listening)).map(withState),
    },
  )
}

/** `changed` is only what the request changed: the rest of its answer can be older than what another request made of it. */
export function applyShowChoice(client: QueryClient, showId: string, changed: Partial<ShowChoice>): void {
  client.setQueriesData<ItemResponse<ShowDetail>>(
    { queryKey: podcastKeys.show(showId), exact: true },
    answer => answer && { ...answer, data: { ...answer.data, choice: { ...answer.data.choice, ...changed } } },
  )
}

export function applyEndedList(client: QueryClient, part: ListPart): void {
  client.setQueryData<ItemResponse<Subscriptions>>(
    podcastKeys.subscriptions(),
    answer => answer && {
      ...answer,
      data: { ...answer.data, list: { ...answer.data.list, [part]: NOTHING_LEFT[part] } },
    },
  )
}

export function invalidateSubscriptions(client: QueryClient): Promise<void> {
  return client.invalidateQueries({ queryKey: podcastKeys.subscriptions(), exact: true })
}

export function invalidateShow(client: QueryClient, showId: string): Promise<void> {
  return client.invalidateQueries({ queryKey: podcastKeys.show(showId), exact: true })
}

export function invalidatePodcasts(client: QueryClient): Promise<void> {
  return client.invalidateQueries({
    predicate: ({ queryKey }) => {
      const path = pathOf(queryKey)
      return path.startsWith('/api/podcasts/')
        || path.startsWith('/api/admin/podcasts/')
        || path === '/api/user/continue-listening/episodes'
    },
  })
}

/** After a correction, which also changes what the player shows of an episode. */
export async function invalidateCorrectedPodcasts(client: QueryClient): Promise<void> {
  await Promise.all([invalidatePodcasts(client), expireSpokenItems(client)])
}
