import { QueryObserver } from '@tanstack/react-query'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { LiveQueryDescriptor } from '../descriptor-types'
import { OwnedQueryClient } from '../query-client'
import { LiveQueryCoordinator } from '../query-coordinator'
import type { LiveRecoveryEvent, LiveSnapshot } from '../recovery'

const resources: Array<() => void> = []

afterEach(() => {
  resources.splice(0).reverse().forEach(cleanup => cleanup())
  vi.useRealTimers()
})

function refusal(reason?: string): AxiosError {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('failed', undefined, config, undefined, {
    status: 503, statusText: '', headers: {}, config,
    data: { error: { message: 'failed', code: 503, ...(reason ? { details: { reason } } : {}) } },
  })
}

/** A mounted read of the catalog that fails with this error, and a live session that knows of a change. */
async function readsWithin(ms: number, error: AxiosError): Promise<{ reads: number; hint: () => Promise<number> }> {
  vi.useFakeTimers({ now: 100_000 })
  const client = new OwnedQueryClient()
  const snapshot: LiveSnapshot = {
    status: 'current', authorityReady: true, families: ['catalog'], authorizationFingerprint: 'a'.repeat(16),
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
  const descriptor: LiveQueryDescriptor = { family: 'catalog', matches: key => key[0] === 'albums' }
  const coordinator = new LiveQueryCoordinator(client, recovery, [descriptor])
  client.setCoordinator(coordinator)
  resources.push(() => client.dispose(), client.attach(), coordinator.start())
  emit({
    type: 'baseline',
    authority: { version: 1, families: ['catalog'], authorizationFingerprint: 'a'.repeat(16), health: snapshot.health },
  })
  const read = vi.fn(() => Promise.reject(error))
  resources.push(new QueryObserver(client, { queryKey: ['albums'], queryFn: read, retry: false }).subscribe(() => undefined))
  await vi.advanceTimersByTimeAsync(ms)

  return {
    reads: read.mock.calls.length,
    hint: async () => {
      coordinator.hint(['catalog'])
      await vi.advanceTimersByTimeAsync(ms)
      return read.mock.calls.length
    },
  }
}

describe('a live read that fails', () => {
  it('is repeated while the server is away', async () => {
    expect((await readsWithin(120_000, refusal())).reads).toBeGreaterThan(3)
  })

  it('waits for the next change once the database cancelled it at its time limit', async () => {
    const { reads, hint } = await readsWithin(120_000, refusal('query_time_limit'))

    expect(reads).toBe(1)
    expect(await hint()).toBe(2)
  })
})
