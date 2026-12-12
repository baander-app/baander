import { PARTY_SYNC } from './party-sync-constants'

export type PartyMediaKind = 'video' | 'music'

/** A moment at which a member always seeks to the party's position, whatever the drift. */
export type PartySyncEvent = 'join' | 'seek' | 'item-start'

export type PartySyncAction = PartySyncDecision['action']

export interface PartyTimelineAnchor {
  /** The current item's position at the anchor instant, in seconds. */
  position: number
  /** The server instant the position was taken at, in milliseconds since the epoch. */
  instant: number
  /** False while the timeline is paused or holding. */
  playing: boolean
}

export interface PartyTargetInput {
  anchor: PartyTimelineAnchor
  /** The party clock's estimate of the server instant now, in milliseconds since the epoch. */
  serverNow: number
  mediaKind: PartyMediaKind
  /** The browser's reported audio output latency in seconds, or null when it reports none. */
  outputLatency: number | null
}

export interface PartySyncInput {
  mediaKind: PartyMediaKind
  /** The member's media position, in seconds. */
  position: number
  /** From `partyTargetPosition`. */
  target: number
  event?: PartySyncEvent
}

/**
 * What the member's player does next. Every decision names the playback rate to run at; a seek
 * goes through the player's tail-aware restore path, never a bare `currentTime` write.
 */
export type PartySyncDecision =
  | {
      action: 'none'
      /** Position minus target, in seconds; positive when ahead of the party. */
      drift: number
      playbackRate: 1
    }
  | {
      action: 'nudge'
      drift: number
      playbackRate: number
      preservesPitch: true
    }
  | {
      action: 'seek'
      drift: number
      playbackRate: 1
      position: number
    }

/**
 * The position the member's media should be at now. While playing, music leads the party by the
 * output latency: a sample leaves the element that long before it is heard.
 */
export function partyTargetPosition(input: PartyTargetInput): number {
  const { anchor, serverNow, mediaKind, outputLatency } = input
  if (!anchor.playing) {
    return anchor.position
  }

  const elapsed = (serverNow - anchor.instant) / 1_000
  const outputLead = mediaKind === 'music' ? (outputLatency ?? 0) : 0
  // A server time estimate a few milliseconds behind the anchor instant puts an item start below 0.
  return Math.max(0, anchor.position + elapsed + outputLead)
}

/**
 * Drift up to the tolerance is left alone, drift up to the seek boundary is closed with a
 * `playbackRate` nudge at the cap, and drift beyond it, or any join, party seek or item start,
 * is closed with one seek; the decisions after the seek nudge what remains.
 */
export function decidePartySync(input: PartySyncInput): PartySyncDecision {
  const { mediaKind, position, target, event } = input
  const tiers = PARTY_SYNC[mediaKind]
  const drift = position - target
  const distance = Math.abs(drift)

  if (event !== undefined || distance > tiers.seekBoundarySeconds) {
    return {
      action: 'seek',
      drift,
      playbackRate: 1,
      position: target,
    }
  }

  if (distance <= PARTY_SYNC.toleranceSeconds) {
    return {
      action: 'none',
      drift,
      playbackRate: 1,
    }
  }

  return {
    action: 'nudge',
    drift,
    playbackRate: drift > 0 ? 1 - tiers.maxRateNudge : 1 + tiers.maxRateNudge,
    preservesPitch: true,
  }
}
