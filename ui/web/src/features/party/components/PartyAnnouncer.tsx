import { useEffect, useRef, useState } from 'react'
import { useQueryClient, type QueryKey } from '@tanstack/react-query'
import type { TFunction } from 'i18next'
import { VisuallyHidden } from 'radix-ui'
import { toast } from 'sonner'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import {
  getGetPartyJoinRequestIndexQueryKey,
  type GetPartyJoinRequestIndex200,
  type PartySessionResource,
} from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import { usePartyJoinRequests } from '../hooks/use-party-join-requests'
import { usePartyViewOpen } from '../hooks/use-party-view'
import { nextItem } from '../party-state'
import { openPartyView } from '../services/party-view'
import { usePartyStore, type PartyMemberEvent, type PartyNoticeEvent } from '../stores/party-store'
import { usePartyViewStore } from '../stores/party-view-store'

interface Announcement {
  id: number
  text: string
}

function sameKey(a: QueryKey, b: QueryKey): boolean {
  return a.length === b.length && a.every((segment, index) => segment === b[index])
}

/** Who joined, who stepped out and whether a countdown began between two states of one party. */
function partyChanges(previous: PartySessionResource, next: PartySessionResource, me: string | null, t: TFunction): string[] {
  const texts: string[] = []
  if (previous.members !== undefined && next.members !== undefined) {
    const before = new Map(previous.members.map(member => [member.userId, member]))
    for (const member of next.members) {
      if (member.userId === me || member.displayName === undefined) {
        continue
      }
      const earlier = before.get(member.userId)
      if (earlier === undefined) {
        texts.push(t('party.announce.joined', { name: member.displayName }))
      } else if (member.state === 'stepped_out' && earlier.state !== 'stepped_out') {
        texts.push(t('party.announce.steppedOut', { name: member.displayName }))
      }
    }
  }
  const item = nextItem(next)
  if (next.stateDeadlineKind === 'countdown' && previous.stateDeadlineKind !== 'countdown' && item !== null && next.stateDeadlineAt !== null) {
    const seconds = Math.max(0, Math.round((Date.parse(next.stateDeadlineAt) - Date.parse(next.serverTime)) / 1000))
    texts.push(t('party.announce.countdown', { title: item.title, count: seconds }))
  }
  return texts
}

/**
 * Tells members what happens in the party while it is on screen or not. A polite live region
 * announces requests to join, joins, leaves, stepping out and the start of a countdown, but no
 * other change of sync state. A request to join raises a toast that opens the party while the
 * party is off screen, an administrator's removal of a member raises a toast for everyone, and a
 * party that ends opens its recap.
 */
export function PartyAnnouncer() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const [announcement, setAnnouncement] = useState<Announcement | null>(null)
  const viewOpen = usePartyViewOpen()
  const viewOpenRef = useRef(viewOpen)
  // Keeps the host's requests read while the party is off screen, for the toast and the chip.
  usePartyJoinRequests()

  useEffect(() => {
    viewOpenRef.current = viewOpen
  }, [viewOpen])

  useEffect(() => {
    const names = new Map<string, string>()
    let sequence = 0
    let knownSession: string | null = null
    let knownRequests: Set<string> | null = null

    const announce = (texts: readonly string[]) => {
      if (texts.length === 0) {
        return
      }
      sequence += 1
      setAnnouncement({
        id: sequence,
        text: texts.join(' '),
      })
    }

    const remember = (party: PartySessionResource | null) => {
      for (const member of party?.members ?? []) {
        if (member.userId !== undefined && member.displayName !== undefined) {
          names.set(member.userId, member.displayName)
        }
      }
    }

    const readRequests = (sessionId: string) => queryClient.invalidateQueries({
      queryKey: getGetPartyJoinRequestIndexQueryKey(sessionId),
    })

    const memberLeft = (event: PartyMemberEvent, me: string | null): string | null => {
      const name = names.get(event.userId)
      if (event.userId === me || name === undefined) {
        return null
      }
      if (event.reason === 'removed_by_administrator') {
        toast(t('party.announce.removedByAdministrator', { name }))
        return null
      }
      return event.reason === 'removed'
        ? t('party.announce.removed', { name })
        : t('party.announce.left', { name })
    }

    const noticed = ({ sessionId, notice }: PartyNoticeEvent): string | null => {
      if (notice === 'join_request' || notice === 'join_request_cancelled') {
        readRequests(sessionId)
        return null
      }
      if (notice !== 'party_ended' && notice !== 'party_ended_by_administrator') {
        return null
      }
      const endedByAdministrator = notice === 'party_ended_by_administrator'
      usePartyViewStore.getState().showRecap({
        sessionId,
        endedByAdministrator,
      })
      openPartyView()
      return endedByAdministrator ? t('party.announce.endedByAdministrator') : t('party.announce.ended')
    }

    remember(usePartyStore.getState().party)

    const stopParty = usePartyStore.subscribe((state, previous) => {
      const me = useAuthStore.getState().user?.publicId ?? null
      const texts: string[] = []
      if (state.party !== null && state.party !== previous.party) {
        if (previous.party !== null && previous.party.publicId === state.party.publicId) {
          texts.push(...partyChanges(previous.party, state.party, me, t))
        }
        remember(state.party)
      }
      const left = state.memberEvent !== previous.memberEvent && state.memberEvent?.action === 'leave'
        ? memberLeft(state.memberEvent, me)
        : null
      if (left !== null) {
        texts.push(left)
      }
      const notice = state.notice !== previous.notice && state.notice !== null ? noticed(state.notice) : null
      if (notice !== null) {
        texts.push(notice)
      }
      if (state.sessionId !== null && state.sessionId !== previous.sessionId) {
        usePartyViewStore.getState().dismissRecap()
      }
      // Requests made or withdrawn while the socket was down sent notices nobody heard.
      if (state.connected && !previous.connected && state.sessionId !== null) {
        readRequests(state.sessionId)
      }
      announce(texts)
    })

    const stopRequests = queryClient.getQueryCache().subscribe(event => {
      const sessionId = usePartyStore.getState().sessionId
      if (event.type !== 'updated' || event.action.type !== 'success' || sessionId === null
        || !sameKey(event.query.queryKey, getGetPartyJoinRequestIndexQueryKey(sessionId))) {
        return
      }
      const requests = (event.query.state.data as GetPartyJoinRequestIndex200 | undefined)?.data ?? []
      const known = knownSession === sessionId ? knownRequests : null
      knownSession = sessionId
      knownRequests = new Set(requests.map(request => request.userId))
      // The first read after the party is followed shows what was already pending, without a toast.
      if (known === null) {
        return
      }
      for (const request of requests.filter(pending => !known.has(pending.userId))) {
        const text = t('party.requests.asks', { name: request.displayName })
        if (viewOpenRef.current) {
          announce([text])
          continue
        }
        toast(text, {
          action: {
            label: t('party.requests.show'),
            onClick: openPartyView,
          },
        })
      }
    })

    return () => {
      stopParty()
      stopRequests()
    }
  }, [queryClient, t])

  return (
    <VisuallyHidden.Root role="status" aria-live="polite" aria-atomic="true">
      {announcement !== null && <span key={announcement.id}>{announcement.text}</span>}
    </VisuallyHidden.Root>
  )
}
