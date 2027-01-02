import { isAxiosError } from 'axios'
import type { TFunction } from 'i18next'
import { apiErrorReason } from '@/features/auth/lib/parse-api-error'
import type { PartyNoticeKind } from './stores/party-store'

/**
 * Every reason a party refuses to start, admit, keep playing for a user or take another item, and
 * `rate_limited`, with which a busy server drops a command on the socket. The HTTP error body
 * carries the code as `error.details.reason`, and the socket's `error` message as `reason`.
 */
export const PARTY_REFUSAL_CODES = [
  'party_ended',
  'party_full',
  'party_join_declined',
  'party_removed_by_host',
  'party_removed_by_administrator',
  'parties_switched_off',
  'party_concurrent_limit',
  'party_no_stream_free',
  'party_may_not_host',
  'party_queue_full',
  'party_in_another_party',
  'party_not_invited',
  'party_invitee_removed_by_administrator',
  'party_room_busy',
  'party_invitations_full',
  'party_invitee_joined',
  'rate_limited',
] as const

export type PartyRefusalCode = typeof PARTY_REFUSAL_CODES[number]

/** The notices that end the user's own part in a party, or turn down their request to join it. */
export const OWN_PARTY_NOTICES = [
  'removed',
  'removed_by_administrator',
  'declined',
  'access_ended',
  'party_ended',
  'party_ended_by_administrator',
] as const satisfies readonly PartyNoticeKind[]

export type OwnPartyNotice = typeof OWN_PARTY_NOTICES[number]

const REFUSALS: ReadonlySet<string> = new Set(PARTY_REFUSAL_CODES)
const OWN_NOTICES: ReadonlySet<string> = new Set(OWN_PARTY_NOTICES)

export function isPartyRefusal(reason: unknown): reason is PartyRefusalCode {
  return typeof reason === 'string' && REFUSALS.has(reason)
}

export function isOwnPartyNotice(notice: PartyNoticeKind): notice is OwnPartyNotice {
  return OWN_NOTICES.has(notice)
}

/** The refusal a failed party request answered with; null for any other failure. */
export function partyRefusal(error: unknown): PartyRefusalCode | null {
  if (!isAxiosError(error) || error.response?.status !== 409) {
    return null
  }
  const reason = apiErrorReason(error)
  return isPartyRefusal(reason) ? reason : null
}

/** What happened and what to do next, for a party's refusal. */
export function partyRefusalMessage(refusal: PartyRefusalCode, t: TFunction): string {
  return t(`party.entry.refusal.${refusal}`)
}

/** What happened and what to do next, for a notice that ended the user's part in a party. */
export function ownPartyNoticeMessage(notice: OwnPartyNotice, t: TFunction): string {
  return t(`party.entry.notice.${notice}`)
}

/**
 * What a failed party request tells the user: the refusal's message, that the party link leads
 * nowhere, or that the request failed on the way.
 */
export function partyFailureMessage(error: unknown, t: TFunction): string {
  const refusal = partyRefusal(error)
  if (refusal !== null) {
    return partyRefusalMessage(refusal, t)
  }
  if (isAxiosError(error) && error.response?.status === 404) {
    return t('party.entry.notFound')
  }
  return t('party.entry.failed')
}
