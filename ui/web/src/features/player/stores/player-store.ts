import { create, type StateCreator } from 'zustand'
import { persist } from 'zustand/middleware'
import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { createPlayerQueueSlice } from './player-queue-slice'
import { createPlayerPlaybackSlice } from './player-playback-slice'
import { createPlayerPreferencesSlice, normalizePlayerPreferences } from './player-preferences-slice'
import { isCurrentOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { createPlayerIntentActions, followClearedQueue } from './player-intent-actions'
import { generateShuffleBag } from './player-queue-navigation'
import { storedLeftSong } from './left-song'
import type { PlayerState, PersistedPlayerState, PlayerRuntimeActions } from './player-types'

export type { Track, RepeatMode, PlayerState, PlayerPreferences, PersistedPlayerState } from './player-types'
export { buildStreamUrl, syncPlaybackVolume, getPlaybackSelectionGeneration } from './player-playback-runtime'
export { generateShuffleBag, resolveNextIndex } from './player-queue-navigation'
export { shownVolume } from './player-preferences-slice'

const createPlayerState: StateCreator<PlayerState> = (set, get) => {
  const commit = (patch: Partial<PlayerState>) =>
    set(patch.queue ? { clearedQueue: followClearedQueue(get().clearedQueue, patch.queue), ...patch } : patch)
  const context = { get: () => ({ ...get(), ...get().runtimeActions }), commit }
  const slices = { ...createPlayerQueueSlice(context), ...createPlayerPlaybackSlice(context), ...createPlayerPreferencesSlice(context) }
  const runtimeActions = Object.fromEntries(Object.entries(slices).filter(([, value]) => typeof value === 'function')) as unknown as PlayerRuntimeActions
  return { ...slices, clearedQueue: null, leftSong: null, runtimeActions, ...createPlayerIntentActions({ get, commit }, runtimeActions) }
}

function persistedPlayerState(state: PlayerState): PersistedPlayerState {
  return {
    queue: state.queue, currentIndex: state.currentIndex, shuffle: state.shuffle, repeat: state.repeat,
    volume: state.volume, muted: state.muted, crossfadeEnabled: state.crossfadeEnabled, crossfadeDuration: state.crossfadeDuration, leftSong: state.leftSong,
  }
}

export const usePlayerStore = create<PlayerState>()(withStoreDebug('player', persist(withNoopGuard(createPlayerState), {
  name: 'baander-player', version: 1,
  storage: createSelectiveJSONStorage<PersistedPlayerState>(),
  partialize: persistedPlayerState,
  merge: (persisted, current) => {
    const saved = persisted as Partial<PersistedPlayerState> | undefined
    const queue = Array.isArray(saved?.queue) ? saved.queue.map((track) => ({ ...track, available: undefined })) : current.queue
    const index = saved?.currentIndex
    const currentIndex = queue.length === 0 ? -1 : index !== undefined && Number.isInteger(index)
      ? Math.max(0, Math.min(queue.length - 1, index)) : 0
    const preferences = normalizePlayerPreferences(saved ?? {}, current)
    return { ...current, ...preferences, queue, currentIndex, currentTrack: queue[currentIndex] ?? null, leftSong: storedLeftSong(saved?.leftSong),
      shuffleBag: preferences.shuffle ? generateShuffleBag(queue.length, currentIndex) : [] }
  },
})))

subscribeOwnership(() => {
  const { clearedQueue } = usePlayerStore.getState()
  if (clearedQueue && !isCurrentOwnership(clearedQueue.owner)) usePlayerStore.setState({ clearedQueue: null })
})

/** Read state outside React; mutate it through the named transition actions. */
export function getPlayerSnapshot(): PlayerState {
  return usePlayerStore.getState()
}
