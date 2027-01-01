import type { AdministeredEpisode, Episode, EpisodeSummary } from '../api/types'

type DateStyle = 'medium' | 'long'

/** The day on which an episode came out, or the year where nothing tells the day. Follows `locale`, by default the browser's. */
export function dateText(
  { publishedOn, year }: Pick<EpisodeSummary, 'publishedOn' | 'year'>,
  dateStyle: DateStyle = 'medium',
  locale?: string,
): string {
  if (publishedOn === null) return String(year)

  return new Intl.DateTimeFormat(locale, { dateStyle, timeZone: 'UTC' }).format(new Date(publishedOn))
}

/** The place of an episode, such as "Season 2, episode 7", or null where nothing numbers it. */
export function placeText({ season, number }: Pick<EpisodeSummary, 'season' | 'number'>): string | null {
  if (season === null) return number === null ? null : `Episode ${number}`

  return number === null ? `Season ${season}` : `Season ${season}, episode ${number}`
}

/** The show and the title in one line, for a screen reader. */
export function episodeFullName({ title, show }: Pick<EpisodeSummary, 'title' | 'show'>): string {
  return `${title}, ${show.title}`
}

export function episodeCountText(count: number): string {
  return `${count.toLocaleString()} ${count === 1 ? 'episode' : 'episodes'}`
}

/** Why the date of an episode is no fact, or null where something states it. */
export function dateDoubt({ dateSource, year }: Pick<AdministeredEpisode, 'dateSource' | 'year'>): string | null {
  if (dateSource === 'file') return 'Uncertain date: only the time of the file tells it, which a copy changes.'
  if (dateSource === 'seen') return 'Uncertain date: the feed states none, so it is the day on which Bånder found the episode.'

  return dateSource === 'year' ? `Only the year ${year} is known.` : null
}

export interface SeasonOfEpisodes {
  /** Null for the episodes before the first one that names a season. */
  season: number | null
  episodes: Episode[]
}

/**
 * Parts episodes where the season changes, in the order they have. One without a season, such as a
 * trailer, stays with those around it.
 */
export function bySeason(episodes: readonly Episode[]): SeasonOfEpisodes[] {
  const seasons: SeasonOfEpisodes[] = []
  for (const episode of episodes) {
    const last = seasons.at(-1)
    if (last && (episode.season === null || episode.season === last.season)) last.episodes.push(episode)
    else seasons.push({ season: episode.season, episodes: [episode] })
  }

  return seasons
}
