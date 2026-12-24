import { createElement, type ReactNode } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PlaybackSnapshotResource } from '@/shared/api-client/gen/endpoints'
import { PlaybackPreparationAbandoned } from '@/features/session/services/playback-execution'
import { PLAYBACK_SESSION_KEY, untilPlaybackRegistrationAnswered } from '@/features/session/services/playback-session-coordinator'
import { requestVideoPlayback } from '../../services/video-playback'
import { useVideoPresentation } from '../../stores/video-presentation-store'
import { useVideoDetailPlayback } from '../use-video-detail-playback'

const session = vi.hoisted(() => ({ snapshot: null as PlaybackSnapshotResource | null, connected: true }))
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => ({ snapshot: session.snapshot, endpoint: null, connected: session.connected })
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

/** The same movie paused on a device that still holds it. */
function heldSession(): PlaybackSnapshotResource {
  return { ...pausedSession(), activeDestinationId: 'television', activeIncarnationId: 'runner' }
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

/** A load the test settles: it stays pending until then. */
function pendingLoad() {
  let succeed!: () => void
  let fail!: (reason: Error) => void
  vi.mocked(requestVideoPlayback).mockReturnValueOnce(new Promise<void>((resolve, reject) => {
    succeed = resolve
    fail = reject
  }))
  return {
    succeed: () => act(async () => { succeed() }),
    fail: (reason: Error) => act(async () => { fail(reason) })
  }
}

describe('detail playback', () => {
  beforeEach(() => {
    session.snapshot = null
    session.connected = true
    useVideoPresentation.getState().select('')
    useVideoPresentation.getState().publish({ error: null })
    vi.mocked(requestVideoPlayback).mockClear()
    vi.mocked(untilPlaybackRegistrationAnswered).mockClear()
  })

  it('opens the player with a start wait at Play, while the load is still pending', () => {
    session.snapshot = { ...pausedSession(), media: null }
    pendingLoad()
    const { result } = render()
    const artwork = '/api/movies/selectedTitle00000001/backdrop'

    act(() => result.current.play({ ...movie, artwork }))

    expect(result.current.active).toEqual({ ...movie, artwork })
    expect(useVideoPresentation.getState().waiting).toMatchObject({ cause: 'start', target: null, joined: false })
  })

  it('waits for the saved position of a Play that resumes', () => {
    session.snapshot = { ...pausedSession(), media: null }
    pendingLoad()
    const { result } = render()

    act(() => result.current.play({ ...movie, startSeconds: 1234.5 }))

    expect(useVideoPresentation.getState().waiting).toMatchObject({ cause: 'start', target: 1234.5 })
  })

  it('starts a title left paused by a closed page from its cursor', () => {
    session.snapshot = pausedSession()
    pendingLoad()
    const { result } = render()

    act(() => result.current.play(movie))

    expect(requestVideoPlayback).toHaveBeenCalledExactlyOnceWith(
      { titleKind: movie.titleKind, titleId: movie.titleId, videoId: movie.videoId, startSeconds: 36.833 },
      { abandon: expect.any(AbortSignal) }
    )
    expect(result.current.active).toEqual({ ...movie, startSeconds: 36.833 })
    expect(useVideoPresentation.getState().waiting).toMatchObject({ cause: 'start', target: 36.833 })
  })

  it.each([['left paused by a closed page', pausedSession], ['held by a device', heldSession]])(
    'starts a chosen scene of a title %s where the scene begins', (_, current) => {
      session.snapshot = current()
      pendingLoad()
      const { result } = render()

      act(() => result.current.play({ ...movie, startSeconds: 1200, exactStart: true }))

      expect(requestVideoPlayback).toHaveBeenCalledExactlyOnceWith(
        { titleKind: movie.titleKind, titleId: movie.titleId, videoId: movie.videoId, startSeconds: 1200 },
        { abandon: expect.any(AbortSignal) }
      )
    })

  it('reopens a title a device is starting', () => {
    session.snapshot = { ...pausedSession(), transfer: { targetIncarnationId: 'television' } as PlaybackSnapshotResource['transfer'] }
    const { result } = render()

    act(() => result.current.play(movie))

    expect(requestVideoPlayback).not.toHaveBeenCalled()
  })

  it('reopens a title already held by the session without a wait', () => {
    session.snapshot = heldSession()
    const { result } = render()

    act(() => result.current.play(movie))

    expect(result.current.active).toEqual({ ...movie, startSeconds: 36.833 })
    expect(requestVideoPlayback).not.toHaveBeenCalled()
    expect(useVideoPresentation.getState().waiting).toBeNull()
  })

  it('closes the player and reports the failure of its load', async () => {
    session.snapshot = { ...pausedSession(), media: null }
    const load = pendingLoad()
    const { result } = render()
    act(() => result.current.play(movie))

    await load.fail(new Error('No video slot is free.'))

    expect(result.current.active).toBeNull()
    expect(useVideoPresentation.getState().error).toBe('No video slot is free.')
    expect(useVideoPresentation.getState().waiting).toBeNull()
  })

  it.each([
    ['leaves', (playback: ReturnType<typeof useVideoDetailPlayback>) => playback.leave()],
    ['closes', (playback: ReturnType<typeof useVideoDetailPlayback>) => playback.close()]
  ])('gives up the pending load as the viewer %s the player, and reports nothing for it', async (_case, leave) => {
    session.snapshot = { ...pausedSession(), media: null }
    const load = pendingLoad()
    const { result } = render()
    act(() => result.current.play(movie))
    const [, options] = vi.mocked(requestVideoPlayback).mock.calls[0]
    expect(options?.abandon?.aborted).toBe(false)

    act(() => leave(result.current))

    expect(options?.abandon?.aborted).toBe(true)
    await load.fail(new PlaybackPreparationAbandoned('The playback was given up before it started.'))
    expect(useVideoPresentation.getState().error).toBeNull()
  })

  it('loads a title the session holds while an earlier Play is still loading', async () => {
    session.snapshot = heldSession()
    const extraLoad = pendingLoad()
    pendingLoad()
    const { result } = render()
    const extra = { ...movie, titleKind: 'extra' as const, titleId: 'extraPlacement0000001', videoId: 'extraVideo00000000001' }

    act(() => result.current.play(extra))
    act(() => result.current.play(movie))
    await extraLoad.succeed()

    expect(requestVideoPlayback).toHaveBeenLastCalledWith(
      { titleKind: movie.titleKind, titleId: movie.titleId, videoId: movie.videoId, startSeconds: 36.833 },
      { abandon: expect.any(AbortSignal) }
    )
    expect(result.current.active).toEqual({ ...movie, startSeconds: 36.833 })
  })

  it('keeps the player of a later Play open once an earlier one fails', async () => {
    session.snapshot = { ...pausedSession(), media: null }
    const first = pendingLoad()
    pendingLoad()
    const { result } = render()
    const later = { ...movie, videoId: 'otherVersion000000001' }

    act(() => result.current.play(movie))
    act(() => result.current.play(later))
    await first.fail(new Error('The playback transfer failed or was superseded.'))

    expect(result.current.active).toEqual(later)
    expect(useVideoPresentation.getState().error).toBeNull()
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

  it('ends the wait of a Play the viewer leaves before the player takes it over', () => {
    session.snapshot = { ...pausedSession(), media: null }
    pendingLoad()
    const { result } = render()
    act(() => result.current.play(movie))
    expect(useVideoPresentation.getState().waiting).toMatchObject({ cause: 'start', joined: false })

    act(() => result.current.leave())

    expect(useVideoPresentation.getState().waiting).toBeNull()
  })

  it('keeps the wait the player took over when the viewer leaves', () => {
    session.snapshot = { ...pausedSession(), media: null }
    pendingLoad()
    const { result } = render()
    act(() => result.current.play(movie))
    act(() => useVideoPresentation.getState().updateWaiting(current => current && { ...current, joined: true }))

    act(() => result.current.close())

    expect(useVideoPresentation.getState().waiting).toMatchObject({ cause: 'start', joined: true })
  })

  it('ends only its own Play\'s wait when the page unmounts', () => {
    session.snapshot = { ...pausedSession(), media: null }
    pendingLoad()
    pendingLoad()
    const left = render()
    act(() => left.result.current.play(movie))
    left.unmount()
    expect(useVideoPresentation.getState().waiting).toBeNull()

    const other = render()
    const leaving = render()
    act(() => other.result.current.play(movie))
    const waiting = useVideoPresentation.getState().waiting
    leaving.unmount()

    expect(useVideoPresentation.getState().waiting).toBe(waiting)
  })

  it('reopens the paused title the registration answer brings on a device for a Play clicked before it', async () => {
    const registration = pendingRegistration()
    const { client, result } = render()

    act(() => result.current.play(movie))
    expect(untilPlaybackRegistrationAnswered).toHaveBeenCalledOnce()
    expect(result.current.active).toBeNull()

    client.setQueryData(PLAYBACK_SESSION_KEY, heldSession())
    await registration.answer()

    expect(result.current.active).toEqual({ ...movie, startSeconds: 36.833 })
    expect(requestVideoPlayback).not.toHaveBeenCalled()
  })

  it('decides a Play clicked while the connection is lost by the session the page finds when it is back', async () => {
    // The last session still names this page as the runner, but the page stopped its player with the connection.
    session.snapshot = heldSession()
    session.connected = false
    const registration = pendingRegistration()
    pendingLoad()
    const { client, result } = render()

    act(() => result.current.play(movie))
    expect(result.current.active).toBeNull()

    client.setQueryData(PLAYBACK_SESSION_KEY, pausedSession())
    await registration.answer()

    expect(requestVideoPlayback).toHaveBeenCalledExactlyOnceWith(
      { titleKind: movie.titleKind, titleId: movie.titleId, videoId: movie.videoId, startSeconds: 36.833 },
      { abandon: expect.any(AbortSignal) }
    )
    expect(result.current.active).toEqual({ ...movie, startSeconds: 36.833 })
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
    client.setQueryData(PLAYBACK_SESSION_KEY, heldSession())
    await first.answer()
    await second.answer()

    expect(requestVideoPlayback).not.toHaveBeenCalled()
    expect(result.current.active).toEqual({ ...movie, startSeconds: 36.833 })
  })
})
