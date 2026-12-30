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
}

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
  show: (item: SpokenItemResource) => void
  close: () => void
  observe: (patch: Partial<SpokenObservation>) => void
  requestRate: (rate: number | null) => void
  setSleep: (sleep: SleepTimer | null) => void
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
}))))

/** The rate that a control shows: the requested one while its report is outstanding. */
export function shownRate({ rate, requestedRate }: Pick<SpokenState, 'rate' | 'requestedRate'>): number {
  return requestedRate ?? rate
}
