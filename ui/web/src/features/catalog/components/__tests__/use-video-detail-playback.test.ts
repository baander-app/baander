import { act, renderHook } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { requestVideoPlayback } from '../../services/video-playback'
import { useVideoDetailPlayback } from '../use-video-detail-playback'

vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => ({ snapshot: null, endpoint: null, connected: true })
}))
vi.mock('../../hooks/use-video-presentation-error', () => ({
  useVideoPresentationError: () => null
}))
vi.mock('../../services/video-playback', () => ({
  requestVideoPlayback: vi.fn(() => new Promise<void>(() => {}))
}))

const movie = {
  titleKind: 'movie' as const,
  titleId: 'selectedTitle00000001',
  videoId: 'selectedVideo00000001',
  startSeconds: 0,
  title: 'Kampen',
  duration: 5400
}

describe('detail playback', () => {
  it('gives up a Play that has not started once the title is left', () => {
    const { result, unmount } = renderHook(() => useVideoDetailPlayback())
    act(() => result.current.play(movie))
    const [, options] = vi.mocked(requestVideoPlayback).mock.calls[0]
    expect(options?.abandon?.aborted).toBe(false)

    unmount()

    expect(options?.abandon?.aborted).toBe(true)
  })
})
