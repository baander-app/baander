import { QueryObserver } from '@tanstack/react-query'
import { AxiosHeaders, type InternalAxiosRequestConfig } from 'axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import {
  getGetPartyInvitationIndexQueryKey,
  getGetPartyRoomIndexQueryKey,
  getGetPartyRoomPreviewQueryKey,
  getPartyInvitationIndex,
  getPartyRoomIndex,
  getPartyRoomPreview,
} from '@/shared/api-client/gen/endpoints'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveRecoveryEvent, LiveSnapshot } from '@/shared/live/recovery'
import { partyLiveDescriptors } from '../../live-descriptors'

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: { getState: () => ({ accessToken: null, refreshToken: null }) },
}))
vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: () => null,
  getDpopNonce: () => null,
  setDpopNonce: vi.fn(),
}))

const ROOM_ID = 'roomFridayFilms000001'
const PARTY_ID = 'partyFriday0000000001'
const previousAdapter = AXIOS_INSTANCE.defaults.adapter
const resources: Array<() => void> = []

afterEach(() => {
  resources.splice(0).reverse().forEach((cleanup) => cleanup())
  AXIOS_INSTANCE.defaults.adapter = previousAdapter
  vi.useRealTimers()
})

/** A coordinator over the party descriptors, with the signed-in user's session family authorised. */
function setup() {
  vi.useFakeTimers({ now: 100_000 })
  const client = new OwnedQueryClient()
  const snapshot: LiveSnapshot = {
    status: 'current',
    authorityReady: true,
    families: ['sessions'],
    authorizationFingerprint: 'a'.repeat(16),
    health: { state: 'current', oldestPendingAgeMs: null },
  }
  let emit: (event: LiveRecoveryEvent) => void = () => undefined
  const recovery = {
    getSnapshot: () => snapshot,
    subscribe: () => () => undefined,
    subscribeEvents: (listener: typeof emit) => {
      emit = listener

      return () => undefined
    },
    completeRecovery: vi.fn(),
    resourceReadFailed: vi.fn(),
  }
  const coordinator = new LiveQueryCoordinator(client, recovery, partyLiveDescriptors)
  client.setCoordinator(coordinator)
  resources.push(() => client.dispose(), client.attach(), coordinator.start())
  emit({
    type: 'baseline',
    authority: {
      version: 1,
      families: [...snapshot.families],
      authorizationFingerprint: snapshot.authorizationFingerprint!,
      health: snapshot.health,
    },
  })

  return client
}

function answer(data: () => unknown) {
  return vi.fn(async (config: InternalAxiosRequestConfig) => ({
    config,
    status: 200,
    statusText: 'OK',
    headers: new AxiosHeaders(),
    data: data(),
  }))
}

describe('sampled party reads', () => {
  it('samples a room link every five seconds while it is shown, so a party that starts appears', async () => {
    const client = setup()
    let party: { publicId: string } | null = null
    const adapter = answer(() => ({ data: { publicId: ROOM_ID, status: party === null ? 'waiting' : 'running', party } }))
    AXIOS_INSTANCE.defaults.adapter = adapter
    const key = getGetPartyRoomPreviewQueryKey(ROOM_ID)
    const observer = new QueryObserver(client, {
      queryKey: key,
      queryFn: ({ signal }) => getPartyRoomPreview(ROOM_ID, { signal }),
      retry: false,
    })
    resources.push(observer.subscribe(() => undefined))

    await vi.advanceTimersByTimeAsync(200)
    const initialReads = adapter.mock.calls.length
    party = { publicId: 'partyStartedNow000001' }
    await vi.advanceTimersByTimeAsync(5000)

    expect(adapter.mock.calls.length).toBe(initialReads + 1)
    expect(client.getQueryData(key)).toEqual({ data: { publicId: ROOM_ID, status: 'running', party: { publicId: 'partyStartedNow000001' } } })
  })

  it('samples the host\'s list of invitations every five seconds, so a decline appears', async () => {
    const client = setup()
    let declinedAt: string | null = null
    const adapter = answer(() => ({ data: [{ userId: 'memberBen000000000002', declinedAt }] }))
    AXIOS_INSTANCE.defaults.adapter = adapter
    const key = getGetPartyInvitationIndexQueryKey(PARTY_ID)
    const observer = new QueryObserver(client, {
      queryKey: key,
      queryFn: ({ signal }) => getPartyInvitationIndex(PARTY_ID, { signal }),
      retry: false,
    })
    resources.push(observer.subscribe(() => undefined))

    await vi.advanceTimersByTimeAsync(200)
    const initialReads = adapter.mock.calls.length
    declinedAt = '2026-12-25T18:05:00+00:00'
    await vi.advanceTimersByTimeAsync(5000)

    expect(adapter.mock.calls.length).toBe(initialReads + 1)
    expect(client.getQueryData(key)).toEqual({ data: [{ userId: 'memberBen000000000002', declinedAt }] })
  })

  it('reads the list of the user\'s rooms on demand only', async () => {
    const client = setup()
    const adapter = answer(() => ({ data: [] }))
    AXIOS_INSTANCE.defaults.adapter = adapter
    const observer = new QueryObserver(client, {
      queryKey: getGetPartyRoomIndexQueryKey(),
      queryFn: ({ signal }) => getPartyRoomIndex({ signal }),
      retry: false,
    })
    resources.push(observer.subscribe(() => undefined))

    await vi.advanceTimersByTimeAsync(200)
    const initialReads = adapter.mock.calls.length
    await vi.advanceTimersByTimeAsync(30_000)

    expect(initialReads).toBe(1)
    expect(adapter.mock.calls.length).toBe(initialReads)
  })
})
