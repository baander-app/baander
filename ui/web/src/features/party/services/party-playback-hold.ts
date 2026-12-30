import { useSyncExternalStore } from 'react'
import {
  getPlaybackAdapters,
  type PlaybackExecutionAdapter,
  type PlaybackIntent,
  type PlaybackObservation,
} from '@/features/session/services/playback-execution'

/**
 * The personal players the party controller has taken in this tab, while this tab is the member's
 * following device. The personal playback session runs beside the party, never through it: the
 * seams of the personal player read this hold and leave the party's playback alone.
 */
export interface PartyPlaybackHold {
  /** The followed party's public ID. */
  partyId: string
  /**
   * The players the party's media plays in: the music players for a jam, which books and episodes
   * play in too, and the video player for a watch party. Personal playback commands leave them alone and report the personal playback
   * as it was set aside.
   */
  takes: Exclude<PlaybackExecutionAdapter['kind'], 'spoken'>
}

/** A personal playback intent the party takes over while it holds this tab; true when it took it. */
export type PartyIntentRoute = (intent: PlaybackIntent) => boolean

let hold: PartyPlaybackHold | null = null
let route: PartyIntentRoute | null = null
const listeners = new Set<() => void>()
/** Sets aside the personal playback of each holdable adapter, keyed by the adapter registered for it. */
const parkers = new WeakMap<PlaybackExecutionAdapter, () => void>()

export function partyPlaybackHold(): PartyPlaybackHold | null {
  return hold
}

const isTaken = (takes: PartyPlaybackHold['takes'], kind: PlaybackExecutionAdapter['kind']) =>
  takes === (kind === 'spoken' ? 'song' : kind)

/** Whether the party has taken this tab's players of the kind. */
export function partyHoldsPlayers(kind: PlaybackExecutionAdapter['kind']): boolean {
  return hold !== null && isTaken(hold.takes, kind)
}

/** Whether this tab plays the party now. */
export function partyPlaysHere(): boolean {
  return hold !== null
}

/**
 * Changes the hold. When the party takes players, the adapter registered for them sets its
 * personal playback aside first, before the party's media replaces what the players hold.
 */
export function setPartyPlaybackHold(next: PartyPlaybackHold | null): void {
  if (hold === next || (hold !== null && next !== null
    && hold.partyId === next.partyId && hold.takes === next.takes)) {
    return
  }
  const taken = next?.takes ?? null
  if (taken !== null && hold?.takes !== taken) {
    for (const adapter of getPlaybackAdapters()) {
      if (isTaken(taken, adapter.kind)) {
        parkers.get(adapter)?.()
      }
    }
  }
  hold = next
  for (const listener of [...listeners]) listener()
}

export function subscribePartyPlaybackHold(listener: () => void): () => void {
  listeners.add(listener)
  return () => {
    listeners.delete(listener)
  }
}

export function usePartyPlaybackHold(): PartyPlaybackHold | null {
  return useSyncExternalStore(subscribePartyPlaybackHold, partyPlaybackHold, partyPlaybackHold)
}

/** Makes the route the one personal playback intents meet first, until the returned call. */
export function registerPartyIntentRoute(next: PartyIntentRoute): () => void {
  route = next
  return () => {
    if (route === next) {
      route = null
    }
  }
}

/**
 * Offers a personal playback intent to the party first. True when the party took it, and the
 * personal playback session must not see it.
 */
export function routeIntentToParty(intent: PlaybackIntent): boolean {
  return route !== null && route(intent)
}

/**
 * The personal playback set aside when the party took the players: a playing observation counts
 * as paused, because the party's media replaced it.
 */
function setAside(observation: PlaybackObservation): PlaybackObservation {
  return observation.observedState === 'playing'
    ? { ...observation, observedState: 'paused' }
    : observation
}

const PARTY_PLAYS_HERE = 'The party plays in this tab; leave the party to play here on your own.'

/**
 * Wraps a personal playback adapter so that, while the party holds the adapter's players, the
 * personal playback session neither observes the party's media nor moves it. A pause, a stop, a
 * quiesce, a fence or a release answers with the personal playback as it was set aside and
 * touches no player. Queue edits and seeks change only the personal session's record, which the
 * server keeps. A volume change still applies, because the member keeps their own volume in the
 * party. Anything that would start personal playback here is refused.
 */
export function holdablePlaybackAdapter(adapter: PlaybackExecutionAdapter): PlaybackExecutionAdapter {
  let parked: PlaybackObservation | null = null
  const held = (): PlaybackObservation | null => {
    if (!partyHoldsPlayers(adapter.kind)) {
      parked = null
      return null
    }
    // An adapter registered while the hold stands never held personal playback here.
    parked ??= { observedState: 'stopped', position: 0 }
    return parked
  }
  const withVolume = (observation: PlaybackObservation): PlaybackObservation => {
    const volume = adapter.observe().volume
    return volume === undefined ? observation : { ...observation, volume }
  }
  const localRecovery = adapter.localRecovery
  const holdable: PlaybackExecutionAdapter = {
    kind: adapter.kind,
    supportsVolume: adapter.supportsVolume,
    supportsSubtitles: adapter.supportsSubtitles,
    ...(adapter.setVolume ? { setVolume: adapter.setVolume } : {}),
    ...(adapter.holds ? { holds: (publicId: string) => held() !== null || adapter.holds!(publicId) } : {}),
    ...(localRecovery
      ? {
          localRecovery: {
            get eligible() {
              return localRecovery.eligible
            },
            fence: () => held() ?? localRecovery.fence(),
            rearmAfterRegistration: () => localRecovery.rearmAfterRegistration(),
          },
        }
      : {}),
    prepare: async (payload, signal) => {
      if (held()) {
        throw new Error(PARTY_PLAYS_HERE)
      }
      return adapter.prepare(payload, signal)
    },
    execute: async (command, signal) => {
      const set = held()
      if (!set) {
        return adapter.execute(command, signal)
      }
      switch (command.type) {
        case 'observe':
          return withVolume(set)
        case 'pause':
          parked = { ...set, observedState: set.observedState === 'stopped' ? 'stopped' : 'paused' }
          return withVolume({ ...parked, observedState: 'paused' })
        case 'stop':
          parked = { ...set, observedState: 'stopped' }
          return withVolume(parked)
        case 'quiesce':
          return withVolume(set)
        case 'queue':
          return withVolume(set)
        case 'seek':
          parked = { ...set, position: command.payload.position }
          return withVolume(parked)
        case 'volume':
          await adapter.execute(command, signal)
          return withVolume(set)
        default:
          throw new Error(PARTY_PLAYS_HERE)
      }
    },
    quiesce: async signal => {
      const set = held()
      return set ? withVolume(set) : adapter.quiesce(signal)
    },
    ...(adapter.release
      ? {
          release: async (signal: AbortSignal) => {
            const set = held()
            return set ? withVolume(set) : adapter.release!(signal)
          },
        }
      : {}),
    observe: () => {
      const set = held()
      return set ? withVolume(set) : adapter.observe()
    },
  }
  parkers.set(holdable, () => {
    parked = setAside(adapter.observe())
  })
  return holdable
}
