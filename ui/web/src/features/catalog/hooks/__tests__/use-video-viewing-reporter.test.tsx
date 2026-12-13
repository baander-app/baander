import { StrictMode, type ReactNode } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { getPartySessionIndex, postActivityVideoProgress } from '@/shared/api-client/gen/endpoints'
import { partyState, PARTY_ID } from '@/features/party/__tests__/party-fixtures'
import { usePartyStore } from '@/features/party/stores/party-store'
import { useVideoViewingReporter } from '../use-video-viewing-reporter'

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  getGetPartySessionIndexQueryKey: () => ['/api/party/sessions/'],
  getPartySessionIndex: vi.fn(),
  postActivityVideoProgress: vi.fn(async () => ({}))
}))

afterEach(() => {
  vi.clearAllMocks()
  usePartyStore.getState().reset()
})

function mount(sourceGeneration?: string) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <StrictMode>
      <QueryClientProvider client={client}>{children}</QueryClientProvider>
    </StrictMode>
  )
  const hook = renderHook(({ videoId, generation }) => useVideoViewingReporter(videoId, {
    titleKind: 'extra',
    titleId: 'selectedTitle00000001'
  }, () => true, generation), {
    initialProps: { videoId: 'selectedVideo00000001', generation: sourceGeneration },
    wrapper
  })
  return { ...hook, client }
}

/** The account's party plays the selected video on another of the member's devices. */
function partyElsewhere() {
  const party = partyState({
    videoId: 'selectedVideo00000001',
    currentItem: {
      publicId: 'itemSelected000000001',
      mediaKind: 'video',
      mediaId: 'selectedVideo00000001',
      state: 'queued',
      duration: 5400
    }
  })
  usePartyStore.getState().follow(PARTY_ID)
  usePartyStore.getState().applyState(party)
  vi.mocked(getPartySessionIndex).mockResolvedValue({ data: [party] })
}

describe('personal video viewing reports', () => {
  it.each([
    ['no party', () => {}],
    ['a party playing the same video elsewhere', partyElsewhere]
  ])('reports personal playback with %s, without asking about parties', async (_, arrange) => {
    arrange()
    const hook = mount()
    act(() => hook.result.current.action('pause', 30, 'selectedVideo00000001'))
    await waitFor(() => expect(postActivityVideoProgress).toHaveBeenCalledExactlyOnceWith(
      'selectedVideo00000001',
      expect.objectContaining({ action: 'pause', positionSeconds: 30 }),
      expect.objectContaining({ signal: expect.any(AbortSignal) })
    ))
    expect(getPartySessionIndex).not.toHaveBeenCalled()
    hook.unmount()
    hook.client.clear()
  })

  it('ignores a callback from the previous file and abandons its report after the media changes', async () => {
    const hook = mount()
    vi.mocked(postActivityVideoProgress).mockImplementationOnce(() => new Promise(() => {}))
    act(() => hook.result.current.action('pause', 30, 'selectedVideo00000001'))
    await waitFor(() => expect(postActivityVideoProgress).toHaveBeenCalledTimes(1))
    const abandoned = vi.mocked(postActivityVideoProgress).mock.calls[0][2]?.signal

    hook.rerender({ videoId: 'replacedVideo00000001', generation: undefined })
    act(() => hook.result.current.action('pause', 50, 'selectedVideo00000001'))
    await act(async () => {})

    expect(abandoned?.aborted).toBe(true)
    expect(postActivityVideoProgress).toHaveBeenCalledTimes(1)
    hook.unmount()
    hook.client.clear()
  })

  it('fences a callback from the previous logical viewing while the same file stays mounted', async () => {
    const hook = mount('first-generation')
    const oldAction = hook.result.current.action
    hook.rerender({ videoId: 'selectedVideo00000001', generation: 'next-generation' })

    act(() => {
      oldAction('pause', 96, 'selectedVideo00000001')
      hook.result.current.action('pause', 50, 'selectedVideo00000001')
    })

    await waitFor(() => expect(postActivityVideoProgress).toHaveBeenCalledExactlyOnceWith(
      'selectedVideo00000001',
      expect.objectContaining({ sourceGeneration: 'next-generation', positionSeconds: 50 }),
      expect.objectContaining({ signal: expect.any(AbortSignal) })
    ))
    hook.unmount()
    hook.client.clear()
  })
})
