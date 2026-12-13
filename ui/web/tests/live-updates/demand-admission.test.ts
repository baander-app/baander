import { QueryObserver } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import { setAuthorityPending, synchronizeOwnership } from '@/shared/live/ownership'
import type { LiveRecoveryEvent, LiveSnapshot } from '@/shared/live/recovery'

const disposals: Array<() => void> = []

beforeEach(() => {
  vi.useFakeTimers()
  synchronizeOwnership('demand-admission-account')
  setAuthorityPending(false)
})

afterEach(() => {
  disposals.splice(0).reverse().forEach(dispose => dispose())
  synchronizeOwnership(null)
  vi.useRealTimers()
})

function harness() {
  const client = new OwnedQueryClient()
  client.setDefaultOptions({ queries: { gcTime: Infinity, retry: false, staleTime: Infinity } })
  disposals.push(() => client.dispose())
  let snapshot: LiveSnapshot = {
    status: 'recovering',
    authorityReady: false,
    families: ['sessions'],
    authorizationFingerprint: 'a'.repeat(16),
    health: { state: 'current', oldestPendingAgeMs: null },
  }
  let emit: (event: LiveRecoveryEvent) => void = () => undefined
  let changed: () => void = () => undefined
  const coordinator = new LiveQueryCoordinator(client, {
    getSnapshot: () => snapshot,
    subscribe: listener => {
      changed = listener
      return () => undefined
    },
    subscribeEvents: listener => {
      emit = listener
      return () => undefined
    },
    completeRecovery: () => {
      snapshot = { ...snapshot, status: 'current' }
    },
    resourceReadFailed: () => undefined,
  }, [{ family: 'sessions', refreshPolicy: 'demand', matches: key => key[0] === 'party' }])
  client.setCoordinator(coordinator)
  disposals.push(coordinator.start())
  const authorityReady = () => {
    snapshot = { ...snapshot, authorityReady: true }
    emit({
      type: 'baseline',
      authority: { version: 1, families: ['sessions'], authorizationFingerprint: 'a'.repeat(16), health: snapshot.health },
    })
    changed()
  }
  const observe = (key: string, read: () => Promise<string>) => {
    const observer = new QueryObserver(client, { queryKey: ['party', key], queryFn: read })
    disposals.push(observer.subscribe(() => undefined))
    return observer
  }
  return { client, authorityReady, observe }
}

describe('demand reads and live admission', () => {
  it('reads a demand query refused before the live authority was ready once it is', async () => {
    const { authorityReady, observe } = harness()
    const read = vi.fn(async () => 'party')
    const observer = observe('opened-from-a-link', read)
    await vi.advanceTimersByTimeAsync(1000)
    expect(read).not.toHaveBeenCalled()

    authorityReady()
    await vi.advanceTimersByTimeAsync(1000)

    expect(read).toHaveBeenCalledTimes(1)
    expect(observer.getCurrentResult().data).toBe('party')
  })

  it('leaves a demand query that was never refused to its consumer', async () => {
    const { client, authorityReady, observe } = harness()
    authorityReady()
    await vi.advanceTimersByTimeAsync(1000)
    client.setQueryData(['party', 'pushed'], 'from the party socket')
    const read = vi.fn(async () => 'read')
    const observer = observe('pushed', read)
    await vi.advanceTimersByTimeAsync(1000)

    expect(read).not.toHaveBeenCalled()
    expect(observer.getCurrentResult().data).toBe('from the party socket')
  })
})
