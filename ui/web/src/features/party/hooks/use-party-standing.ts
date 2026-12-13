import { useEffect } from 'react'
import { usePartyStore, type PartyNoticeKind } from '../stores/party-store'

/** The notices that change where the user stands with a party: the page reads its preview again. */
const STANDING_NOTICES: ReadonlySet<PartyNoticeKind> = new Set([
  'joined',
  'left',
  'admitted',
  'declined',
  'removed',
  'removed_by_administrator',
  'access_ended',
  'party_ended',
  'party_ended_by_administrator',
])

/** Reads where the user stands again when their socket hears that it changed; null watches no party. */
export function useStandingNotices(publicId: string | null, reread: () => Promise<unknown>): void {
  useEffect(() => usePartyStore.subscribe((state, previous) => {
    const notice = state.notice
    if (publicId !== null && notice !== null && notice !== previous.notice && notice.sessionId === publicId
      && STANDING_NOTICES.has(notice.notice)) {
      reread().catch(() => undefined)
    }
  }), [publicId, reread])
}

/** Reads where the user stands again once their request to join lapses. */
export function useRequestLapse(expiresAt: string | null | undefined, reread: () => Promise<unknown>): void {
  useEffect(() => {
    const lapse = expiresAt ? Date.parse(expiresAt) : Number.NaN
    if (!Number.isFinite(lapse)) {
      return undefined
    }
    const timer = setTimeout(() => {
      reread().catch(() => undefined)
    }, Math.max(0, lapse - Date.now()))
    return () => clearTimeout(timer)
  }, [expiresAt, reread])
}
