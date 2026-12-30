import { playSpokenItem } from '@/features/player/services/spoken-controls'

interface PlayOptions {
  /** Where to begin, in milliseconds of the episode, as the server gives the chapters. */
  fromMs?: number
}

/** Plays an episode from a place in it, or from where the member stopped. */
export function playEpisode(episodeId: string, { fromMs }: PlayOptions = {}): Promise<void> {
  return playSpokenItem(episodeId, fromMs === undefined ? undefined : fromMs / 1000, 'episode')
}
