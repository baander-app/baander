import { MINUTE, NOT_BEGUN } from '@/features/spoken-audio/__tests__/fixtures'
import type {
  AdministeredEpisode,
  AdministeredShow,
  Episode,
  EpisodeDetail,
  Feed,
  RefusedPodcast,
  Show,
  ShowChoice,
  ShowDetail,
  Subscriptions,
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

/** What holds for a member who has chosen nothing for the show. */
export function aChoice(changes: Partial<ShowChoice> = {}): ShowChoice {
  return { oldestFirst: false, speed: null, notify: false, ...changes }
}

export function showDetails(changes: Partial<ShowDetail> = {}): ShowDetail {
  return { ...aShow(), description: null, choice: aChoice(), feed: null, ...changes }
}

export function administeredShow(changes: Partial<AdministeredShow> = {}): AdministeredShow {
  return { ...aShow(), description: null, feedUrl: null, folder: 'Harbour Talk', feed: null, corrected: [], ...changes }
}

/** The feed of the show as it was read last, without a failure. */
export function aFeed(changes: Partial<Feed> = {}): Feed {
  return {
    show: 'harbour-talk',
    title: 'Harbour Talk',
    library: 'shelf',
    address: 'https://media.baander.app/harbour-talk.xml?key=kept',
    readAt: '2026-12-30T05:00:00Z',
    nextReadAt: '2026-12-30T06:00:00Z',
    failingSince: null,
    failure: null,
    ...changes,
  }
}

/** What a member reads who may subscribe into one library and has not yet. */
export function subscriptionsOf(changes: Partial<Subscriptions> = {}): Subscriptions {
  return {
    maySubscribe: true,
    libraries: [{ publicId: 'shelf', name: 'Family podcasts' }],
    subscriptions: [],
    list: { waiting: 0, refused: [] },
    ...changes,
  }
}

/** A podcast of a list that nothing answered for. */
export function aRefusedPodcast(changes: Partial<RefusedPodcast> = {}): RefusedPodcast {
  return {
    name: 'Tea with Ghita Nørby',
    address: 'https://media.baander.app/tea.xml?key=kept',
    message: 'Nothing answered at this address.',
    ...changes,
  }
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
    hasFile: true,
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
