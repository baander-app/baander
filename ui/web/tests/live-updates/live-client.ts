import { vi } from 'vitest'
import { LIVE_QUERY_DESCRIPTORS } from '@/shared/live/descriptors'
import type { LiveFamily } from '@/shared/live/protocol'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveSnapshot } from '@/shared/live/recovery'

/**
 * A query client that the application's live updates keep current. `coordinator.hint()` stands for a
 * change on the server, and `release()` ends it.
 */
export function startLiveClient(families: LiveFamily[]) {
  const client = new OwnedQueryClient()
  const snapshot: LiveSnapshot = {
    status: 'current',
    authorityReady: true,
    families,
    authorizationFingerprint: 'a'.repeat(16),
    health: { state: 'current', oldestPendingAgeMs: null },
  }
  const recovery = {
    getSnapshot: () => snapshot,
    subscribe: () => () => undefined,
    subscribeEvents: () => () => undefined,
    completeRecovery: vi.fn(),
    resourceReadFailed: vi.fn(),
  }
  const coordinator = new LiveQueryCoordinator(client, recovery, LIVE_QUERY_DESCRIPTORS)
  client.setCoordinator(coordinator)
  const releases = [() => client.dispose(), client.attach(), coordinator.start()]

  return { client, coordinator, release: () => releases.reverse().forEach(release => release()) }
}

/** The families whose changes make the application read `key` again. */
export function familiesOf(key: readonly unknown[]): LiveFamily[] {
  return LIVE_QUERY_DESCRIPTORS
    .filter(descriptor => descriptor.matches(key))
    .map(descriptor => descriptor.family)
}
