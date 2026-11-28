import { act, renderHook } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { catalogLiveDescriptors } from '@/features/catalog/live-descriptors'
import { useVideoIntroSegments } from '@/features/catalog/hooks/use-video-intro-segments'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveSnapshot } from '@/shared/live/recovery'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn() },
}))

const resources: Array<() => void> = []

afterEach(() => {
  for (const release of resources.splice(0).reverse()) release()
  vi.useRealTimers()
  vi.restoreAllMocks()
  vi.mocked(AXIOS_INSTANCE.get).mockReset()
})

function setup() {
  vi.useFakeTimers({ now: 100_000 })
  const client = new OwnedQueryClient()
  const snapshot: LiveSnapshot = {
    status: 'current',
    authorityReady: true,
    families: ['catalog'],
    authorizationFingerprint: 'a'.repeat(64),
    health: { state: 'current', oldestPendingAgeMs: null },
  }
  const recovery = {
    getSnapshot: () => snapshot,
    subscribe: () => () => undefined,
    subscribeEvents: () => () => undefined,
    completeRecovery: vi.fn(),
    resourceReadFailed: vi.fn(),
  }
  const coordinator = new LiveQueryCoordinator(client, recovery, catalogLiveDescriptors)
  client.setCoordinator(coordinator)
  resources.push(() => client.dispose(), client.attach(), coordinator.start())
  return { client, coordinator }
}

describe('intro segment shared sampling', () => {
  it('refreshes corrected intervals and keys each episode/file pair separately', async () => {
    const { client } = setup()
    let end = 40
    vi.mocked(AXIOS_INSTANCE.get).mockImplementation(async () => ({
      data: {
        data: {
          segments: [{ episodePublicId: 'episode-1', type: 'intro', start: 10, end }]
        }
      }
    }))
    const hook = renderHook(({ videoId, episodeId }) => useVideoIntroSegments(videoId, episodeId), {
      initialProps: { videoId: 'video-1', episodeId: 'episode-1' },
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>
    })
    resources.push(() => hook.unmount())
    await act(async () => { await vi.advanceTimersByTimeAsync(200) })
    expect(hook.result.current.data?.[0].end).toBe(40)
    end = 45
    await act(async () => { await vi.advanceTimersByTimeAsync(5000) })
    expect(hook.result.current.data?.[0].end).toBe(45)
    hook.rerender({ videoId: 'alternate', episodeId: 'episode-1' })
    expect(hook.result.current.data).toBeUndefined()
    await act(async () => { await vi.advanceTimersByTimeAsync(200) })
    expect(AXIOS_INSTANCE.get).toHaveBeenLastCalledWith(
      '/api/tv/episodes/episode-1/videos/alternate/intro-segments',
      { signal: expect.any(AbortSignal) }
    )
    hook.rerender({ videoId: 'alternate', episodeId: 'episode-2' })
    expect(hook.result.current.data).toBeUndefined()
    await act(async () => { await vi.advanceTimersByTimeAsync(200) })
    expect(AXIOS_INSTANCE.get).toHaveBeenLastCalledWith(
      '/api/tv/episodes/episode-2/videos/alternate/intro-segments',
      { signal: expect.any(AbortSignal) }
    )
  })

  it('does not request intervals without an episode context', async () => {
    const { client } = setup()
    const hook = renderHook(() => useVideoIntroSegments('video-1'), {
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>
    })
    resources.push(() => hook.unmount())
    await act(async () => { await vi.advanceTimersByTimeAsync(6000) })
    expect(AXIOS_INSTANCE.get).not.toHaveBeenCalled()
  })
})
