import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'

export interface IntroSeason {
  seasonId: string
  seasonNumber: number
  seriesTitle: string
}

export interface IntroAnalysisSettings {
  enabled: boolean
  seasons: IntroSeason[]
}

export interface IntroPlacement {
  placementId: string
  episodeId: string
  episodeNumber: number | null
  episodeTitle: string
  videoFileId: string
  filePath: string
  startSeconds: number | null
  endSeconds: number | null
  source: 'chapter' | 'fingerprint' | 'manual' | null
  noIntro: boolean
}

export type IntroCorrection = {
  noIntro: true
} | {
  noIntro: false
  startSeconds: number
  endSeconds: number
}

export const introAdminKeys = {
  all: ['admin-intro'] as const,
  settings: (library: string) => ['admin-intro', library, 'settings'] as const,
  season: (library: string, season: string) => ['admin-intro', library, 'season', season] as const,
}

export const introAdminApi = {
  settings: (library: string, signal?: AbortSignal) =>
    AXIOS_INSTANCE.get<{ data: IntroAnalysisSettings }>(
      apiPath`/api/admin/library/${library}/intro-analysis`,
      { signal },
    ).then(response => response.data.data),
  setEnabled: (library: string, enabled: boolean) =>
    AXIOS_INSTANCE.put<{ data: IntroAnalysisSettings }>(
      apiPath`/api/admin/library/${library}/intro-analysis`,
      { enabled },
    ).then(response => response.data.data),
  season: (library: string, season: string, signal?: AbortSignal) =>
    AXIOS_INSTANCE.get<{ data: { episodes: IntroPlacement[] } }>(
      apiPath`/api/admin/library/${library}/season/${season}/intro`,
      { signal },
    ).then(response => response.data.data),
  analyze: (library: string, season: string) =>
    AXIOS_INSTANCE.post<{ data: { queued: boolean } }>(
      apiPath`/api/admin/library/${library}/season/${season}/intro/analyze`,
    ).then(response => response.data.data),
  correct: (library: string, season: string, episode: string, placement: string, correction: IntroCorrection) =>
    AXIOS_INSTANCE.put<{ data: IntroPlacement }>(
      apiPath`/api/admin/library/${library}/season/${season}/intro/${episode}/placements/${placement}`,
      correction,
    ).then(response => response.data.data),
}
