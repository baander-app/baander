import { QueryObserver } from '@tanstack/react-query'
import { AxiosHeaders, type InternalAxiosRequestConfig } from 'axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { getAdminPartyRoomsList, getGetAdminPartyRoomsListQueryKey } from '@/shared/api-client/gen/endpoints'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveRecoveryEvent, LiveSnapshot } from '@/shared/live/recovery'
import { adminLiveDescriptors } from '../../live-descriptors'

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: { getState: () => ({ accessToken: null, refreshToken: null }) },
}))
vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: () => null,
  getDpopNonce: () => null,
  setDpopNonce: vi.fn(),
}))

const previousAdapter = AXIOS_INSTANCE.defaults.adapter
const resources: Array<() => void> = []

afterEach(() => {
  resources.splice(0).reverse().forEach((cleanup) => cleanup())
  AXIOS_INSTANCE.defaults.adapter = previousAdapter
  vi.useRealTimers()
})

/** A coordinator over the admin descriptors, with the administrator's live families authorised. */
function setup() {
  vi.useFakeTimers({ now: 100_000 })
  const client = new OwnedQueryClient()
  const snapshot: LiveSnapshot = {
    status: 'current',
    authorityReady: true,
    families: ['admin-runtime'],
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
  const coordinator = new LiveQueryCoordinator(client, recovery, adminLiveDescriptors)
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

describe('party-room oversight refresh', () => {
  it('samples the party rooms every five seconds while the list is shown', async () => {
    const client = setup()
    let runningPartyId: string | null = null
    const adapter = vi.fn(async (config: InternalAxiosRequestConfig) => ({
      config,
      status: 200,
      statusText: 'OK',
      headers: new AxiosHeaders(),
      data: { data: [{ publicId: 'roomFridayFilms000001', runningPartyId }] },
    }))
    AXIOS_INSTANCE.defaults.adapter = adapter
    const key = getGetAdminPartyRoomsListQueryKey()
    const observer = new QueryObserver(client, {
      queryKey: key,
      queryFn: ({ signal }) => getAdminPartyRoomsList({ signal }),
      retry: false,
    })
    resources.push(observer.subscribe(() => undefined))

    await vi.advanceTimersByTimeAsync(200)
    const initialReads = adapter.mock.calls.length
    runningPartyId = 'partyStartedNow000001'
    await vi.advanceTimersByTimeAsync(5000)

    expect(adapter.mock.calls.length).toBe(initialReads + 1)
    expect(client.getQueryData(key)).toEqual({ data: [{ publicId: 'roomFridayFilms000001', runningPartyId: 'partyStartedNow000001' }] })
  })
})
