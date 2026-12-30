import type { PlaybackSnapshotResource } from '@/shared/api-client/gen/endpoints'

export function hasUnconfirmedPlayback(snapshot: PlaybackSnapshotResource | null | undefined): boolean {
  return !!snapshot?.activeIncarnationId
    && !snapshot.destinations.some(destination => destination.incarnationId === snapshot.activeIncarnationId && destination.available)
}

/**
 * Whether a device other than this page has playback and gives no sign of life. A registration of the
 * page's own that lapsed is renewed by its next report.
 */
export function isAnotherDeviceLost(snapshot: PlaybackSnapshotResource | null | undefined, ownIncarnationId: string | undefined): boolean {
  return hasUnconfirmedPlayback(snapshot) && snapshot?.activeIncarnationId !== ownIncarnationId
}

/** The destination kinds that run Bånder's own player, whose hold the server ends on the listener's word. */
const OVERRIDABLE_KINDS: ReadonlySet<string> = new Set(['browser', 'tv', 'mobile'])

/**
 * Whether "Play here anyway" applies: a hold can be overridden only once its destination is no
 * longer registered, which is the runner while no transfer is open, or the target of an uncertain
 * transfer, and only when that destination is of an overridable kind. A destination missing from the
 * list is offered, and the server decides.
 */
export function canOverrideHold(snapshot: PlaybackSnapshotResource | null | undefined): boolean {
  if (!snapshot) return false
  const listed = (incarnationId: string | null) => snapshot.destinations.find(destination => destination.incarnationId === incarnationId)
  const overridable = (incarnationId: string | null) => OVERRIDABLE_KINDS.has(listed(incarnationId)?.kind ?? 'browser')
  if (snapshot.transfer) {
    const targetIncarnationId = snapshot.transfer.targetIncarnationId
    return snapshot.transfer.state === 'uncertain' && !listed(targetIncarnationId)?.available && overridable(targetIncarnationId)
  }
  return hasUnconfirmedPlayback(snapshot) && overridable(snapshot.activeIncarnationId)
}

/** What a request says that the active runner did not answer, or that was refused because it gives no sign of life. */
export const UNCONFIRMED_PLAYBACK_REFUSAL = 'The other device does not answer, and it may still be playing. Stop it there, or choose Play here anyway.'
