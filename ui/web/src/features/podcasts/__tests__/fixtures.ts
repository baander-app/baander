import { MINUTE, NOT_BEGUN } from '@/features/spoken-audio/__tests__/fixtures'
import type {
  AdministeredEpisode,
  AdministeredShow,
  Episode,
  EpisodeDetail,
  Show,
  ShowDetail,
} from '../api/types'

export * from '@/features/spoken-audio/__tests__/fixtures'

export function aShow(changes: Partial<Show> = {}): Show {
  return {
    publicId: 'harbour-talk',
    title: 'Harbour Talk',
    author: 'Coast Radio',
    episodeCount: 312,
    latestOn: '2026-12-28',
    latestYear: 2026,
    coverUrl: null,
    libraryPublicId: 'shelf',
    ...changes,
  }
}

export function showDetails(changes: Partial<ShowDetail> = {}): ShowDetail {
  return { ...aShow(), description: null, choice: { oldestFirst: false, speed: null }, ...changes }
}

export function administeredShow(changes: Partial<AdministeredShow> = {}): AdministeredShow {
  return { ...aShow(), description: null, feedUrl: null, folder: 'Harbour Talk', corrected: [], ...changes }
}

/** An episode of 58 minutes. */
export function anEpisode(changes: Partial<Episode> = {}): Episode {
  return {
    publicId: 'old-pier',
    title: 'The old pier',
    show: { publicId: 'harbour-talk', title: 'Harbour Talk' },
    publishedOn: '2026-03-01',
    year: 2026,
    season: null,
    number: null,
    durationMs: 58 * MINUTE,
    coverUrl: null,
    libraryPublicId: 'shelf',
    listening: NOT_BEGUN,
    ...changes,
  }
}

export function episodeDetails(episode: Episode, changes: Partial<EpisodeDetail> = {}): EpisodeDetail {
  return { ...episode, description: null, chapters: [], ...changes }
}

export function administeredEpisode(changes: Partial<AdministeredEpisode> = {}): AdministeredEpisode {
  return {
    ...anEpisode(),
    description: null,
    dateSource: 'tag',
    guid: null,
    path: 'Harbour Talk/2026-03-01 - The old pier.mp3',
    size: 52_428_800,
    condition: 'readable',
    available: true,
    corrected: [],
    ...changes,
  }
}

/** The day in the words of the test run's locale. */
export function dayText(day: string, dateStyle: 'medium' | 'long' = 'medium'): string {
  return new Intl.DateTimeFormat(undefined, { dateStyle, timeZone: 'UTC' }).format(new Date(day))
}
