import { create } from 'zustand'
import type { PlaybackIntent } from '@/features/session/services/playback-execution'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

/**
 * How this tab takes part in the followed party's playback.
 *
 * - `idle`: the account follows no party.
 * - `standby`: the member follows the party on none of their devices.
 * - `following`: this tab is the member's following device and plays the party live.
 * - `stepped-out`: this tab is the following device, and the member plays on their own for now.
 * - `elsewhere`: another of the member's devices follows the party, so this tab plays nothing.
 */
export type PartyPlaybackMode = 'idle' | 'standby' | 'following' | 'stepped-out' | 'elsewhere'

/** A personal playback start held back while the account takes part in a party. */
export interface PartyPendingStart {
  intent: PlaybackIntent
  /** Whether the party can take the media instead: a song for a jam, a video for a watch party. */
  addable: boolean
}

interface PartyPlaybackData {
  mode: PartyPlaybackMode
  /** The browser refused to start the party's media without a tap. */
  needsGesture: boolean
  pendingStart: PartyPendingStart | null
}

export interface PartyPlaybackStoreState extends PartyPlaybackData {
  setMode: (mode: PartyPlaybackMode) => void
  setNeedsGesture: (needsGesture: boolean) => void
  setPendingStart: (pendingStart: PartyPendingStart | null) => void
  reset: () => void
}

const IDLE: PartyPlaybackData = {
  mode: 'idle',
  needsGesture: false,
  pendingStart: null,
}

/** The party playback controller's view of this tab, for the player bar. It is never persisted. */
export const usePartyPlaybackStore = create<PartyPlaybackStoreState>()(
  withStoreDebug('party.playback', withNoopGuard(set => ({
    ...IDLE,
    setMode: mode => set({ mode }),
    setNeedsGesture: needsGesture => set({ needsGesture }),
    setPendingStart: pendingStart => set({ pendingStart }),
    reset: () => set(IDLE),
  }))),
)
