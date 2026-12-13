import { useEffect, useSyncExternalStore } from 'react'
import { useShallow } from 'zustand/react/shallow'
import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { captureOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { PartySocket, registerPartySocket } from '../services/party-socket'
import { usePartyStore } from '../stores/party-store'
import { usePartyPlaybackRuntime } from './use-party-playback'

export interface PartyView {
  /** The public ID of the party this account takes part in; null for none. */
  sessionId: string | null
  /** Its latest state; null until it is read. */
  party: PartySessionResource | null
  /** False while the party socket reconnects; the last state stays meanwhile. */
  connected: boolean
}

/**
 * Runs the party socket while a principal is signed in, and the party playback controller beside
 * it. An authorization change within the sign-in starts a new socket, as the playback session
 * runtime does, and a sign-out stops it. `PartyRuntime` runs it once, in the app shell.
 */
export function usePartyRuntime(): void {
  const ownership = useSyncExternalStore(subscribeOwnership, captureOwnership, captureOwnership)
  const principal = useAuthStore(state => state.principalSessionId)

  useEffect(() => {
    if (principal === null) {
      return undefined
    }
    const socket = new PartySocket()
    const unregister = registerPartySocket(socket)
    const stop = socket.start()
    return () => {
      unregister()
      stop()
    }
  }, [principal, ownership])

  usePartyPlaybackRuntime(principal, ownership)
}

/** The followed party as the party store holds it. */
export function useParty(): PartyView {
  return usePartyStore(useShallow(state => ({
    sessionId: state.sessionId,
    party: state.party,
    connected: state.connected,
  })))
}
