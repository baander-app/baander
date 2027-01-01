import { createElement, type ReactNode } from 'react'
import { QueryClientProvider } from '@tanstack/react-query'
import { vi } from 'vitest'
import { LiveCoordinatorContext } from '@/shared/live/context'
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

interface LiveClientProps {
  live: Pick<ReturnType<typeof startLiveClient>, 'client' | 'coordinator'>
  children: ReactNode
}

/** Gives its children the query client of `startLiveClient`, as the application does. */
export function LiveClientProvider({ live: { client, coordinator }, children }: LiveClientProps) {
  return createElement(
    QueryClientProvider,
    { client },
    createElement(LiveCoordinatorContext.Provider, { value: coordinator }, children),
  )
}

/** The families whose changes make the application read `key` again. */
export function familiesOf(key: readonly unknown[]): LiveFamily[] {
  return LIVE_QUERY_DESCRIPTORS
    .filter(descriptor => descriptor.matches(key))
    .map(descriptor => descriptor.family)
}
