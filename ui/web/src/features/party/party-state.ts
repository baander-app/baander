import type {
  PartyMemberResource,
  PartySessionResource,
  PartySessionResourceQueueItem,
} from '@/shared/api-client/gen/endpoints'
import { partyRoomRoute } from './party-route'

/** What a member's row says about how they follow the party. */
export type PartyMemberRowState =
  | 'in_sync'
  | 'catching_up'
  | 'buffering'
  | 'stepped_out'
  | 'away'
  | 'no_stream'

export type PartyQueueItem = PartySessionResourceQueueItem

/**
 * A member's row state: their own state when they are not following, otherwise what their
 * following device last reported (`no_stream` when the party refused its stream start); null
 * before its first report.
 */
export function memberRowState(member: PartyMemberResource): PartyMemberRowState | null {
  const state: string | undefined = member.state
  if (state === 'stepped_out' || state === 'away') {
    return state
  }
  return member.syncHealth ?? null
}

/** The party's members; a listing without them reads as none. */
export function partyMembers(party: PartySessionResource): PartyMemberResource[] {
  return party.members ?? []
}

/** The display name of a member, as the party state last carried it. */
export function memberName(party: PartySessionResource, userId: string | null): string | null {
  if (userId === null) {
    return null
  }
  return partyMembers(party).find(member => member.userId === userId)?.displayName ?? null
}

/**
 * Whether the party waits to start the item it stands on: stopped on a queued current item,
 * before anyone started it or while it waits for the members' players to load it.
 */
export function inReadyCheck(party: PartySessionResource): boolean {
  return party.playbackState === 'stopped'
    && party.currentItem?.state === 'queued'
    && (party.stateDeadlineKind === null || party.stateDeadlineKind === 'item_start')
}

/** How many following members have loaded the current item, of how many follow. */
export function readiness(party: PartySessionResource): { ready: number; total: number } {
  const following = partyMembers(party).filter(member => member.state === 'following')
  return {
    ready: following.filter(member => member.loaded === true).length,
    total: following.length,
  }
}

/** The host steers; while control is shared, so does every member of a party that has a host. */
export function hasControl(party: PartySessionResource, userId: string | null): boolean {
  if (userId === null) {
    return false
  }
  return party.hostUserId === userId || (party.controlShared && party.hostUserId !== null)
}

export function isHost(party: PartySessionResource, userId: string | null): boolean {
  return userId !== null && party.hostUserId === userId
}

/** The queue entry the timeline stands on; null without one. */
export function currentQueueItem(party: PartySessionResource): PartyQueueItem | null {
  const currentId = party.currentItem?.publicId
  return (party.queue ?? []).find(item => item.publicId === currentId) ?? null
}

/** The items waiting for their turn, in queue order: queued, and not the one the timeline stands on. */
export function waitingItems(party: PartySessionResource): PartyQueueItem[] {
  const currentId = party.currentItem?.publicId
  return (party.queue ?? []).filter(item => item.state === 'queued' && item.publicId !== currentId)
}

/** The item a countdown leads to: the first waiting item whose media is still there. */
export function nextItem(party: PartySessionResource): PartyQueueItem | null {
  return waitingItems(party).find(item => item.mediaId !== null) ?? null
}

/** The address a party's link opens: the party route of this web app. */
export function partyLink(publicId: string): string {
  return `${window.location.origin}/party/${encodeURIComponent(publicId)}`
}

/** The permanent address of a party room: the room's route of this web app. */
export function partyRoomLink(roomId: string): string {
  return `${window.location.origin}${partyRoomRoute(roomId)}`
}
