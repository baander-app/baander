import { AxiosError } from 'axios'
import type {
  PartyLinkPreviewResource,
  PartyPendingInvitationResource,
  PartyRoomMemberResource,
  PartyRoomPastPartyResource,
  PartyRoomResource,
  UserSettingResource,
} from '@/shared/api-client/gen/endpoints'
import { OTHER_PARTY_ID, PARTY_ID, partyState } from '../../__tests__/party-fixtures'

export { OTHER_PARTY_ID, PARTY_ID }

export const ROOM_ID = 'roomFridayFilms000001'
export const OTHER_ROOM_ID = 'roomSundayJams0000001'

export interface RecordedRequest {
  method: string
  url: string
  body: unknown
}

/** A deferred answer, for a request a test holds open while it checks what the tap already did. */
export interface Held {
  release: () => void
}

function conflict(reason: string): AxiosError {
  return new AxiosError('Conflict', 'ERR_BAD_REQUEST', undefined, undefined, {
    status: 409,
    statusText: 'Conflict',
    headers: {},
    config: {} as never,
    data: {
      error: {
        code: 409,
        message: 'Refused',
        details: { reason },
      },
    },
  })
}

function missing(): AxiosError {
  return new AxiosError('Not Found', 'ERR_BAD_REQUEST', undefined, undefined, {
    status: 404,
    statusText: 'Not Found',
    headers: {},
    config: {} as never,
    data: {
      error: {
        code: 404,
        message: 'Not found',
      },
    },
  })
}

/** When a request to join made now lapses: the server keeps one for fifteen minutes. */
export function requestLapse(afterMs = 15 * 60_000): string {
  return new Date(Date.now() + afterMs).toISOString()
}

export function preview(overrides: Partial<PartyLinkPreviewResource> = {}): PartyLinkPreviewResource {
  return {
    publicId: PARTY_ID,
    kind: 'jam',
    hostDisplayName: 'Anna',
    status: 'can_ask',
    barSource: null,
    recap: false,
    endedByAdministrator: false,
    requestExpiresAt: null,
    invitation: overrides.status === 'invited' ? 'open' : null,
    ...overrides,
  }
}

export function room(overrides: Partial<PartyRoomResource> = {}): PartyRoomResource {
  return {
    publicId: ROOM_ID,
    name: 'Friday films',
    ownerUserId: 'anna0000000000000001',
    ownerName: 'Anna',
    runningPartyId: null,
    createdAt: '2026-12-01T18:00:00+00:00',
    updatedAt: '2026-12-01T18:00:00+00:00',
    ...overrides,
  }
}

function mayHostSetting(value: boolean): UserSettingResource {
  return {
    key: 'party.may_host',
    choice: null,
    value,
    resetValue: true,
    source: 'default',
    editable: false,
    definition: {} as UserSettingResource['definition'],
  }
}

/**
 * The party server as the generated client reaches it, and every request it got. Tests mock
 * `customInstance` with `handle`.
 */
export const fakeServer = {
  requests: [] as RecordedRequest[],
  previews: new Map<string, PartyLinkPreviewResource | 'missing'>(),
  invitations: [] as PartyPendingInvitationResource[],
  mayHost: true,
  /** The party a start creates. */
  created: partyState({ kind: 'jam' }),
  /** Refusal codes by `METHOD path`, each answered once. */
  refusals: new Map<string, string>(),
  /** Requests by `METHOD path` that wait until the test releases them. */
  holds: new Map<string, Promise<void>>(),
  /** The signed-in user's own rooms, as the room list answers them. */
  rooms: [] as PartyRoomResource[],
  /** The party running in a room, by room; a room without one waits. */
  roomParties: new Map<string, PartyLinkPreviewResource>(),
  /** The people each room remembers. */
  roomMembers: new Map<string, PartyRoomMemberResource[]>(),
  /** Each room's past parties the user reads the recap of. */
  roomRecaps: new Map<string, PartyRoomPastPartyResource[]>(),
  /** Rooms of other owners, known to their link only. */
  otherRooms: [] as PartyRoomResource[],

  reset(): void {
    this.requests = []
    this.previews = new Map()
    this.invitations = []
    this.mayHost = true
    this.created = partyState({ kind: 'jam' })
    this.refusals = new Map()
    this.holds = new Map()
    this.rooms = []
    this.roomParties = new Map()
    this.roomMembers = new Map()
    this.roomRecaps = new Map()
    this.otherRooms = []
  },

  sent(method: string, path: string): RecordedRequest[] {
    return this.requests.filter(request => request.method === method && request.url === path)
  },

  /** Holds the request open until the returned release. */
  hold(method: string, path: string): Held {
    let release: () => void = () => undefined
    this.holds.set(`${method} ${path}`, new Promise<void>(resolve => {
      release = resolve
    }))
    return { release: () => release() }
  },

  async handle(url: string, options: { method?: string; body?: unknown }): Promise<unknown> {
    const method = options.method ?? 'GET'
    const body = typeof options.body === 'string' ? JSON.parse(options.body) as unknown : undefined
    this.requests.push({ method, url, body })
    const route = `${method} ${url}`
    const held = this.holds.get(route)
    if (held !== undefined) {
      this.holds.delete(route)
      await held
    }
    const refusal = this.refusals.get(route)
    if (refusal !== undefined) {
      this.refusals.delete(route)
      throw conflict(refusal)
    }

    if (method === 'GET' && url === '/api/user/settings') {
      return { data: [mayHostSetting(this.mayHost)] }
    }
    if (method === 'GET' && url === '/api/party/sessions/invitations') {
      return { data: this.invitations }
    }
    const declined = /^\/api\/party\/sessions\/invitations\/([^/]+)$/.exec(url)
    if (method === 'DELETE' && declined !== null) {
      this.invitations = this.invitations.filter(invitation => invitation.partyId !== declined[1])
      this.previews.set(declined[1], preview({ ...this.previewOf(declined[1]), invitation: 'declined' }))
      return undefined
    }
    const previewed = /^\/api\/party\/sessions\/([^/]+)\/preview$/.exec(url)
    if (method === 'GET' && previewed !== null) {
      const known = this.previews.get(previewed[1])
      if (known === undefined || known === 'missing') {
        throw missing()
      }
      return { data: known }
    }
    const asked = /^\/api\/party\/sessions\/([^/]+)\/requests\/$/.exec(url)
    if (method === 'POST' && asked !== null) {
      const next = preview({
        ...this.previewOf(asked[1]),
        status: 'requested',
        requestExpiresAt: requestLapse(),
      })
      this.previews.set(asked[1], next)
      return { data: next }
    }
    const cancelled = /^\/api\/party\/sessions\/([^/]+)\/requests\/me$/.exec(url)
    if (method === 'DELETE' && cancelled !== null) {
      this.previews.set(cancelled[1], preview({
        ...this.previewOf(cancelled[1]),
        status: 'can_ask',
        requestExpiresAt: null,
      }))
      return undefined
    }
    const joined = /^\/api\/party\/sessions\/([^/]+)\/join$/.exec(url)
    if (method === 'POST' && joined !== null) {
      return { data: { publicId: joined[1] } }
    }
    if (method === 'POST' && url === '/api/party/sessions/') {
      return { data: this.created }
    }
    const answered = this.handleRoom(method, url, body)
    if (answered !== undefined) {
      return answered.response
    }
    return { data: {} }
  },

  /** The party room routes; undefined for any other route. */
  handleRoom(method: string, url: string, body: unknown): { response: unknown } | undefined {
    if (url === '/api/party/rooms') {
      if (method === 'GET') {
        return { response: { data: this.rooms } }
      }
      const created = room({
        publicId: `roomCreated${String(this.rooms.length).padStart(10, '0')}`,
        name: (body as { name: string }).name,
      })
      this.rooms = [...this.rooms, created]
      return { response: { data: created } }
    }
    const roomRoute = /^\/api\/party\/rooms\/([^/]+)(\/preview|\/members|\/recaps|\/members\/[^/]+)?$/.exec(url)
    if (roomRoute === null) {
      return undefined
    }
    const [, roomId, rest = ''] = roomRoute
    const known = [...this.rooms, ...this.otherRooms].find(candidate => candidate.publicId === roomId)
    if (known === undefined) {
      throw missing()
    }
    if (rest === '/preview') {
      const party = this.roomParties.get(roomId) ?? null
      return {
        response: {
          data: {
            publicId: known.publicId,
            name: known.name,
            ownerName: known.ownerName,
            status: party === null ? 'waiting' : 'running',
            party,
          },
        },
      }
    }
    if (rest === '/members') {
      return { response: { data: this.roomMembers.get(roomId) ?? [] } }
    }
    if (rest === '/recaps') {
      return { response: { data: this.roomRecaps.get(roomId) ?? [] } }
    }
    if (rest.startsWith('/members/')) {
      const userId = rest.slice('/members/'.length)
      this.roomMembers.set(roomId, (this.roomMembers.get(roomId) ?? []).filter(person => person.userId !== userId))
      return { response: undefined }
    }
    if (method === 'PATCH') {
      const renamed = { ...known, name: (body as { name: string }).name }
      this.rooms = this.rooms.map(candidate => (candidate.publicId === roomId ? renamed : candidate))
      return { response: { data: renamed } }
    }
    this.rooms = this.rooms.filter(candidate => candidate.publicId !== roomId)
    return { response: undefined }
  },

  previewOf(partyId: string): Partial<PartyLinkPreviewResource> {
    const known = this.previews.get(partyId)
    return known === undefined || known === 'missing' ? { publicId: partyId } : known
  },
}
