import { create } from 'zustand'
import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { captureOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

/**
 * What the server tells one user about a party in a `party.notice` message.
 * `party_ended_by_administrator` names a party a super admin ended.
 */
export const PARTY_NOTICES = [
  'left',
  'removed',
  'removed_by_administrator',
  'access_ended',
  'party_ended',
  'party_ended_by_administrator',
  'joined',
  'join_request',
  'join_request_cancelled',
  'admitted',
  'declined',
] as const

export type PartyNoticeKind = typeof PARTY_NOTICES[number]

/** The notices that end the user's own part in the party they name; `left` reaches their other tabs. */
const DEPARTURES: ReadonlySet<PartyNoticeKind> = new Set([
  'left',
  'removed',
  'removed_by_administrator',
  'access_ended',
  'party_ended',
  'party_ended_by_administrator',
])

/** Why a member's participation ended, as a `party.member_event` leave names it. */
export const PARTY_LEAVE_REASONS = [
  'left',
  'removed',
  'removed_by_administrator',
  'access_ended',
  'account_deleted',
  'party_ended',
] as const

export type PartyLeaveReason = typeof PARTY_LEAVE_REASONS[number]

/** A member joining or leaving the followed party, as its room heard it. */
export interface PartyMemberEvent {
  sessionId: string
  action: 'join' | 'leave'
  /** The member's user public ID. */
  userId: string
  /** Why a member left; null for a join, and for a leave whose message names no reason. */
  reason: PartyLeaveReason | null
  /** Counts the member events this tab has received, so the same event twice is two events. */
  sequence: number
}

export interface PartyNoticeEvent {
  /** The party's public ID. */
  sessionId: string
  notice: PartyNoticeKind
  /** Counts the notices this tab has received, so the same notice twice is two events. */
  sequence: number
}

/** A party rule's refusal of a socket message, with the code the HTTP error body also carries. */
export interface PartyRefusalEvent {
  reason: string
  message: string
  sequence: number
}

interface PartyData {
  /** The public ID of the party this account takes part in, as this tab knows it; null for none. */
  sessionId: string | null
  /** That party's latest state; null until it is read. */
  party: PartySessionResource | null
  /** Whether the party socket is open. The last state stays while it reconnects. */
  connected: boolean
  notice: PartyNoticeEvent | null
  refusal: PartyRefusalEvent | null
  memberEvent: PartyMemberEvent | null
}

export interface PartyStoreState extends PartyData {
  follow: (sessionId: string) => void
  unfollow: () => void
  /**
   * Keeps the state when it belongs to the followed party and is not older than the state held.
   * Revisions only grow, and the server may send one revision more than once.
   */
  applyState: (party: PartySessionResource) => boolean
  setConnected: (connected: boolean) => void
  /** Records the notice; one that ends the user's part in the followed party also forgets it. */
  receiveNotice: (sessionId: string, notice: PartyNoticeKind) => void
  receiveRefusal: (reason: string, message: string) => void
  /** Records a member event of the followed party; one for another party is dropped. */
  receiveMemberEvent: (event: Omit<PartyMemberEvent, 'sequence'>) => void
  reset: () => void
}

const EMPTY: PartyData = {
  sessionId: null,
  party: null,
  connected: false,
  notice: null,
  refusal: null,
  memberEvent: null,
}

/**
 * The party this tab follows. It is never persisted, and it is cleared whenever the signed-in
 * principal changes, so one account's party never reaches the next account to sign in here.
 */
export const usePartyStore = create<PartyStoreState>()(
  withStoreDebug('party.party', withNoopGuard((set, get) => ({
    ...EMPTY,

    follow: sessionId => set(state => state.sessionId === sessionId ? state : {
      sessionId,
      party: null,
    }),

    unfollow: () => set({
      sessionId: null,
      party: null,
    }),

    applyState: party => {
      const state = get()
      if (party.publicId !== state.sessionId) {
        return false
      }
      if (state.party !== null && party.revision < state.party.revision) {
        return false
      }
      set({ party })
      return true
    },

    setConnected: connected => set({ connected }),

    receiveNotice: (sessionId, notice) => set(state => {
      const event: PartyNoticeEvent = {
        sessionId,
        notice,
        sequence: (state.notice?.sequence ?? 0) + 1,
      }
      if (DEPARTURES.has(notice) && sessionId === state.sessionId) {
        return {
          notice: event,
          sessionId: null,
          party: null,
        }
      }
      return { notice: event }
    }),

    receiveRefusal: (reason, message) => set(state => ({
      refusal: {
        reason,
        message,
        sequence: (state.refusal?.sequence ?? 0) + 1,
      },
    })),

    receiveMemberEvent: event => set(state => event.sessionId !== state.sessionId ? state : {
      memberEvent: {
        ...event,
        sequence: (state.memberEvent?.sequence ?? 0) + 1,
      },
    }),

    reset: () => set(EMPTY),
  }))),
)

let principal = captureOwnership().principal

// An authorization change within one sign-in keeps the party: the socket reads it again at once.
subscribeOwnership(() => {
  const current = captureOwnership().principal
  if (current === principal) {
    return
  }
  principal = current
  usePartyStore.getState().reset()
})
