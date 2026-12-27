import { capturePrincipal, isCurrentOwnership, type OwnershipStamp } from '@/shared/live/ownership'
import { partyHoldsPlayers } from '@/features/party/services/party-playback-hold'
import { getCurrentTime } from './player-time-tracker'
import type { Track } from './player-types'

/**
 * The song that the player showed when a film took the playback session. The session has one
 * position, which is the film's from then on, so this browser keeps the song's.
 */
export interface LeftSong {
  /** Null when the player showed no song. */
  publicId: string | null
  position: number
  owner: OwnershipStamp
}

export function leaveSong(track: Track | null): LeftSong {
  return {
    publicId: track?.publicId ?? null,
    // The player's clock is the party's while a party plays its songs here.
    position: partyHoldsPlayers('song') ? 0 : getCurrentTime(),
    owner: capturePrincipal(),
  }
}

/** Where `track` goes on: any other song than the one that was left starts at its beginning. */
export function leftPosition(left: LeftSong, track: Track | null): number {
  return track !== null && track.publicId === left.publicId ? left.position : 0
}

/** What an earlier page of this browser left, if it is this account's. */
export function ownLeftSong(left: LeftSong | null): LeftSong | null {
  return left !== null && isCurrentOwnership(left.owner) ? left : null
}

/** A stored value of an unknown version, or null for one that does not fit. */
export function storedLeftSong(value: unknown): LeftSong | null {
  const left = value as Partial<LeftSong> | null | undefined
  const fits = (typeof left?.publicId === 'string' || left?.publicId === null)
    && typeof left.position === 'number' && Number.isFinite(left.position) && left.position >= 0
    && typeof left.owner === 'object' && left.owner !== null
  return fits ? left as LeftSong : null
}
