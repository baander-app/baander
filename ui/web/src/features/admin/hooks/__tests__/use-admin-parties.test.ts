import { QueryObserver } from '@tanstack/react-query'
import { AxiosHeaders, type InternalAxiosRequestConfig } from 'axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { getAdminPartiesList, getGetAdminPartiesListQueryKey } from '@/shared/api-client/gen/endpoints'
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

describe('running-party oversight refresh', () => {
  it('samples the running parties every five seconds while the list is shown', async () => {
    const client = setup()
    let runningSeconds = 10
    const adapter = vi.fn(async (config: InternalAxiosRequestConfig) => ({
      config,
      status: 200,
      statusText: 'OK',
      headers: new AxiosHeaders(),
      data: { data: [{ publicId: 'WatchPartyPublicId001', runningSeconds }] },
    }))
    AXIOS_INSTANCE.defaults.adapter = adapter
    const key = getGetAdminPartiesListQueryKey()
    const observer = new QueryObserver(client, {
      queryKey: key,
      queryFn: ({ signal }) => getAdminPartiesList({ signal }),
      retry: false,
    })
    resources.push(observer.subscribe(() => undefined))

    await vi.advanceTimersByTimeAsync(200)
    const initialReads = adapter.mock.calls.length
    runningSeconds = 15
    await vi.advanceTimersByTimeAsync(5000)

    expect(adapter.mock.calls.length).toBe(initialReads + 1)
    expect(client.getQueryData(key)).toEqual({ data: [{ publicId: 'WatchPartyPublicId001', runningSeconds: 15 }] })
  })
})
