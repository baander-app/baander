import { create } from 'zustand'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

/**
 * `preparing` waits for the server to copy or convert the file, `reconnecting` for the server itself,
 * and `tap-to-resume` for a tap that the browser asks for.
 */
export type SpokenStatus = 'ready' | 'preparing' | 'reconnecting' | 'tap-to-resume'

export const SLEEP_MINUTES = [15, 30, 45, 60] as const

/** Minutes from now, or the end of the chapter that plays. */
export type SleepChoice = (typeof SLEEP_MINUTES)[number] | 'chapter'

export interface SleepTimer {
  choice: SleepChoice
  /** In milliseconds of `Date.now()`; null for the end of the chapter. */
  endsAt: number | null
  /** The time in the item at which the chapter ends that the timer was set for; null for minutes. */
  chapterEnd: number | null
}

/**
 * What the listener hears about an episode whose file the server has to get before it plays: how far
 * it is, that it is here, or why it does not come.
 */
export type EpisodeWait =
  /** `percent` is null while nobody knows the size of the file. */
  | { state: 'getting'; percent: number | null }
  | { state: 'here' }
  | { state: 'failed'; message: string }

interface SpokenObservation {
  isPlaying: boolean
  status: SpokenStatus
  rate: number
  /** When it was last heard or moved, by the playback clock; null while nothing here knows. */
  heardAt: number | null
}

export interface SpokenState extends SpokenObservation {
  /** The book or episode that the playback session holds, whichever device plays it. */
  item: SpokenItemResource | null
  /** The rate that the listener chose, until the playing device reports it. */
  requestedRate: number | null
  sleep: SleepTimer | null
  /** The item that is on its way to be played, which may be another one than `item`. */
  startingId: string | null
  /** Of the episode that is on its way, or of the last one that did not come. */
  wait: EpisodeWait | null
  /** The place that the listener chose last, by the playback clock, which no device needs to have heard. */
  chosen: { itemId: string; at: number } | null
  show: (item: SpokenItemResource) => void
  close: () => void
  observe: (patch: Partial<SpokenObservation>) => void
  requestRate: (rate: number | null) => void
  setSleep: (sleep: SleepTimer | null) => void
  /** Lets a timer for the end of the chapter wait for the end of another one, where play was moved to. */
  renewSleep: (chapterEnd: number) => void
  markStarting: (itemId: string | null) => void
  showWait: (wait: EpisodeWait | null) => void
  choosePlace: (itemId: string, at: number) => void
}

const CLOSED = {
  item: null,
  isPlaying: false,
  status: 'ready',
  rate: 1,
  heardAt: null,
  requestedRate: null,
  sleep: null,
} as const satisfies Partial<SpokenState>

export const useSpokenStore = create<SpokenState>()(withStoreDebug('player.spoken', withNoopGuard((set, get) => ({
  ...CLOSED,
  startingId: null,
  wait: null,
  chosen: null,
  show: (item) => {
    if (get().item?.publicId !== item.publicId) set({ sleep: null, requestedRate: null, heardAt: null })
    set({ item })
  },
  close: () => set(CLOSED),
  observe: (patch) => {
    const settled = patch.rate !== undefined && patch.rate === get().requestedRate
    set(settled ? { ...patch, requestedRate: null } : patch)
  },
  requestRate: requestedRate => set({ requestedRate }),
  setSleep: sleep => set({ sleep }),
  renewSleep: (chapterEnd) => {
    const { sleep } = get()
    if (sleep?.choice === 'chapter') set({ sleep: { ...sleep, chapterEnd } })
  },
  markStarting: startingId => set({ startingId }),
  showWait: wait => set({ wait }),
  choosePlace: (itemId, at) => set({ chosen: { itemId, at } }),
}))))

/** The rate that a control shows: the requested one while its report is outstanding. */
export function shownRate({ rate, requestedRate }: Pick<SpokenState, 'rate' | 'requestedRate'>): number {
  return requestedRate ?? rate
}

/** Whether the open item plays or is on its way to. A control then offers Pause, which ends either. */
export function isToPlay({ item, isPlaying, startingId }: Pick<SpokenState, 'item' | 'isPlaying' | 'startingId'>): boolean {
  return isPlaying || (item !== null && startingId === item.publicId)
}
