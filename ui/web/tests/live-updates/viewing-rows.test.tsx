import { act, cleanup, renderHook, screen, waitFor } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import MockAdapter from 'axios-mock-adapter'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { ViewingRows } from '@/features/catalog/components/ViewingRows'
import { useEpisodeSuccessor } from '@/features/catalog/hooks/use-episode-successor'
import { catalogLiveDescriptors } from '@/features/catalog/live-descriptors'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveSnapshot } from '@/shared/live/recovery'
import { render } from '../test-utils'

vi.mock('@/features/catalog/components/VideoArtwork', () => ({ VideoArtwork: () => <span /> }))

const originalAuth = useAuthStore.getState()
const releases: Array<() => void> = []
let http: MockAdapter

function member(publicId: string) {
  return { publicId, email: `${publicId}@baander.app`, name: publicId, roles: ['ROLE_USER'] }
}

beforeEach(() => {
  useAuthStore.setState({
    user: member('member-one'),
    isAuthenticated: true,
    principalSessionId: 'viewing-rows',
  })
  synchronizeOwnership('viewing-rows')
  http = new MockAdapter(AXIOS_INSTANCE)
})

afterEach(() => {
  cleanup()
  for (const release of releases.splice(0).reverse()) release()
  http.restore()
  useAuthStore.setState(originalAuth, true)
  synchronizeOwnership(null)
  vi.useRealTimers()
})

function setup() {
  const client = new OwnedQueryClient()
  const snapshot: LiveSnapshot = {
    status: 'current',
    authorityReady: true,
    families: ['activity', 'catalog', 'libraries'],
    authorizationFingerprint: 'a'.repeat(64),
    health: { state: 'current', oldestPendingAgeMs: null },
  }
  const coordinator = new LiveQueryCoordinator(client, {
    getSnapshot: () => snapshot,
    subscribe: () => () => undefined,
    subscribeEvents: () => () => undefined,
    completeRecovery: () => undefined,
    resourceReadFailed: () => undefined,
  }, catalogLiveDescriptors)
  client.setCoordinator(coordinator)
  releases.push(() => client.dispose(), client.attach(), coordinator.start())
  return { client, coordinator }
}

function item(title: string) {
  return {
    titleKind: 'episode',
    titleId: 'episode-one',
    videoId: 'video-one',
    title,
    seriesTitle: 'Voyage',
    posterUrl: null,
    seasonNumber: 1,
    episodeNumber: 1,
    positionSeconds: 30,
    lastPlayedAt: null,
    expiresAt: null,
  }
}

describe('personal viewing freshness', () => {
  it('gives every row filter and successor key one refresh owner', () => {
    for (const kind of ['episode', 'movie']) {
      const key = ['/api/user/continue-watching', { kind, limit: 20 }, 'member-one']
      const owners = catalogLiveDescriptors.filter(descriptor => descriptor.matches(key))
      expect(owners).toHaveLength(1)
      expect(owners[0].family).toBe('activity')
    }
    expect(catalogLiveDescriptors.filter(descriptor => descriptor.matches([
      '/api/user/up-next', { limit: 20 }, 'member-two',
    ]))).toHaveLength(1)
    expect(catalogLiveDescriptors.filter(descriptor => descriptor.matches([
      'catalog', 'episode-successor', 'episode-one', 'video-one',
    ]))).toEqual([expect.objectContaining({
      family: 'activity', refreshPolicy: 'sampled', sampleIntervalMs: 5000,
    })])
  })

  it('refreshes actual row reads after catalog deletion and a library grant change', async () => {
    const { client, coordinator } = setup()
    let title: string | null = 'Original episode'
    http.onGet(/^\/api\/user\/continue-watching/).reply(() => [200, {
      data: { items: title ? [item(title)] : [], nextOffset: null, expiresAt: null },
    }])
    http.onGet(/^\/api\/user\/up-next/).reply(200, {
      data: { items: [], nextOffset: null, expiresAt: null },
    })
    render(<QueryClientProvider client={client}><ViewingRows kind="episode" /></QueryClientProvider>)
    await screen.findByRole('button', { name: 'Resume Voyage: Original episode' })
    title = null
    act(() => coordinator.hint(['catalog']))
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Resume Voyage: Original episode' })).toBeNull())
    title = 'Newly available episode'
    act(() => coordinator.hint(['libraries']))
    await screen.findByRole('button', { name: 'Resume Voyage: Newly available episode' })
    title = null
    act(() => coordinator.hint(['libraries']))
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Resume Voyage: Newly available episode' })).toBeNull())
    expect(http.history.get.filter(request => request.url?.startsWith('/api/user/continue-watching')).length).toBeGreaterThanOrEqual(4)
  })

  it('drops cached member rows immediately when the signed-in member changes', async () => {
    const { client } = setup()
    http.onGet(/^\/api\/user\/continue-watching/).reply(() => [200, {
      data: {
        items: [item(useAuthStore.getState().user!.publicId)],
        nextOffset: null,
        expiresAt: null,
      },
    }])
    http.onGet(/^\/api\/user\/up-next/).reply(200, {
      data: { items: [], nextOffset: null, expiresAt: null },
    })
    render(<QueryClientProvider client={client}><ViewingRows kind="episode" /></QueryClientProvider>)
    await screen.findByRole('button', { name: 'Resume Voyage: member-one' })
    act(() => useAuthStore.setState({ user: member('member-two') }))
    expect(screen.queryByRole('button', { name: 'Resume Voyage: member-one' })).toBeNull()
    await screen.findByRole('button', { name: 'Resume Voyage: member-two' })
    const keys = client.getQueryCache().getAll().map(query => query.queryKey)
    expect(keys).toContainEqual(['/api/user/continue-watching', { kind: 'episode', limit: 20 }, 'member-two'])
  })

  it('samples uncaptured row changes only while the row remains visible and mounted', async () => {
    vi.useFakeTimers({ now: 100_000 })
    const { client, coordinator } = setup()
    let title = 'Before reorder'
    http.onGet(/^\/api\/user\/continue-watching/).reply(() => [200, {
      data: { items: [item(title)], nextOffset: null, expiresAt: null },
    }])
    const view = render(<QueryClientProvider client={client}><ViewingRows kind="movie" /></QueryClientProvider>)
    await act(async () => { await vi.advanceTimersByTimeAsync(200) })
    expect(screen.getByRole('button', { name: 'Resume Voyage: Before reorder' })).toBeVisible()
    title = 'After reorder'
    await act(async () => { await vi.advanceTimersByTimeAsync(5000) })
    expect(screen.getByRole('button', { name: 'Resume Voyage: After reorder' })).toBeVisible()
    coordinator.setVisible(false)
    const hidden = http.history.get.length
    await act(async () => { await vi.advanceTimersByTimeAsync(15_000) })
    expect(http.history.get).toHaveLength(hidden)
    coordinator.setVisible(true)
    await act(async () => { await vi.advanceTimersByTimeAsync(200) })
    expect(http.history.get.length).toBeGreaterThan(hidden)
    view.unmount()
    const closed = http.history.get.length
    await act(async () => { await vi.advanceTimersByTimeAsync(10_000) })
    expect(http.history.get).toHaveLength(closed)
  })

  it('keeps movie and episode query results separate for the same member', async () => {
    const { client } = setup()
    http.onGet(/^\/api\/user\/continue-watching/).reply(config => {
      const kind = new URL(config.url!, 'https://baander.app').searchParams.get('kind')
      return [200, {
        data: {
          items: [{ ...item(`${kind} title`), titleKind: kind, titleId: `${kind}-one` }],
          nextOffset: null,
          expiresAt: null,
        },
      }]
    })
    http.onGet(/^\/api\/user\/up-next/).reply(200, {
      data: { items: [], nextOffset: null, expiresAt: null },
    })
    render(
      <QueryClientProvider client={client}>
        <ViewingRows kind="movie" />
        <ViewingRows kind="episode" />
      </QueryClientProvider>
    )
    await screen.findByRole('button', { name: 'Resume Voyage: movie title' })
    await screen.findByRole('button', { name: 'Resume Voyage: episode title' })
    const keys = client.getQueryCache().getAll().map(query => query.queryKey)
    expect(keys).toContainEqual(['/api/user/continue-watching', { kind: 'movie', limit: 20 }, 'member-one'])
    expect(keys).toContainEqual(['/api/user/continue-watching', { kind: 'episode', limit: 20 }, 'member-one'])
  })

  it('refreshes the real successor hook for grants and stops sampling while hidden', async () => {
    vi.useFakeTimers({ now: 100_000 })
    const { client, coordinator } = setup()
    let candidate: ReturnType<typeof item> | null = item('Next episode')
    http.onGet('/api/tv/episodes/episode-one/videos/video-one/up-next').reply(() => [200, {
      data: {
        sourceEpisodeId: 'episode-one',
        sourceVideoId: 'video-one',
        fileHash: 'revision',
        creditsStartSeconds: 100,
        successor: candidate,
        successorStartSeconds: null,
        fileEndSuccessor: candidate,
        fileEndSourceEpisodeId: 'episode-one',
        sourceDurationSeconds: 120,
      },
    }])
    const hook = renderHook(() => useEpisodeSuccessor('video-one', 'episode-one', true), {
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
    })
    await act(async () => { await vi.advanceTimersByTimeAsync(200) })
    expect(hook.result.current.data?.successor?.title).toBe('Next episode')
    candidate = null
    act(() => coordinator.hint(['libraries']))
    await act(async () => { await vi.advanceTimersByTimeAsync(600) })
    expect(hook.result.current.data?.successor).toBeNull()
    coordinator.setVisible(false)
    const before = http.history.get.length
    await act(async () => { await vi.advanceTimersByTimeAsync(15_000) })
    expect(http.history.get).toHaveLength(before)
    coordinator.setVisible(true)
    await act(async () => { await vi.advanceTimersByTimeAsync(200) })
    expect(http.history.get.length).toBeGreaterThan(before)
    hook.unmount()
    const closed = http.history.get.length
    await act(async () => { await vi.advanceTimersByTimeAsync(10_000) })
    expect(http.history.get).toHaveLength(closed)
  })
})
