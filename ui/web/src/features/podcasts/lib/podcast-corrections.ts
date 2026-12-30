import type { EpisodeSummary, Show } from '../api/types'

export type ShowCorrectionKind = 'show' | 'show-cover'

/** The corrections of a show, in the order of the menus. */
export const SHOW_CORRECTIONS: { kind: ShowCorrectionKind; label: string }[] = [
  { kind: 'show', label: 'Correct details' },
  { kind: 'show-cover', label: 'Choose cover' },
]

export const EPISODE_CORRECTION = 'Correct episode'

export type OpenPodcastCorrection =
  | { kind: ShowCorrectionKind; show: Show }
  | { kind: 'episode'; episode: EpisodeSummary }
