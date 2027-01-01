import { apiPath } from '@/shared/api-client/api-path'
import type { ShowOrder } from './api/types'

export interface PageParams {
  page: number
  limit: number
}

export interface ShowListParams extends Partial<PageParams> {
  q?: string
  sort?: ShowOrder
}

export interface EpisodeListParams extends Partial<PageParams> {
  q?: string
}

/** Shaped as the generated client shapes its keys: the path, then the parameters. */
export const podcastKeys = {
  shows: (params: ShowListParams) => ['/api/podcasts/shows', params] as const,
  show: (showId: string) => [apiPath`/api/podcasts/shows/${showId}`] as const,
  episodesOf: (showId: string, params: EpisodeListParams) => [apiPath`/api/podcasts/shows/${showId}/episodes`, params] as const,
  episodes: (params: EpisodeListParams) => ['/api/podcasts/episodes', params] as const,
  episode: (episodeId: string) => [apiPath`/api/podcasts/episodes/${episodeId}`] as const,
  subscriptions: () => ['/api/podcasts/subscriptions'] as const,
  continueListening: (params: PageParams) => ['/api/user/continue-listening/episodes', params] as const,
  administeredShow: (showId: string) => [apiPath`/api/admin/podcasts/shows/${showId}`] as const,
  administeredEpisode: (episodeId: string) => [apiPath`/api/admin/podcasts/episodes/${episodeId}`] as const,
  review: (params: PageParams) => ['/api/admin/podcasts/review', params] as const,
}
