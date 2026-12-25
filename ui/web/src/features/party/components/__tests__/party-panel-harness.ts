import { createElement, Fragment, type ReactElement } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import type {
  PartyInvitationResource,
  PartyJoinRequestResource,
  PartyMemberResource,
  PartyPersonResource,
  PartyRecapPlaylistResource,
  PartyRecapResource,
  PartySessionResource,
} from '@/shared/api-client/gen/endpoints'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { render } from '../../../../../tests/test-utils'
import { HOST_ID, PARTY_ID, partyState } from '../../__tests__/party-fixtures'

export { HOST_ID, PARTY_ID }

export const BEN_ID = 'memberBen000000000002'
export const CLEO_ID = 'memberCleo00000000003'
export const DAN_ID = 'memberDan000000000004'

function emptyRecap(): PartyRecapResource {
  return {
    publicId: PARTY_ID,
    kind: 'watch_party',
    endedAt: '2026-12-12T22:00:00+00:00',
    items: [],
  }
}

export interface RecordedRequest {
  method: string
  url: string
  body: unknown
}

/**
 * What the party server holds and answers for the generated client, and every request it got.
 * Tests mock `customInstance` with `handle`, so the generated functions and hooks reach it.
 */
export const fakeServer = {
  requests: [] as RecordedRequest[],
  joinRequests: [] as PartyJoinRequestResource[],
  people: [] as PartyPersonResource[],
  /** The party's invitations; an invite adds or renews one, and a withdrawal takes it away. */
  invitations: [] as PartyInvitationResource[],
  recap: emptyRecap(),
  playlist: null as PartyRecapPlaylistResource | null,
  /** A refusal code the next mutation answers with, as `error.details.reason` of a 409. */
  refuseNext: null as string | null,
  /** Whether a read of the invitations fails. */
  invitationsFail: false,

  reset(): void {
    this.requests = []
    this.joinRequests = []
    this.people = []
    this.invitations = []
    this.recap = emptyRecap()
    this.playlist = null
    this.refuseNext = null
    this.invitationsFail = false
  },

  sent(method: string, path: string): RecordedRequest[] {
    return this.requests.filter(request => request.method === method && request.url === path)
  },

  async handle(url: string, options: { method?: string; body?: unknown }): Promise<unknown> {
    const method = options.method ?? 'GET'
    const body = typeof options.body === 'string' ? JSON.parse(options.body) as unknown : undefined
    this.requests.push({ method, url, body })
    if (method !== 'GET' && this.refuseNext !== null) {
      const reason = this.refuseNext
      this.refuseNext = null
      const { AxiosError } = await import('axios')
      throw new AxiosError('Conflict', 'ERR_BAD_REQUEST', undefined, undefined, {
        status: 409,
        statusText: 'Conflict',
        headers: {},
        config: {} as never,
        data: { error: { code: 'conflict', message: 'Refused', details: { reason } } },
      })
    }

    const requests = /^\/api\/party\/sessions\/[^/]+\/requests\/$/
    const answer = /^\/api\/party\/sessions\/[^/]+\/requests\/([^/]+)\/(admit|decline)$/
    if (method === 'GET' && requests.test(url)) {
      return { data: this.joinRequests }
    }
    const answered = answer.exec(url)
    if (method === 'POST' && answered !== null) {
      this.joinRequests = this.joinRequests.filter(request => request.userId !== answered[1])
      return undefined
    }
    const invitations = /^\/api\/party\/sessions\/[^/]+\/invitations\/([^/?]*)/.exec(url)
    if (invitations !== null) {
      if (method === 'GET') {
        if (this.invitationsFail) {
          throw new Error('Network Error')
        }
        return { data: this.invitations }
      }
      const others = this.invitations.filter(invitation => invitation.userId !== invitations[1])
      const invited = this.people.find(person => person.userId === invitations[1])
      this.invitations = method === 'PUT' && invited !== undefined
        ? [...others, invitation(invited.userId, invited.displayName)]
        : others
      return undefined
    }
    if (method === 'GET' && url.startsWith('/api/party/people')) {
      return { data: this.people }
    }
    if (method === 'GET' && url.endsWith('/recap')) {
      return { data: this.recap }
    }
    if (method === 'POST' && url.endsWith('/recap/playlist')) {
      return { data: this.playlist }
    }
    return { data: {} }
  },
}

export function invitation(userId: string, displayName: string, overrides: Partial<PartyInvitationResource> = {}): PartyInvitationResource {
  return {
    userId,
    displayName,
    invitedAt: '2026-12-12T19:45:00+00:00',
    declinedAt: null,
    inParty: false,
    ...overrides,
  }
}

export function member(userId: string, displayName: string, overrides: Partial<PartyMemberResource> = {}): PartyMemberResource {
  return {
    publicId: `participant${userId.slice(-10)}`,
    userId,
    displayName,
    sessionId: PARTY_ID,
    role: userId === HOST_ID ? 'host' : 'member',
    audioProfileId: null,
    subtitleTrackId: null,
    joinedAt: '2026-12-12T19:30:00+00:00',
    state: 'following',
    syncHealth: 'in_sync',
    loaded: true,
    followDevice: null,
    ...overrides,
  }
}

type QueueEntry = NonNullable<PartySessionResource['queue']>[number]

export function queueItem(publicId: string, title: string, overrides: Partial<QueueEntry> = {}): QueueEntry {
  return {
    publicId,
    mediaKind: 'video',
    mediaId: `media${publicId.slice(-16)}`,
    state: 'queued',
    title,
    subtitle: null,
    addedBy: HOST_ID,
    addedByName: 'Anna',
    ...overrides,
  }
}

/** A playing watch party of Anna, the host, and Ben, standing on Arrival with two episodes waiting. */
export function playingParty(overrides: Partial<PartySessionResource> = {}): PartySessionResource {
  return partyState({
    members: [
      member(HOST_ID, 'Anna'),
      member(BEN_ID, 'Ben'),
    ],
    queue: [
      queueItem('itemArrival0000000001', 'Arrival'),
      queueItem('itemSicario0000000002', 'Sicario', { addedBy: BEN_ID, addedByName: 'Ben' }),
      queueItem('itemDune000000000003', 'Dune'),
    ],
    ...overrides,
  })
}

/** Signs the member in; the tests mock the auth store down to its user. */
export function signIn(userId: string): void {
  useAuthStore.setState({
    user: {
      publicId: userId,
      email: `${userId.slice(-6)}@baander.app`,
      name: null,
      roles: ['ROLE_USER'],
    },
  })
}

/** Where the router stands, for tests of navigation. */
function LocationProbe() {
  const location = useLocation()
  return createElement('output', { 'aria-label': 'Location' }, location.pathname)
}

export function renderWithClient(ui: ReactElement) {
  const client = new QueryClient({
    defaultOptions: {
      queries: { retry: false },
      mutations: { retry: false },
    },
  })
  const page = createElement(Fragment, null, ui, createElement(LocationProbe))
  const result = render(createElement(QueryClientProvider, { client },
    createElement(MemoryRouter, { initialEntries: ['/music'] },
      createElement(Routes, null, createElement(Route, { path: '*', element: page })))))
  return {
    ...result,
    client,
  }
}

/** Stubs `matchMedia` for a window of the width; only max-width queries are answered. */
export function setWindowWidth(width: number): void {
  window.matchMedia = ((query: string) => {
    const limit = /max-width:\s*(\d+)px/.exec(query)
    return {
      matches: limit !== null && width <= Number(limit[1]),
      media: query,
      onchange: null,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
      addListener: () => undefined,
      removeListener: () => undefined,
      dispatchEvent: () => false,
    }
  }) as typeof window.matchMedia
}
