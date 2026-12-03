import { createElement, type ReactNode } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PlaybackSnapshotResource } from '@/shared/api-client/gen/endpoints'
import { PLAYBACK_SESSION_KEY, untilPlaybackRegistrationAnswered } from '@/features/session/services/playback-session-coordinator'
import { requestVideoPlayback } from '../../services/video-playback'
import { useVideoPresentation } from '../../stores/video-presentation-store'
import { useVideoDetailPlayback } from '../use-video-detail-playback'

const session = vi.hoisted(() => ({ snapshot: null as PlaybackSnapshotResource | null }))
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => ({ snapshot: session.snapshot, endpoint: null, connected: true })
}))
vi.mock('@/features/session/services/playback-session-coordinator', () => ({
  PLAYBACK_SESSION_KEY: ['session', 'current'],
  untilPlaybackRegistrationAnswered: vi.fn(() => Promise.resolve())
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

/** The session as a registration answer brings it: this movie paused at its cursor, with no runner. */
function pausedSession(): PlaybackSnapshotResource {
  return {
    schemaVersion: 1, publicId: 'session', revision: 37,
    media: { kind: 'video', publicId: movie.videoId, viewing: { titleKind: movie.titleKind, titleId: movie.titleId } },
    queue: [], currentTrackIndex: 0, position: 36.833, playbackState: 'paused', desiredState: 'paused',
    observedState: 'paused', selectedDestinationId: null, activeDestinationId: null, activeIncarnationId: null,
    transfer: null, destinations: [], commands: []
  }
}

function render(client = new QueryClient()) {
  const wrapper = ({ children }: { children: ReactNode }) => createElement(QueryClientProvider, { client }, children)
  return { client, ...renderHook(() => useVideoDetailPlayback(), { wrapper }) }
}

/**
 * A registration the test answers, or leaves unanswered: the session an answer brings is in the
 * cache before the wait ends.
 */
function pendingRegistration() {
  let answer!: () => void
  let refuse!: (reason: Error) => void
  vi.mocked(untilPlaybackRegistrationAnswered).mockReturnValueOnce(new Promise<void>((resolve, reject) => {
    answer = resolve
    refuse = reject
  }))
  return {
    answer: () => act(async () => { answer() }),
    refuse: () => act(async () => { refuse(new Error('Playback connection is unavailable.')) })
  }
}

describe('detail playback', () => {
  beforeEach(() => {
    session.snapshot = null
    useVideoPresentation.getState().publish({ error: null })
    vi.mocked(requestVideoPlayback).mockClear()
    vi.mocked(untilPlaybackRegistrationAnswered).mockClear()
  })

  it('gives up a Play that has not started once the title is left', () => {
    session.snapshot = { ...pausedSession(), media: null }
    const { result, unmount } = render()
    act(() => result.current.play(movie))
    const [, options] = vi.mocked(requestVideoPlayback).mock.calls[0]
    expect(options?.abandon?.aborted).toBe(false)

    unmount()

    expect(options?.abandon?.aborted).toBe(true)
  })

  it('reopens the paused title the registration answer brings for a Play clicked before it', async () => {
    const registration = pendingRegistration()
    const { client, result } = render()

    act(() => result.current.play(movie))
    expect(untilPlaybackRegistrationAnswered).toHaveBeenCalledOnce()
    expect(result.current.active).toBeNull()

    client.setQueryData(PLAYBACK_SESSION_KEY, pausedSession())
    await registration.answer()

    expect(result.current.active).toEqual({ ...movie, startSeconds: 36.833 })
    expect(requestVideoPlayback).not.toHaveBeenCalled()
  })

  it('loads a Play clicked while no registration is pending, which its request then refuses', async () => {
    const { result } = render()

    await act(async () => result.current.play(movie))

    expect(requestVideoPlayback).toHaveBeenCalledWith(
      { titleKind: movie.titleKind, titleId: movie.titleId, videoId: movie.videoId, startSeconds: 0 },
      { abandon: expect.any(AbortSignal) }
    )
  })

  it('reports the unavailable connection for a Play whose registration stays unanswered, without loading', async () => {
    const registration = pendingRegistration()
    const { result } = render()

    act(() => result.current.play(movie))
    await registration.refuse()

    expect(requestVideoPlayback).not.toHaveBeenCalled()
    expect(useVideoPresentation.getState().error).toBe('Playback connection is unavailable.')
  })

  it.each([
    ['closed', (playback: ReturnType<typeof useVideoDetailPlayback>) => playback.close()],
    ['left', (_playback: ReturnType<typeof useVideoDetailPlayback>, unmount: () => void) => unmount()]
  ])('starts nothing for a Play that waited for the registration once the player is %s', async (_case, leave) => {
    const registration = pendingRegistration()
    const { client, result, unmount } = render()

    act(() => result.current.play(movie))
    act(() => leave(result.current, unmount))
    client.setQueryData(PLAYBACK_SESSION_KEY, { ...pausedSession(), media: null })
    await registration.answer()

    expect(requestVideoPlayback).not.toHaveBeenCalled()
    expect(result.current.active).toBeNull()
  })

  it('reports nothing for a Play that waited for a registration left unanswered after the player was closed', async () => {
    const registration = pendingRegistration()
    const { result } = render()

    act(() => result.current.play(movie))
    act(() => result.current.close())
    await registration.refuse()

    expect(useVideoPresentation.getState().error).toBeNull()
  })

  it('decides only the latest of two Plays clicked before the registration', async () => {
    const first = pendingRegistration()
    const second = pendingRegistration()
    const { client, result } = render()

    act(() => result.current.play({ ...movie, videoId: 'otherVersion000000001' }))
    act(() => result.current.play(movie))
    client.setQueryData(PLAYBACK_SESSION_KEY, pausedSession())
    await first.answer()
    await second.answer()

    expect(requestVideoPlayback).not.toHaveBeenCalled()
    expect(result.current.active).toEqual({ ...movie, startSeconds: 36.833 })
  })
})
