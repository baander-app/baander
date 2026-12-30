export const PODCASTS_HOME = '/podcasts'
export const SHOWS_ROUTE = '/podcasts/shows'

export function showRoute(showId: string): string {
  return `${SHOWS_ROUTE}/${encodeURIComponent(showId)}`
}

export function episodeRoute(episodeId: string): string {
  return `/podcasts/episodes/${encodeURIComponent(episodeId)}`
}

export function showsNamedRoute(query: string): string {
  return `${SHOWS_ROUTE}?q=${encodeURIComponent(query)}`
}
