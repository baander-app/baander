import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, renderHook, waitFor } from '@testing-library/react'
import '@/shared/i18n'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { prepareKeepaliveRequest, sendKeepaliveRequest } from '@/shared/api-client/keepalive-request'
import { negotiateMediaDelivery } from '@/features/player/services/media-delivery'
import { attachHlsPlayback } from '../hls-playback'
import { attachNativePlayback } from '../native-playback'
import { useBaanderPlayer } from '../useBaanderPlayer'
import { SubtitleRevisionError } from '../subtitle-renderer'
import { readSubtitlePreferences, saveSeriesSubtitlePreference } from '@/features/settings/api/subtitle-preferences-api'
import type { VideoPlaybackInformation } from '../use-video-playback-information'
import type { PlaybackWaiting, PlaybackWaitingPort } from '../playback-waiting'
import { useVideoPresentation } from '../../stores/video-presentation-store'
import type { PlaybackObservation } from '@/features/session/services/playback-execution'

let subtitleInformation: VideoPlaybackInformation | undefined
const subtitleRuntime = vi.hoisted(() => ({
  fail: null as ((error: unknown) => void) | null,
  select: vi.fn(async () => {}),
  clock: vi.fn(),
  /** Whether a choice is still loading its file. */
  choosing: false,
  /** The party each renderer was created for. */
  parties: [] as Array<string | undefined>
}))
/** The video and party each playback information read named. */
const informationReads = vi.hoisted(() => [] as Array<[string, string | undefined]>)
vi.mock('@/shared/api-client/keepalive-request', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/shared/api-client/keepalive-request')>()),
  prepareKeepaliveRequest: vi.fn(async (method: 'DELETE', path: string) => ({
    method,
    url: `https://baander.app${path}`,
    headers: {}
  })),
  sendKeepaliveRequest: vi.fn()
}))
vi.mock('../use-video-playback-information', () => ({
  useVideoPlaybackInformation: (videoId: string, party?: string) => {
    informationReads.push([videoId, party])
    return { data: subtitleInformation }
  }
}))
vi.mock('@/features/settings/api/subtitle-preferences-api', () => ({
  readSubtitlePreferences: vi.fn(async () => ({ version: 0, effectiveTrackKey: null })),
  saveSeriesSubtitlePreference: vi.fn(async () => ({ version: 1 }))
}))
vi.mock('../subtitle-renderer', () => ({
  SubtitleRevisionError: class extends Error {},
  subtitleTrackLabel: (track: { title: string }) => track.title,
  createSubtitleRenderer: (_video: unknown, onError: (error: unknown) => void, _onNativeChoice: unknown, party?: string) => {
    subtitleRuntime.fail = onError
    subtitleRuntime.parties.push(party)
    return {
      clear: vi.fn(),
      detach: vi.fn(),
      isChoosing: () => subtitleRuntime.choosing,
      dispose: vi.fn(),
      select: subtitleRuntime.select,
      setClock: subtitleRuntime.clock,
      setAppearance: vi.fn()
    }
  }
}))
vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {
    post: vi.fn(),
    get: vi.fn(),
    delete: vi.fn(async () => ({ data: {} }))
  }
}))
vi.mock('@/features/session/services/playback-session-coordinator', () => ({
  getPlaybackClientRequestId: vi.fn(async () => 'client-request')
}))
vi.mock('@/features/player/services/media-delivery', async (importOriginal) => {
  const actual = await importOriginal<
    typeof import('@/features/player/services/media-delivery')
  >()
  return {
    detectDestinationCapabilities: vi.fn(async () => []),
    negotiateMediaDelivery: vi.fn(async () => ({
      kind: 'encoded',
      jobId: 'job-1'
    })),
    MediaCompatibilityError: class MediaCompatibilityError extends Error {},
    transcodeSessionLimitError: actual.transcodeSessionLimitError,
    partyNoStreamError: actual.partyNoStreamError
  }
})
vi.mock('../native-playback', () => ({
  attachNativePlayback: vi.fn((options: { onReady: () => void }) => {
    options.onReady()
    return () => {}
  })
}))
vi.mock('../hls-playback', () => ({
  attachHlsPlayback: vi.fn((options: { onReady: () => void }) => {
    options.onReady()
    return () => {}
  })
}))

interface SignSnapshot {
  jobId: string
  generation: number
  revision: number
  renditionSet: string
  sessionId: string
  ready: boolean
  url: string
  startTime: number
  duration: number
  position: number
  status: string
  preparationStage: string | null
}

const signSnapshot: SignSnapshot = {
  jobId: 'job-1',
  generation: 1,
  revision: 1,
  renditionSet: 'tier-720p',
  sessionId: 'session-1',
  ready: true,
  url: 'https://media.baander.app/signed/master.m3u8',
  startTime: 0,
  duration: 223,
  position: 0,
  status: 'running',
  preparationStage: null
}

const positionPosts: Array<{
  path: string
  payload: Record<string, unknown>
}> =
  []
let serverSnapshot: SignSnapshot = { ...signSnapshot }

describe('useBaanderPlayer seek handling', () => {
  let container: HTMLDivElement

  beforeEach(() => {
    positionPosts.length = 0
    serverSnapshot = { ...signSnapshot }
    vi.mocked(AXIOS_INSTANCE.post)
      .mockReset()
      .mockImplementation(async (path: string, payload?: unknown) => {
        if (path === '/api/stream/sign') return { data: serverSnapshot }
        if (typeof path === 'string' && path.includes('/position')) {
          const body = payload as Record<string, unknown>
          positionPosts.push({ path, payload: body })
          if (body.action === 'seek' && typeof body.position === 'number') {
            // A server seek restarts the encoder at a boundary at or before the target.
            serverSnapshot = {
              ...serverSnapshot,
              generation: serverSnapshot.generation + 1,
              revision: serverSnapshot.revision + 1,
              startTime: body.position,
              position: body.position
            }
          }
          return {
            data: { data: { acceptedGeneration: serverSnapshot.generation } }
          }
        }
        return { data: {} }
      })
    container = document.createElement('div')
    document.body.appendChild(container)
  })

  afterEach(() => {
    document.body.removeChild(container)
  })

  const settleAttachment = async () => {
    const containerRef = { current: container }
    const rendered = renderHook(
      ({ coordinated }) =>
        useBaanderPlayer({
          videoId: 'video-1',
          containerRef,
          coordinated
        }),
      { initialProps: { coordinated: true } }
    )
    await waitFor(() => {
      expect(
        vi
          .mocked(AXIOS_INSTANCE.post)
          .mock.calls.some(([path]) => path === '/api/stream/sign')
      ).toBe(true)
    })
    const video = container.querySelector('video')
    expect(video).not.toBeNull()
    Object.defineProperty(video, 'readyState', { configurable: true, value: 4 })
    await act(async () => {
      video!.dispatchEvent(new Event('canplay'))
    })
    return { rendered, video: video! }
  }

  it('does not convert a player-internal seek into a server seek', async () => {
    const { rendered, video } = await settleAttachment()
    positionPosts.length = 0

    await act(async () => {
      video.currentTime = 30
      video.dispatchEvent(new Event('seeking'))
    })

    expect(
      positionPosts.filter((post) => post.payload.action === 'seek')
    ).toEqual([])
    rendered.result.current.destroy()
  })

  it('still submits a user seek to the session', async () => {
    const { rendered } = await settleAttachment()
    positionPosts.length = 0

    rendered.result.current.seekTo(100)
    for (let index = 0; index < 10; index += 1) {
      await Promise.resolve()
      if (positionPosts.some((post) => post.payload.action === 'seek')) break
    }

    expect(
      positionPosts.some(
        (post) =>
          post.payload.action === 'seek' && post.payload.position === 100
      )
    ).toBe(true)
    rendered.result.current.destroy()
  })
})

interface Snapshot extends SignSnapshot {
  jobIds: string[]
}
type SignBody = {
  party?: string
  refresh?: boolean
  jobIds?: string[]
  attachedSet?: string
  position?: number
  status?: string
}
type PositionBody = {
  action: string
  position: number
}

function gone(reason: string) {
  return Object.assign(new Error('Gone'), {
    isAxiosError: true,
    response: {
      status: 410,
      data: { error: 'The playback sessions have ended.', reason }
    }
  })
}

// A start the server could not get accepted before its admission deadline, naming its stage.
function busy(preparationStage: string) {
  return Object.assign(new Error('Request failed with status code 503'), {
    isAxiosError: true,
    response: {
      status: 503,
      headers: { 'retry-after': '1' },
      data: { error: { message: 'No video slot is free.', code: 503, details: { preparationStage } } }
    }
  })
}

function unavailable(retryAfter?: string) {
  return Object.assign(new Error('Unavailable'), {
    isAxiosError: true,
    response: { status: 503, headers: retryAfter === undefined ? {} : { 'retry-after': retryAfter }, data: {} }
  })
}

// A start that failed for good: the server's error, which no attempt repeats.
function broken() {
  return Object.assign(new Error('Request failed with status code 500'), {
    isAxiosError: true,
    response: { status: 500, data: {} }
  })
}

function qualityUnavailable(qualityTier: string) {
  return Object.assign(new Error('Request failed with status code 422'), {
    isAxiosError: true,
    response: {
      status: 422,
      data: {
        error: {
          message: 'The requested quality is unavailable.',
          code: 422,
          details: { reason: 'requested_quality_unavailable', qualityTier }
        }
      }
    }
  })
}

// The server's English message differs from the player's text, which comes from its own translations.
function limited(limit: number) {
  return Object.assign(new Error('Request failed with status code 409'), {
    isAxiosError: true,
    response: {
      status: 409,
      data: {
        error: {
          message: 'The account holds too many video sessions.',
          code: 409,
          details: { reason: 'transcode_session_limit', limit }
        }
      }
    }
  })
}

const sessionLimitMessage =
  'This account already holds the 6 video sessions the server allows, and they are in use. Stop playback on another device and try again.'

describe('useBaanderPlayer sessions and source end', () => {
  let container: HTMLDivElement
  let server: Snapshot
  let signs: SignBody[]
  let controls: Array<PositionBody & { session: string }>
  let sign: (body: SignBody) => Snapshot
  const mounted: Array<{ unmount: () => void }> = []
  const play = HTMLMediaElement.prototype.play
  const pause = HTMLMediaElement.prototype.pause

  const first: Snapshot = {
    jobId: 'job-1',
    jobIds: ['job-1'],
    generation: 1,
    revision: 1,
    renditionSet: 'job-1.1',
    sessionId: 'session-1',
    ready: true,
    url: 'https://media.baander.app/signed/master.m3u8?set=job-1.1',
    startTime: 0,
    duration: 223.59,
    position: 0,
    status: 'running',
    preparationStage: null
  }

  beforeEach(() => {
    subtitleInformation = undefined
    vi.mocked(readSubtitlePreferences).mockReset().mockResolvedValue({ version: 0, effectiveTrackKey: null, choice: null, source: 'source' })
    vi.mocked(saveSeriesSubtitlePreference).mockClear()
    subtitleRuntime.select.mockReset().mockResolvedValue(undefined)
    subtitleRuntime.choosing = false
    subtitleRuntime.clock.mockClear()
    server = { ...first }
    vi.mocked(AXIOS_INSTANCE.delete).mockReset().mockResolvedValue({ data: {} })
    signs = []
    controls = []
    sign = () => server
    HTMLMediaElement.prototype.play = vi.fn(async () => {})
    HTMLMediaElement.prototype.pause = vi.fn()
    vi.mocked(attachHlsPlayback).mockClear()
    vi.mocked(attachNativePlayback).mockClear()
    vi.mocked(negotiateMediaDelivery)
      .mockReset()
      .mockResolvedValue({ kind: 'encoded', jobId: 'job-1' } as never)
    vi.mocked(AXIOS_INSTANCE.post)
      .mockReset()
      .mockImplementation(async (path: string, payload?: unknown) => {
        if (path === '/api/stream/sign') {
          signs.push(payload as SignBody)
          return { data: sign(payload as SignBody) }
        }
        const body = payload as PositionBody
        controls.push({ ...body, session: path.split('/')[4] })
        if (body.action === 'seek') {
          // A seek restarts the encoders six seconds before the target, in a new generation.
          const startTime = Math.max(0, Math.floor(body.position / 6) * 6 - 18)
          server = {
            ...server,
            generation: server.generation + 1,
            revision: server.revision + 1,
            startTime,
            position: body.position,
            renditionSet: `${server.jobId}.${server.generation + 1}`,
            url: `https://media.baander.app/signed/master.m3u8?set=${server.jobId}.${server.generation + 1}`
          }
          return { data: { data: { acceptedGeneration: server.generation } } }
        }
        if (body.action === 'pause' || body.action === 'resume') {
          server = {
            ...server,
            revision: server.revision + 1,
            status: body.action === 'pause' ? 'paused' : 'running',
            position: body.position
          }
        }
        return { data: { data: {} } }
      })
    container = document.createElement('div')
    document.body.appendChild(container)
  })

  afterEach(() => {
    // A player left running would keep signing into the next test.
    for (const hook of mounted.splice(0)) hook.unmount()
    HTMLMediaElement.prototype.play = play
    HTMLMediaElement.prototype.pause = pause
    document.body.removeChild(container)
  })

  // A media element whose clock and seek state the test owns, as jsdom plays nothing.
  const completed = vi.fn()
  const mount = async (
    element: {
      seekable?: number
      staysSeeking?: boolean
      episodeId?: string
      canControlPresentation?: () => boolean
      onViewingTick?: (position: number, playing: boolean, videoId: string) => void
      onViewingAction?: (action: 'progress' | 'pause' | 'seek' | 'end', position: number, videoId: string) => void
      waiting?: PlaybackWaitingPort
      party?: string
      startPosition?: number
      startPaused?: boolean
    } = {}
  ) => {
    // One ref object for the hook's lifetime: a new one on every render would remount the player.
    const containerRef = { current: container }
    completed.mockClear()
    const rendered = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video-1',
        episodeId: element.episodeId,
        containerRef,
        coordinated: true,
        onCompleted: completed,
        onViewingTick: element.onViewingTick,
        onViewingAction: element.onViewingAction,
        canControlPresentation: element.canControlPresentation,
        waiting: element.waiting,
        party: element.party,
        startPosition: element.startPosition,
        startPaused: element.startPaused
      })
    )
    mounted.push(rendered)
    const video = container.querySelector('video')!
    const state = {
      time: 0,
      seeking: false,
      paused: true,
      ended: false,
      buffered: [[0, first.duration]] as Array<[number, number]>,
      sought: [] as number[],
      log: [] as Array<number | 'play'>
    }
    Object.defineProperty(video, 'readyState', { configurable: true, value: 4 })
    Object.defineProperty(video, 'currentTime', {
      configurable: true,
      get: () => state.time,
      set: (value: number) => {
        state.time = value
        state.sought.push(value)
        state.log.push(+value.toFixed(3))
        state.seeking = element.staysSeeking === true && value > 0
      }
    })
    Object.defineProperty(video, 'seeking', {
      configurable: true,
      get: () => state.seeking
    })
    Object.defineProperty(video, 'paused', {
      configurable: true,
      get: () => state.paused
    })
    Object.defineProperty(video, 'ended', {
      configurable: true,
      get: () => state.ended
    })
    Object.defineProperty(video, 'buffered', {
      configurable: true,
      get: () => ({
        length: state.buffered.length,
        start: (index: number) => state.buffered[index]![0],
        end: (index: number) => state.buffered[index]![1],
      })
    })
    video.play = vi.fn(async () => {
      state.log.push('play')
      if (!state.paused) return
      state.paused = false
      video.dispatchEvent(new Event('play'))
    })
    video.pause = vi.fn(() => {
      if (state.paused) return
      state.paused = true
      video.dispatchEvent(new Event('pause'))
    })
    // Loading a new source resets the element, as a browser does.
    video.load = vi.fn(() => {
      state.paused = true
      state.seeking = false
      state.time = 0
    })
    if (element.seekable !== undefined) {
      Object.defineProperty(video, 'seekable', {
        configurable: true,
        value: { length: 1, start: () => 0, end: () => element.seekable }
      })
      Object.defineProperty(video, 'duration', {
        configurable: true,
        value: element.seekable
      })
    }
    await waitFor(() => {
      expect(signs.length > 0 || vi.mocked(attachNativePlayback).mock.calls.length > 0 || attachments() > 0).toBe(true)
    })
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
    })
    return {
      rendered,
      video,
      state,
      execution: rendered.result.current.execution
    }
  }
  const seeks = () =>
    controls
      .filter((control) => control.action === 'seek')
      .map((control) => control.position)
  const attachments = () => vi.mocked(attachHlsPlayback).mock.calls.length
  const signal = () => AbortSignal.timeout(4000)

  it('keeps the video mounted until explicit stop confirms authenticated cancellation', async () => {
    const { execution, video, state } = await mount()
    state.time = 42
    let retire!: () => void
    vi.mocked(AXIOS_INSTANCE.delete).mockImplementationOnce(
      () => new Promise((resolve) => {
        retire = () => resolve({ data: {} })
      })
    )
    let stopped = false
    let stop!: ReturnType<typeof execution.execute>
    act(() => {
      stop = execution.execute('stop', undefined, signal()).then((observation) => {
        stopped = true
        return observation
      })
    })
    await waitFor(() => expect(retire).toBeDefined())
    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledWith(
      '/api/transcode/sessions/session-1',
      expect.objectContaining({ signal: expect.any(AbortSignal) })
    )
    expect(video.isConnected).toBe(true)
    expect(stopped).toBe(false)
    await act(async () => {
      retire()
      expect(await stop).toMatchObject({ observedState: 'stopped', position: 42 })
    })
    expect(video.isConnected).toBe(false)
  })

  it('retries the same owned session when explicit stop cancellation fails', async () => {
    const { execution, video } = await mount()
    vi.mocked(AXIOS_INSTANCE.delete).mockRejectedValueOnce(
      new Error('Cancellation is unavailable.')
    )
    await act(async () => {
      await expect(execution.execute('stop', undefined, signal()))
        .rejects.toThrow('Cancellation is unavailable.')
    })
    expect(video.isConnected).toBe(true)
    await act(async () => {
      expect(await execution.execute('stop', undefined, signal()))
        .toMatchObject({ observedState: 'stopped' })
    })
    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledTimes(2)
    for (const [path] of vi.mocked(AXIOS_INSTANCE.delete).mock.calls) {
      expect(path).toBe('/api/transcode/sessions/session-1')
    }
    expect(video.isConnected).toBe(false)
  })

  it('stops the local video without retiring a presentation after ownership moves', async () => {
    const { execution, video } = await mount({ canControlPresentation: () => false })

    await act(async () => {
      expect(await execution.execute('stop', undefined, signal()))
        .toMatchObject({ observedState: 'stopped' })
    })

    expect(AXIOS_INSTANCE.delete).not.toHaveBeenCalled()
    expect(video.isConnected).toBe(false)
  })

  it('retires the transcode session of a released preparation that the playback session never handed to it', async () => {
    const { execution, video, state } = await mount({ canControlPresentation: () => false })
    state.time = 7

    await act(async () => {
      expect(await execution.release(signal()))
        .toMatchObject({ observedState: 'stopped', position: 7 })
    })

    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledExactlyOnceWith(
      '/api/transcode/sessions/session-1',
      expect.objectContaining({ signal: expect.any(AbortSignal) })
    )
    expect(video.isConnected).toBe(false)
  })

  describe('the end of its stream when the page goes away', () => {
    const release = 'https://baander.app/api/transcode/sessions/session-1'
    const sent = () => vi.mocked(sendKeepaliveRequest).mock.calls.map(([request]) => request.url)
    const signed = () =>
      waitFor(
        () => expect(prepareKeepaliveRequest).toHaveBeenCalledWith('DELETE', '/api/transcode/sessions/session-1'),
        { timeout: 3000 }
      )
    beforeEach(() => {
      vi.mocked(prepareKeepaliveRequest).mockClear()
      vi.mocked(sendKeepaliveRequest).mockClear()
    })
    afterEach(() => {
      // A kept release outlives its player until the page goes away.
      window.dispatchEvent(new Event('pagehide'))
    })

    it('ends it before a later pagehide listener can unmount the player', async () => {
      // The playback session registers its pagehide listener before any player mounts, and its
      // disconnect can tear the player down before a later listener runs. Chromium calls a window's
      // listeners in the order they were added, whatever their phase; added in the capture phase,
      // this one runs first here as well.
      const teardown = () => {
        for (const hook of mounted.splice(0)) hook.unmount()
      }
      window.addEventListener('pagehide', teardown, { capture: true })
      try {
        const { video } = await mount()
        await signed()

        act(() => {
          window.dispatchEvent(new Event('pagehide'))
        })

        expect(sent()).toEqual([release])
        expect(video.isConnected).toBe(false)
      } finally {
        window.removeEventListener('pagehide', teardown, { capture: true })
      }
      window.dispatchEvent(new Event('pagehide'))
      expect(sent()).toEqual([release])
    })

    it('still ends it after the player stopped because the page lost its playback session', async () => {
      const { execution, video } = await mount()
      await signed()

      await act(async () => {
        execution.localRecovery.fence()
        expect(await execution.execute('stop', undefined, signal()))
          .toMatchObject({ observedState: 'stopped' })
      })

      // The page may still recover the stream, so the stop leaves it running.
      expect(video.isConnected).toBe(false)
      expect(AXIOS_INSTANCE.delete).not.toHaveBeenCalled()
      expect(sendKeepaliveRequest).not.toHaveBeenCalled()

      window.dispatchEvent(new Event('pagehide'))
      expect(sent()).toEqual([release])
    })

    it('has nothing left to end after a stop that ended the stream', async () => {
      const { execution, video } = await mount()
      await signed()

      await act(async () => {
        expect(await execution.execute('stop', undefined, signal()))
          .toMatchObject({ observedState: 'stopped' })
      })
      expect(AXIOS_INSTANCE.delete).toHaveBeenCalledExactlyOnceWith(
        '/api/transcode/sessions/session-1',
        expect.objectContaining({ signal: expect.any(AbortSignal) })
      )
      expect(video.isConnected).toBe(false)

      window.dispatchEvent(new Event('pagehide'))
      expect(sendKeepaliveRequest).not.toHaveBeenCalled()
    })
  })

  it('keeps a released preparation mounted until its transcode session is retired', async () => {
    const { execution, video } = await mount({ canControlPresentation: () => false })
    vi.mocked(AXIOS_INSTANCE.delete).mockRejectedValueOnce(
      new Error('Cancellation is unavailable.')
    )

    await act(async () => {
      await expect(execution.release(signal())).rejects.toThrow('Cancellation is unavailable.')
    })

    expect(video.isConnected).toBe(true)
  })

  it.each(['copy negotiation', 'encoded signing'] as const)(
    'retires initial %s that resolves during explicit stop without attaching it',
    async (startup) => {
      let completeAdmission!: () => void
      const sessionId = startup === 'copy negotiation'
        ? 'initial-copy-session'
        : 'initial-encoded-session'
      if (startup === 'copy negotiation') {
        vi.mocked(negotiateMediaDelivery).mockImplementationOnce(
          () => new Promise((resolve) => {
            completeAdmission = () => resolve({
              kind: 'copy',
              url: 'https://media.baander.app/signed/copy.m3u8',
              jobId: 'initial-copy-job',
              sessionId,
              selection: null,
              requestId: 'client-request',
              reason: null
            })
          })
        )
      } else {
        vi.mocked(AXIOS_INSTANCE.post).mockImplementationOnce(
          () => new Promise((resolve) => {
            completeAdmission = () => resolve({ data: { ...first, sessionId } })
          })
        )
      }
      const containerRef = { current: container }
      const rendered = renderHook(() => useBaanderPlayer({
        videoId: 'video-1',
        containerRef,
        coordinated: true
      }))
      mounted.push(rendered)
      const video = container.querySelector('video')!
      await waitFor(() => expect(completeAdmission).toBeDefined())
      let stopped = false
      let stop!: ReturnType<typeof rendered.result.current.execution.execute>
      act(() => {
        stop = rendered.result.current.execution.execute('stop', undefined, signal())
          .then((observation) => {
            stopped = true
            return observation
          })
      })
      await act(async () => {})
      expect(stopped).toBe(false)
      expect(video.isConnected).toBe(true)
      let retire!: () => void
      vi.mocked(AXIOS_INSTANCE.delete).mockImplementationOnce(
        () => new Promise((resolve) => {
          retire = () => resolve({ data: {} })
        })
      )
      await act(async () => completeAdmission())
      await waitFor(() => expect(retire).toBeDefined())
      expect(AXIOS_INSTANCE.delete).toHaveBeenCalledWith(
        `/api/transcode/sessions/${sessionId}`,
        expect.objectContaining({ signal: expect.any(AbortSignal) })
      )
      expect(stopped).toBe(false)
      expect(attachments()).toBe(0)
      expect(attachNativePlayback).not.toHaveBeenCalled()
      await act(async () => {
        retire()
        expect(await stop).toMatchObject({ observedState: 'stopped' })
      })
      expect(video.isConnected).toBe(false)
      expect(attachments()).toBe(0)
      expect(attachNativePlayback).not.toHaveBeenCalled()
    }
  )

  it('sends the attached rendition set with a refresh, never with a start', async () => {
    await mount()
    expect(signs[0]).not.toHaveProperty('refresh')
    expect(signs[0]).not.toHaveProperty('attachedSet')

    await waitFor(
      () => {
        expect(signs.some((body) => body.refresh === true)).toBe(true)
      },
      { timeout: 3000 }
    )

    expect(
      signs
        .filter((body) => body.refresh === true)
        .every((body) => body.attachedSet === 'job-1.1')
    ).toBe(true)
  })

  it('keeps its attachment while the signed set stays and replaces it for a new generation', async () => {
    await mount()
    await waitFor(
      () => {
        expect(
          signs.filter((body) => body.refresh === true).length
        ).toBeGreaterThan(0)
      },
      { timeout: 3000 }
    )
    expect(attachments()).toBe(1)

    server = {
      ...server,
      generation: 2,
      revision: 2,
      renditionSet: 'job-1.2',
      url: 'https://media.baander.app/signed/master.m3u8?set=job-1.2'
    }

    await waitFor(
      () => {
        expect(attachments()).toBe(2)
      },
      { timeout: 3000 }
    )
    await waitFor(
      () => {
        expect(signs.at(-1)?.attachedSet).toBe('job-1.2')
      },
      { timeout: 3000 }
    )
  })

  it.each([
    { delivery: 'encoded', start: (body: SignBody) => body.refresh !== true },
    {
      delivery: 'copy',
      start: (body: SignBody) => body.jobIds?.[0] === 'job-2'
    }
  ])(
    'continues at its position on a new session after its $delivery sessions expired',
    async ({ delivery, start }) => {
      vi.mocked(negotiateMediaDelivery)
        .mockResolvedValueOnce({ kind: delivery, jobId: 'job-1' } as never)
        .mockResolvedValue({ kind: delivery, jobId: 'job-2' } as never)
      const { rendered, state } = await mount()
      state.time = 42
      const second: Snapshot = {
        ...first,
        jobId: 'job-2',
        jobIds: ['job-2'],
        sessionId: 'session-2',
        renditionSet: 'job-2.1',
        url: 'https://media.baander.app/signed/master.m3u8?set=job-2.1'
      }
      sign = (body) => {
        if (start(body)) {
          if (server.jobId !== 'job-2') server = second
          return server
        }
        if (body.jobIds?.[0] === 'job-1') throw gone('expired')
        return server
      }

      await waitFor(
        () => {
          expect(
            controls.some(
              (control) =>
                control.session === 'session-2' && control.action === 'seek'
            )
          ).toBe(true)
        },
        { timeout: 4000 }
      )

      // The ended delivery is dropped with the ended sessions: a copy delivery names its job.
      expect(vi.mocked(negotiateMediaDelivery)).toHaveBeenCalledTimes(2)
      expect(
        controls
          .filter(
            (control) =>
              control.session === 'session-2' && control.action === 'seek'
          )
          .map((control) => control.position)
      ).toEqual([42])
      expect(signs.filter(start)).toHaveLength(
        delivery === 'encoded' ? 2 : signs.filter(start).length
      )
      expect(rendered.result.current.error).toBeNull()
      await waitFor(
        () => {
          expect(attachments()).toBe(2)
        },
        { timeout: 3000 }
      )
    }
  )

  // Sessions that expire while the test's player holds them, and one new session set to continue on.
  const expireSessions = () => {
    const second: Snapshot = {
      ...first,
      jobId: 'job-2',
      jobIds: ['job-2'],
      sessionId: 'session-2',
      renditionSet: 'job-2.1',
      url: 'https://media.baander.app/signed/master.m3u8?set=job-2.1'
    }
    sign = (body) => {
      if (body.refresh !== true) {
        if (server.jobId !== 'job-2') server = second
        return server
      }
      if (body.jobIds?.[0] === 'job-1') throw gone('expired')
      return server
    }
  }
  const onNewSession = () =>
    controls
      .filter((control) => control.session === 'session-2')
      .map((control) => `${control.action} ${control.position}`)

  it('continues paused at its position when its sessions expired while it was paused', async () => {
    const { rendered, video, state, execution } = await mount()
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    // Paused on the element, as with its own controls: the player still counts as started.
    state.time = 42
    await act(async () => {
      video.pause()
    })
    await waitFor(() => {
      expect(server.status).toBe('paused')
    })
    const plays = vi.mocked(video.play).mock.calls.length
    expireSessions()

    await waitFor(
      () => {
        expect(onNewSession()).toEqual(['seek 42', 'pause 42'])
      },
      { timeout: 4000 }
    )
    await waitFor(
      () => {
        expect(attachments()).toBe(2)
      },
      { timeout: 3000 }
    )
    await waitFor(() => {
      expect(server.status).toBe('paused')
    })
    // Several signings later the element has still not started by itself.
    await new Promise((resolve) => setTimeout(resolve, 1500))

    expect(vi.mocked(video.play).mock.calls.length).toBe(plays)
    expect(state.paused).toBe(true)
    expect(server).toMatchObject({
      sessionId: 'session-2',
      status: 'paused',
      position: 42
    })
    expect(onNewSession()).toEqual(['seek 42', 'pause 42'])
    expect(rendered.result.current.error).toBeNull()
  })

  it('pauses the new session without a seek when it expired while paused at the start', async () => {
    const { rendered, state, execution } = await mount()
    await act(async () => {
      await execution.execute('pause', undefined, signal())
    })
    await waitFor(() => {
      expect(server.status).toBe('paused')
    })
    expireSessions()

    await waitFor(
      () => {
        expect(onNewSession()).toEqual(['pause 0'])
      },
      { timeout: 4000 }
    )
    await waitFor(
      () => {
        expect(attachments()).toBe(2)
      },
      { timeout: 3000 }
    )

    expect(state.paused).toBe(true)
    expect(server).toMatchObject({ sessionId: 'session-2', status: 'paused' })
    expect(rendered.result.current.error).toBeNull()
  })

  it('continues playing at its position when its sessions expired while it was playing', async () => {
    const { rendered, video, state, execution } = await mount({ seekable: first.duration })
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    state.time = 42
    const plays = vi.mocked(video.play).mock.calls.length
    expireSessions()

    await waitFor(
      () => {
        expect(attachments()).toBe(2)
      },
      { timeout: 4000 }
    )
    await waitFor(
      () => {
        expect(state.paused).toBe(false)
      },
      { timeout: 3000 }
    )

    expect(vi.mocked(video.play).mock.calls.length).toBeGreaterThan(plays)
    expect(
      onNewSession().filter((control) => !control.startsWith('progress'))
    ).toEqual(['seek 42'])
    expect(server).toMatchObject({ sessionId: 'session-2', status: 'running' })
    expect(rendered.result.current.error).toBeNull()
  })

  it('fails when a paused restart loses its new session before that session answered a refresh or a control', async () => {
    const { rendered, video, state, execution } = await mount()
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    state.time = 42
    await act(async () => {
      video.pause()
    })
    await waitFor(() => {
      expect(server.status).toBe('paused')
    })
    const second: Snapshot = {
      ...first,
      jobId: 'job-2',
      jobIds: ['job-2'],
      sessionId: 'session-2',
      renditionSet: 'job-2.1'
    }
    // The new sessions are gone at once: they refuse the restart's controls and every refresh.
    const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
      async (path: string, payload?: unknown) => {
        if (path.includes('/session-2/'))
          throw Object.assign(new Error('Not found'), {
            isAxiosError: true,
            response: { status: 404, data: {} }
          })
        return post(path, payload)
      }
    )
    sign = (body) => {
      if (body.refresh === true) throw gone('expired')
      server = second
      return server
    }

    await waitFor(
      () => {
        expect(rendered.result.current.error).toBe(
          'Playback could not continue on a new session.'
        )
      },
      { timeout: 6000 }
    )

    expect(rendered.result.current.state).toBe('error')
    expect(onNewSession()).toEqual([])
    expect(signs.filter((body) => body.refresh !== true)).toHaveLength(2)
  }, 10000)

  it('restarts a paused player again when its held new session expires later', async () => {
    const { rendered, video, state, execution } = await mount()
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    state.time = 42
    await act(async () => {
      video.pause()
    })
    await waitFor(() => {
      expect(server.status).toBe('paused')
    })
    const plays = vi.mocked(video.play).mock.calls.length
    const ended = new Set<string>()
    let started = 1
    sign = (body) => {
      if (body.refresh !== true) {
        started += 1
        server = {
          ...first,
          jobId: `job-${started}`,
          jobIds: [`job-${started}`],
          sessionId: `session-${started}`,
          renditionSet: `job-${started}.1`,
          url: `https://media.baander.app/signed/master.m3u8?set=job-${started}.1`
        }
        return server
      }
      if (ended.has(body.jobIds?.[0] ?? '')) throw gone('expired')
      return server
    }
    const on = (session: string) =>
      controls
        .filter((control) => control.session === session)
        .map((control) => `${control.action} ${control.position}`)

    // The first night: the paused tab's sessions expire and it continues paused on new ones.
    ended.add('job-1')
    await waitFor(
      () => {
        expect(on('session-2')).toEqual(['seek 42', 'pause 42'])
      },
      { timeout: 4000 }
    )
    await waitFor(
      () => {
        expect(
          signs.some(
            (body) => body.refresh === true && body.jobIds?.[0] === 'job-2'
          )
        ).toBe(true)
      },
      { timeout: 3000 }
    )
    await waitFor(() => {
      expect(server).toMatchObject({ sessionId: 'session-2', status: 'paused' })
    })

    // The second night: the sessions it held since then expire as well.
    ended.add('job-2')
    await waitFor(
      () => {
        expect(on('session-3')).toEqual(['seek 42', 'pause 42'])
      },
      { timeout: 5000 }
    )
    await waitFor(() => {
      expect(server).toMatchObject({
        sessionId: 'session-3',
        status: 'paused',
        position: 42
      })
    })

    expect(rendered.result.current.error).toBeNull()
    expect(signs.filter((body) => body.refresh !== true)).toHaveLength(3)
    expect(vi.mocked(video.play).mock.calls.length).toBe(plays)
    expect(state.paused).toBe(true)
  }, 15000)

  it('fails when the new session answers its controls with 200 but its next signing says it is gone', async () => {
    const { rendered, video, state, execution } = await mount()
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    state.time = 42
    await act(async () => {
      video.pause()
    })
    await waitFor(() => {
      expect(server.status).toBe('paused')
    })
    const second: Snapshot = {
      ...first,
      jobId: 'job-2',
      jobIds: ['job-2'],
      sessionId: 'session-2',
      renditionSet: 'job-2.1'
    }
    // An ended session still answers a control with 200; it accepts nothing into a generation.
    const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    const answered: string[] = []
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
      async (path: string, payload?: unknown) => {
        if (!path.includes('/session-2/')) return post(path, payload)
        answered.push((payload as PositionBody).action)
        return { data: { data: {} } }
      }
    )
    sign = (body) => {
      if (body.refresh === true) throw gone('expired')
      server = second
      return server
    }

    await waitFor(
      () => {
        expect(rendered.result.current.error).toBe(
          'Playback could not continue on a new session.'
        )
      },
      { timeout: 6000 }
    )

    expect(answered).toContain('seek')
    expect(signs.filter((body) => body.refresh !== true)).toHaveLength(2)
  }, 10000)

  it('continues at the cursor kept for recovery when its sessions expired after a media failure', async () => {
    // The signed delivery has run out, so a network failure of the media is recovered, not fatal.
    server = {
      ...first,
      url: 'https://media.baander.app/signed/master.m3u8?set=job-1.1&exp=1'
    }
    const { rendered, state } = await mount()
    state.time = 42
    const attachment = vi.mocked(attachHlsPlayback).mock
      .calls[0][0] as unknown as { onError: (failure?: 'network') => void }
    await act(async () => {
      attachment.onError('network')
    })
    expect(rendered.result.current.state).toBe('preparing')
    // The released element has lost its clock; only the kept cursor still knows the position.
    state.time = 0
    expireSessions()

    await waitFor(
      () => {
        expect(
          onNewSession().filter((control) => control.startsWith('seek'))
        ).toEqual(['seek 42'])
      },
      { timeout: 4000 }
    )

    expect(rendered.result.current.error).toBeNull()
  })

  it('names no delivery URL as its attached set when a copy replaces an original delivery', async () => {
    const original = 'https://media.baander.app/signed/original.mp4?exp=1'
    vi.mocked(negotiateMediaDelivery)
      .mockReset()
      .mockResolvedValueOnce({
        kind: 'original',
        url: original,
        jobId: null
      } as never)
      .mockResolvedValue({
        kind: 'copy',
        url: original,
        jobId: 'job-1'
      } as never)
    const containerRef = { current: container }
    mounted.push(
      renderHook(() =>
        useBaanderPlayer({
          videoId: 'video-1',
          containerRef,
          coordinated: true
        })
      )
    )

    // The original delivery's capability has run out, so the next poll negotiates again.
    await waitFor(
      () => {
        expect(vi.mocked(attachNativePlayback)).toHaveBeenCalledTimes(1)
      },
      { timeout: 3000 }
    )
    await waitFor(
      () => {
        expect(signs.length).toBeGreaterThan(0)
      },
      { timeout: 4000 }
    )

    expect(signs[0]).toMatchObject({ refresh: true, jobIds: ['job-1'] })
    expect(
      signs.every(
        (body) =>
          body.attachedSet === undefined || body.attachedSet === 'job-1.1'
      )
    ).toBe(true)
    expect(signs[0]).not.toHaveProperty('attachedSet')
  })

  it('ignores a late failure of a replaced session when the new session is prepared', async () => {
    const { rendered, video, execution } = await mount()
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    // The old session's pause is still on its way when the sessions expire.
    const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    let failLate: (error: unknown) => void = () => {}
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
      async (path: string, payload?: unknown) => {
        if (!path.includes('/session-1/')) return post(path, payload)
        return new Promise((_resolve, reject) => {
          failLate = reject
        })
      }
    )
    await act(async () => {
      video.pause()
    })
    expireSessions()
    await waitFor(
      () => {
        expect(signs.filter((body) => body.refresh !== true)).toHaveLength(2)
      },
      { timeout: 4000 }
    )

    await act(async () => {
      failLate(
        Object.assign(new Error('Not found'), {
          isAxiosError: true,
          response: { status: 404, data: {} }
        })
      )
    })
    await waitFor(
      () => {
        expect(onNewSession()).toEqual(['pause 0'])
      },
      { timeout: 3000 }
    )
    await act(async () => {
      await execution.prepare(0, false, signal())
    })

    expect(rendered.result.current.error).toBeNull()
    expect(rendered.result.current.state).not.toBe('error')
  })

  it('continues on a delivery without a session at its position and keeps no restart for later sessions', async () => {
    const original =
      'https://media.baander.app/signed/original.mp4?exp=99999999999'
    vi.mocked(negotiateMediaDelivery)
      .mockReset()
      .mockResolvedValueOnce({
        kind: 'encoded',
        url: null,
        jobId: 'job-1'
      } as never)
      .mockResolvedValue({
        kind: 'original',
        url: original,
        jobId: null
      } as never)
    const { rendered, state } = await mount()
    state.time = 42
    sign = (body) => {
      if (body.refresh === true) throw gone('expired')
      return server
    }

    await waitFor(
      () => {
        expect(vi.mocked(attachNativePlayback)).toHaveBeenCalledTimes(1)
      },
      { timeout: 4000 }
    )

    expect(
      (
        vi.mocked(attachNativePlayback).mock.calls[0][0] as unknown as {
          position: number
        }
      ).position
    ).toBe(42)
    expect(signs.filter((body) => body.refresh !== true)).toHaveLength(1)
    expect(rendered.result.current.error).toBeNull()
  })

  it.each([
    {
      reason: 'failed',
      message: 'The video could not be converted for playback.'
    },
    { reason: 'cancelled', message: 'Playback of this video was cancelled.' }
  ])(
    'shows the error and starts nothing when its sessions were $reason',
    async ({ reason, message }) => {
      const { rendered } = await mount()
      sign = (body) => {
        if (body.refresh === true) throw gone(reason)
        return server
      }

      await waitFor(
        () => {
          expect(rendered.result.current.error).toBe(message)
        },
        { timeout: 3000 }
      )

      expect(rendered.result.current.state).toBe('error')
      expect(signs.filter((body) => body.refresh !== true)).toHaveLength(1)
      expect(vi.mocked(negotiateMediaDelivery)).toHaveBeenCalledTimes(1)
    }
  )

  it('names the session limit when the first start is refused for it', async () => {
    sign = () => {
      throw limited(6)
    }
    const { rendered } = await mount()

    await waitFor(() => {
      expect(rendered.result.current.error).toBe(sessionLimitMessage)
    })
    expect(rendered.result.current.state).toBe('error')
    expect(signs).toHaveLength(1)
  })

  it('signs a start again as the same playback request when its answer did not arrive', async () => {
    let starts = 0
    sign = (body) => {
      if (body.refresh !== true && ++starts === 1) {
        throw Object.assign(new Error('timeout of 15000ms exceeded'), { isAxiosError: true, code: 'ECONNABORTED' })
      }
      return server
    }
    const { rendered } = await mount()

    await waitFor(() => expect(attachments()).toBe(1), { timeout: 3000 })
    expect(rendered.result.current.state).not.toBe('error')
    const signings = vi.mocked(AXIOS_INSTANCE.post).mock.calls.filter(([path]) => path === '/api/stream/sign')
    const startSignings = signings.filter(([, body]) => (body as SignBody).refresh !== true)
    expect(startSignings).toHaveLength(2)
    expect((startSignings[1]![1] as { requestId: string }).requestId).toBe((startSignings[0]![1] as { requestId: string }).requestId)
    // A start waits on the server for its media workers; a refresh only reads.
    expect(startSignings.map(([, , config]) => config?.timeout)).toEqual([15_000, 15_000])
    await waitFor(() => expect(signs.some((body) => body.refresh === true)).toBe(true), { timeout: 3000 })
    const refresh = vi.mocked(AXIOS_INSTANCE.post).mock.calls
      .find(([path, body]) => path === '/api/stream/sign' && (body as SignBody).refresh === true)
    expect(refresh?.[2]?.timeout).toBe(5000)
  })

  it.each([
    ['delivery negotiation', 'negotiate'],
    ['stream signing', 'sign']
  ] as const)(
    'names the session limit when %s refuses a quality change for it',
    async (_refusal, refusedBy) => {
      const { rendered } = await mount()
      if (refusedBy === 'negotiate') {
        vi.mocked(negotiateMediaDelivery).mockRejectedValueOnce(limited(6))
      } else {
        sign = (body) => {
          if (body.refresh !== true) throw limited(6)
          return server
        }
      }

      await act(async () => {
        await rendered.result.current.presentationCommands
          .setQuality('480p')
          .catch(() => {})
      })

      await waitFor(() => {
        expect(rendered.result.current.error).toBe(sessionLimitMessage)
      })
      expect(rendered.result.current.settings).toMatchObject({
        quality: 'auto',
        pendingQuality: null
      })
    }
  )

  it('fails when the new session is gone before it answered a refresh, instead of starting again', async () => {
    const { rendered } = await mount()
    const second: Snapshot = {
      ...first,
      jobId: 'job-2',
      jobIds: ['job-2'],
      sessionId: 'session-2',
      renditionSet: 'job-2.1'
    }
    sign = (body) => {
      if (body.refresh === true) throw gone('expired')
      server = second
      return server
    }

    await waitFor(
      () => {
        expect(rendered.result.current.state).toBe('error')
      },
      { timeout: 5000 }
    )

    expect(rendered.result.current.error).toBe(
      'Playback could not continue on a new session.'
    )
    expect(signs.filter((body) => body.refresh !== true)).toHaveLength(2)
  })

  it('signs an unavailable new start again for the same playback instead of restarting it again', async () => {
    const { rendered } = await mount()
    const second: Snapshot = {
      ...first,
      jobId: 'job-2',
      jobIds: ['job-2'],
      sessionId: 'session-2',
      renditionSet: 'job-2.1',
      url: 'https://media.baander.app/signed/master.m3u8?set=job-2.1'
    }
    let starts = 0
    sign = (body) => {
      if (body.refresh === true) {
        if (server.sessionId === 'session-1') throw gone('expired')
        return server
      }
      // No media worker accepted the first two attempts of the new start.
      if (++starts < 3) throw unavailable('1')
      server = second
      return server
    }

    await waitFor(() => expect(attachments()).toBe(2), { timeout: 6000 })

    expect(starts).toBe(3)
    expect(rendered.result.current.state).not.toBe('error')
    // One restart: its attempts sign the same start and negotiate no new delivery.
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(2)
  })

  it('stays playing when the metadata of a source arrives after it began to play', async () => {
    const { rendered, video, execution } = await mount()
    act(() => {
      video.dispatchEvent(new Event('loadedmetadata'))
    })
    expect(rendered.result.current.state).toBe('loaded')

    await act(async () => {
      await execution.execute('play', undefined, signal())
      video.dispatchEvent(new Event('loadedmetadata'))
    })

    expect(rendered.result.current.state).toBe('playing')
  })

  it('begins at zero with one seek when it is prepared to play at the source end', async () => {
    // The tab's transcode session still stands where the finished movie left it.
    server = {
      ...first,
      generation: 3,
      startTime: 204,
      position: 223.59,
      renditionSet: 'job-1.3'
    }
    const { execution } = await mount()

    await act(async () => {
      await execution.prepare(223.59, true, signal())
    })

    expect(seeks()).toEqual([0])
    expect(execution.observe().position).toBe(0)
  })

  it('sends no seek when a fresh session is prepared to play at the source end', async () => {
    const { execution } = await mount()

    await act(async () => {
      await execution.prepare(223.59, true, signal())
    })

    expect(seeks()).toEqual([])
  })

  it.each([
    { startPaused: false, status: 'running' },
    { startPaused: true, status: 'paused' }
  ])('starts at the named cursor and $status state without a seek or pause control', async ({ startPaused, status }) => {
    sign = (body) => {
      if (body.refresh !== true) {
        server = {
          ...server,
          ready: true,
          startTime: 126,
          position: body.position ?? 0,
          status: body.status ?? 'running',
          url: 'https://media.baander.app/signed/master.m3u8?set=job-1.1'
        }
      }
      return server
    }
    const { execution } = await mount({
      seekable: 60,
      startPosition: 137.74,
      startPaused
    })

    expect(signs[0]).toMatchObject({ position: 137.74, status })
    await waitFor(() => expect(attachments()).toBe(1))
    expect(seeks()).toEqual([])
    expect(controls.filter((control) => control.action === 'pause')).toEqual([])
    expect(
      (vi.mocked(attachHlsPlayback).mock.calls[0][0] as unknown as { position: number }).position
    ).toBeCloseTo(11.74)
    expect(execution.observe().position).toBeCloseTo(137.74)
  })

  it('starts the session at a cursor prepared before the start answers, and attaches only there', async () => {
    const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    let answerStart: (() => void) | null = null
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
      async (path: string, payload?: unknown) => {
        if (path === '/api/stream/sign' && signs.length === 0) {
          signs.push(payload as SignBody)
          await new Promise<void>((resolve) => {
            answerStart = resolve
          })
          // The workers accepted the start; nothing is published yet.
          return { data: { ...server, ready: false, url: null, startTime: null, duration: null } }
        }
        return post(path, payload)
      }
    )
    const { execution } = await mount({ seekable: 60 })
    let prepared!: Promise<void>
    act(() => {
      prepared = execution.prepare(137.74, true, signal())
    })
    expect(execution.observe().position).toBe(137.74)
    await act(async () => {
      answerStart!()
      await prepared
    })

    expect(signs[0]?.refresh).toBeUndefined()
    expect(seeks()).toEqual([137.74])
    expect(controls.filter((control) => control.action === 'pause')).toEqual([])
    expect(attachments()).toBe(1)
    expect(
      (vi.mocked(attachHlsPlayback).mock.calls[0][0] as unknown as { position: number }).position
    ).toBeCloseTo(23.74)
    expect(execution.observe().position).toBeCloseTo(137.74)
  })

  it('begins at zero when it is prepared to play at the source end before the start answers', async () => {
    const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    let answerStart: (() => void) | null = null
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
      async (path: string, payload?: unknown) => {
        if (path === '/api/stream/sign' && signs.length === 0) {
          signs.push(payload as SignBody)
          await new Promise<void>((resolve) => {
            answerStart = resolve
          })
          return { data: { ...server, ready: false, url: null, startTime: null, duration: null } }
        }
        return post(path, payload)
      }
    )
    const { rendered, execution } = await mount({ seekable: 60 })
    let prepared!: Promise<void>
    act(() => {
      prepared = execution.prepare(223.59, true, signal())
    })
    // Without a duration the player cannot know the cursor is the end: the session seeks there
    // first, and once the duration is known the Play starts again at zero.
    await act(async () => {
      answerStart!()
      await prepared
    })

    expect(seeks()).toEqual([223.59, 0])
    expect(execution.observe().position).toBe(0)
    expect(rendered.result.current.error).toBeNull()
    expect(rendered.result.current.state).not.toBe('error')
  })

  it('opens an original delivery at a cursor prepared before its delivery was decided', async () => {
    let decide!: () => void
    vi.mocked(negotiateMediaDelivery).mockReset().mockImplementation(
      () => new Promise((resolve) => {
        decide = () => resolve({
          kind: 'original',
          url: 'https://media.baander.app/signed/original.mp4?exp=99999999999',
          jobId: null
        } as never)
      })
    )
    const containerRef = { current: container }
    const rendered = renderHook(() =>
      useBaanderPlayer({ videoId: 'video-1', containerRef, coordinated: true })
    )
    mounted.push(rendered)
    await waitFor(() => expect(decide).toBeDefined())
    const prepared = rendered.result.current.execution
      .prepare(40, true, signal())
      .catch(() => {})
    await act(async () => {
      decide()
    })

    await waitFor(() => expect(vi.mocked(attachNativePlayback)).toHaveBeenCalledTimes(1))
    expect(
      (vi.mocked(attachNativePlayback).mock.calls[0][0] as unknown as { position: number }).position
    ).toBe(40)
    expect(controls).toEqual([])
    rendered.unmount()
    await prepared
  })

  it('seeks a session that answered without media at once to a prepared cursor', async () => {
    server = { ...first, ready: false, url: null as never, startTime: null as never, duration: null as never }
    // The worker publishes only the generation the seek starts.
    sign = () => server.generation > 1 ? { ...server, ready: true, duration: first.duration } : server
    const { execution } = await mount({ seekable: 60 })
    expect(attachments()).toBe(0)

    await act(async () => {
      await execution.prepare(137.74, false, signal())
    })

    expect(seeks()).toEqual([137.74])
    expect(attachments()).toBe(1)
    expect(execution.observe().position).toBeCloseTo(137.74)
  })

  it('settles a paused start at the source end without restarting it, and replays on Play', async () => {
    server = {
      ...first,
      generation: 3,
      startTime: 204,
      position: 223.59,
      status: 'paused',
      renditionSet: 'job-1.3'
    }
    // The published media ends just short of the source duration, so the native seek never completes.
    const { rendered, execution, state } = await mount({
      seekable: 19.59,
      staysSeeking: true
    })
    // The test owns the clock the restore's graces are measured with, so it waits for no real second.
    const now = Date.now.bind(Date)
    let elapsed = 0
    const clock = vi
      .spyOn(Date, 'now')
      .mockImplementation(() => now() + elapsed)
    try {
      const prepared = execution.prepare(223.59, false, signal())
      // Neither the landing before the end nor the end itself ever reports its seek done.
      await waitFor(
        () => {
          expect(state.sought.at(-1)).toBeCloseTo(18.59)
        },
        { timeout: 3000 }
      )
      elapsed = 5000
      await waitFor(
        () => {
          expect(state.sought.at(-1)).toBeCloseTo(19.59)
        },
        { timeout: 3000 }
      )
      elapsed = 10000
      await act(async () => {
        await prepared
      })

      expect(state.seeking).toBe(true)
      expect(seeks()).toEqual([])
      expect(execution.observe().position).toBe(223.59)
      await waitFor(
        () => {
          expect(rendered.result.current.state).toBe('ended')
        },
        { timeout: 3000 }
      )

      state.seeking = false
      await act(async () => {
        execution.execute('play', undefined, signal()).catch(() => {})
        await waitFor(
          () => {
            expect(seeks()).toEqual([0])
          },
          { timeout: 3000 }
        )
      })
      expect(
        controls.filter((control) => control.action === 'resume')
      ).toHaveLength(1)
    } finally {
      clock.mockRestore()
    }
  })

  it('restores a paused cursor at the source end by landing before the end and then seeking to it', async () => {
    server = {
      ...first,
      generation: 3,
      startTime: 204,
      position: 223.59,
      status: 'paused',
      renditionSet: 'job-1.3'
    }
    const { rendered, execution, state } = await mount({ seekable: 19.59 })
    const before = Date.now()

    await act(async () => {
      await execution.prepare(223.59, false, signal())
    })

    // hls.js starts loading at the landing; the end is sought only after the element stayed there.
    expect(
      (
        vi.mocked(attachHlsPlayback).mock.calls[0][0] as unknown as {
          position: number
        }
      ).position
    ).toBeCloseTo(18.59)
    expect(state.sought.map((time) => +time.toFixed(2))).toEqual([18.59, 19.59])
    expect(Date.now() - before).toBeGreaterThanOrEqual(250)
    expect(state.seeking).toBe(false)
    expect(execution.observe().position).toBe(223.59)
    expect(seeks()).toEqual([])
    await waitFor(
      () => {
        expect(rendered.result.current.state).toBe('ended')
      },
      { timeout: 3000 }
    )
  })

  it('restores a playing cursor in the last second through the landing, without playing from it', async () => {
    server = { ...first, startTime: 12, duration: 42, position: 30 }
    const { rendered, state, execution } = await mount({ seekable: 30 })
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    expect(rendered.result.current.state).toBe('playing')
    // Playback has almost reached the end when a sibling joins and the attachment is replaced.
    state.time = 29.883
    state.log.length = 0
    server = {
      ...server,
      renditionSet: 'job-1.1,job-2.1',
      url: 'https://media.baander.app/signed/master.m3u8?set=job-1.1,job-2.1'
    }

    await waitFor(
      () => {
        expect(attachments()).toBe(2)
      },
      { timeout: 3000 }
    )
    await waitFor(
      () => {
        expect(state.log.at(-1)).toBe('play')
      },
      { timeout: 3000 }
    )

    expect(
      (
        vi.mocked(attachHlsPlayback).mock.calls[1][0] as unknown as {
          position: number
        }
      ).position
    ).toBeCloseTo(29)
    expect(state.log).toEqual([29, 29.883, 'play'])
    expect(seeks()).toEqual([])
    expect(rendered.result.current.error).toBeNull()
  })

  describe('playing a party\'s item', () => {
    const PARTY = 'partyFriday0000000001'

    it('names the party in its delivery, signing, playback information and subtitle assets', async () => {
      informationReads.length = 0
      subtitleRuntime.parties.length = 0

      await mount({ party: PARTY })

      expect(vi.mocked(negotiateMediaDelivery).mock.calls[0][0]).toMatchObject({
        kind: 'video',
        id: 'video-1',
        capabilities: { party: PARTY }
      })
      expect(signs[0]).toMatchObject({ party: PARTY })
      expect(informationReads.at(-1)).toEqual(['video-1', PARTY])
      expect(subtitleRuntime.parties.at(-1)).toBe(PARTY)
    })

    it('names no party for personal playback', async () => {
      await mount()

      expect(vi.mocked(negotiateMediaDelivery).mock.calls[0][0].capabilities).not.toHaveProperty('party')
      expect(signs[0]).not.toHaveProperty('party')
    })

    it('starts with subtitles off when a guest of the party has no subtitle preference to read', async () => {
      subtitleInformation = {
        qualityChoices: [], audioTracks: [], chapters: [],
        preview: { state: 'unavailable', url: null, interval: 0, width: 0, height: 0, columns: 0, count: 0 },
        subtitleTracks: [{
          key: 's2', index: 2, codec: 'subrip', sourceKind: 'embedded',
          fontKeys: [], language: 'da', title: 'Dansk', isText: true,
          isDefault: false, isForced: false, isSdh: false
        }]
      }
      // The video is outside the member's own libraries, so the server knows no subtitle inventory.
      vi.mocked(readSubtitlePreferences).mockRejectedValue(new Error('The subtitle inventory is not available.'))

      const { rendered } = await mount({ party: PARTY })

      expect(signs[0]).toMatchObject({ party: PARTY })
      expect(rendered.result.current.error).toBeNull()
      expect(rendered.result.current.settings.subtitle).toBe('off')
    })

    it('fails its start with the party\'s refusal when no stream of the party is free', async () => {
      const message = 'No stream is free for this party. Try again when another member stops playing.'
      sign = () => {
        throw Object.assign(new Error('Request failed with status code 409'), {
          isAxiosError: true,
          response: {
            status: 409,
            data: { error: { message, code: 409, details: { reason: 'party_no_stream_free' } } }
          }
        })
      }

      const { rendered, execution } = await mount({ party: PARTY })

      await expect(execution.prepare(0, false, signal())).rejects.toMatchObject({
        name: 'PartyNoStreamError',
        message
      })
      expect(rendered.result.current.error).toBe(message)
    })

    it('joins the party in the last half second of the video through the landing, and plays on from there', async () => {
      server = {
        ...first,
        generation: 3,
        startTime: 204,
        position: 223.09,
        status: 'paused',
        renditionSet: 'job-1.3'
      }
      const { execution, state } = await mount({ seekable: 19.59, party: PARTY })

      await act(async () => {
        await execution.prepare(223.09, false, signal())
      })

      expect(execution.observe().position).toBeCloseTo(223.09)
      expect(state.seeking).toBe(false)
      await act(async () => {
        await execution.execute('play', undefined, signal())
      })
      // A join this close to the end plays the rest; it does not start the video over.
      expect(seeks()).not.toContain(0)
      expect(state.log.at(-1)).toBe('play')
      expect(state.time).toBeCloseTo(19.09)
    })
  })

  it('lets a new seek supersede a restore that has not settled', async () => {
    // jsdom offers no seekable range, so the restore to 100 seconds stays pending.
    server = {
      ...first,
      generation: 2,
      startTime: 78,
      position: 100,
      renditionSet: 'job-1.2'
    }
    const { execution } = await mount()

    await act(async () => {
      await execution.prepare(0, true, signal())
    })

    expect(seeks()).toEqual([0])
  })

  it('stays prepared when the media it seeks away from fails before the new generation is read', async () => {
    server = { ...first, position: 30 }
    const { rendered, execution, state } = await mount({ seekable: 60 })
    await waitFor(() => {
      expect(state.time).toBe(30)
    })
    // The session accepts the seek into a new generation and retires the attached one; the
    // signing that names the new generation is still on its way, and it first finds the new
    // generation still being prepared.
    const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    let answerSigning: () => void = () => {}
    let signingHeld = false
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
      async (path: string, payload?: unknown) => {
        if (
          path === '/api/stream/sign' &&
          server.generation > 1 &&
          !signingHeld
        ) {
          signingHeld = true
          await new Promise<void>((resolve) => {
            answerSigning = resolve
          })
          signs.push(payload as SignBody)
          return {
            data: { ...server, ready: false, url: null, startTime: null }
          }
        }
        return post(path, payload)
      }
    )
    const prepared = execution.prepare(40, true, signal())
    await waitFor(() => {
      expect(signingHeld).toBe(true)
    })
    expect(seeks()).toEqual([40])

    // A resource of the retired generation is gone, and hls.js reports a fatal network error.
    const retired = vi.mocked(attachHlsPlayback).mock
      .calls[0][0] as unknown as { onError: (failure?: 'network') => void }
    await act(async () => {
      retired.onError('network')
    })
    answerSigning()
    await act(async () => {
      await prepared
    })
    // The seek is confirmed once the session accepted it; the new generation attaches when ready.
    expect(attachments()).toBe(2)

    expect(rendered.result.current.error).toBeNull()
    expect(rendered.result.current.state).not.toBe('error')
    expect(execution.observe().position).toBe(40)
  })

  it('replays after completion with one seek to zero, one pause and at most one resume', async () => {
    const { rendered, video, state, execution } = await mount()
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    expect(rendered.result.current.state).toBe('playing')
    // The movie plays to its end: the element pauses there and reports that it ended.
    state.time = 223.59
    state.ended = true
    state.paused = true
    await act(async () => {
      video.dispatchEvent(new Event('pause'))
      video.dispatchEvent(new Event('ended'))
    })
    await waitFor(() => {
      expect(
        controls.filter((control) => control.action === 'pause')
      ).toHaveLength(1)
    })
    await waitFor(() => {
      expect(rendered.result.current.state).toBe('ended')
    })
    expect(seeks()).toEqual([])

    state.ended = false
    await act(async () => {
      await video.play()
    })

    await waitFor(() => {
      expect(seeks()).toEqual([0])
    })
    await waitFor(
      () => {
        expect(attachments()).toBe(2)
      },
      { timeout: 3000 }
    )
    await waitFor(() => {
      expect(state.paused).toBe(false)
    })
    expect(
      controls.filter((control) => control.action === 'pause')
    ).toHaveLength(1)
    expect(
      controls.filter((control) => control.action === 'resume').length
    ).toBeLessThanOrEqual(1)
  })

  // The movie plays to its end: the element pauses there and reports that it ended.
  const playToEnd = async (
    video: HTMLVideoElement,
    state: {
      time: number
      ended: boolean
      paused: boolean
    }
  ) => {
    state.time = 223.59
    state.ended = true
    state.paused = true
    await act(async () => {
      video.dispatchEvent(new Event('pause'))
      video.dispatchEvent(new Event('ended'))
    })
  }

  it('reports a natural end once, and again only after the movie was played to its end again', async () => {
    const { rendered, video, state, execution } = await mount()
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    expect(completed).not.toHaveBeenCalled()

    await playToEnd(video, state)
    await waitFor(() => {
      expect(rendered.result.current.state).toBe('ended')
    })
    await act(async () => {
      video.dispatchEvent(new Event('ended'))
      video.dispatchEvent(new Event('timeupdate'))
      video.dispatchEvent(new Event('pause'))
    })
    expect(completed).toHaveBeenCalledTimes(1)

    // Replayed from the start, the same movie ends a second time.
    state.ended = false
    await act(async () => {
      await video.play()
    })
    await waitFor(
      () => {
        expect(attachments()).toBe(2)
      },
      { timeout: 3000 }
    )
    await waitFor(() => {
      expect(state.paused).toBe(false)
    })
    // The replay's seek settles with the signings that follow its new attachment.
    const signed = signs.length
    await waitFor(
      () => {
        expect(signs.length).toBeGreaterThanOrEqual(signed + 2)
      },
      { timeout: 4000 }
    )
    expect(completed).toHaveBeenCalledTimes(1)
    await playToEnd(video, state)
    await waitFor(() => {
      expect(completed).toHaveBeenCalledTimes(2)
    })
  })

  it('does not report an end when its session was cancelled', async () => {
    const { rendered } = await mount()
    server = { ...server, status: 'cancelled', ready: false }

    await waitFor(
      () => {
        expect(rendered.result.current.state).toBe('ended')
      },
      { timeout: 3000 }
    )

    expect(completed).not.toHaveBeenCalled()
  })

  it('reports the source cursor for a user seek while keeping initial resume restoration silent', async () => {
    const action = vi.fn()
    const { video, state, execution } = await mount({ seekable: first.duration, onViewingAction: action })
    let restoring!: Promise<void>
    act(() => {
      restoring = execution.prepare(83, true, signal())
    })
    await waitFor(() => expect(seeks()).toContain(83))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await restoring
    })
    expect(action).not.toHaveBeenCalled()
    let seeking!: ReturnType<typeof execution.execute>
    act(() => {
      seeking = execution.execute('seek', 123, signal())
    })
    await waitFor(() => expect(seeks()).toContain(123))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await seeking
    })
    expect(state.time).not.toBe(123)
    expect(action).toHaveBeenCalledExactlyOnceWith('seek', 123, 'video-1')
  })

  it.each(['original', 'cached', 'copy', 'encoded'] as const)(
    'emits source viewing ticks, pause and end for %s delivery',
    async kind => {
      if (kind !== 'encoded') {
        vi.mocked(negotiateMediaDelivery).mockResolvedValue({
          kind,
          url: `https://media.baander.app/signed/${kind}.${kind === 'original' ? 'mp4' : 'm3u8'}`,
          sessionId: kind === 'copy' ? 'session-1' : null,
          jobId: kind === 'copy' ? 'job-1' : null,
          selection: null,
          requestId: 'client-request',
          reason: null
        })
      }
      const tick = vi.fn()
      const action = vi.fn()
      const { video, state, execution, rendered } = await mount({
        seekable: first.duration,
        onViewingTick: tick,
        onViewingAction: action
      })
      await act(async () => {
        await execution.prepare(0, true, signal())
        await execution.execute('play', undefined, signal())
      })
      state.time = 42
      await waitFor(() => expect(tick).toHaveBeenCalledWith(42, true, 'video-1'), { timeout: 2500 })
      await act(async () => {
        await execution.execute('pause', undefined, signal())
      })
      expect(action).toHaveBeenCalledWith('pause', 42, 'video-1')
      state.time = first.duration
      state.ended = true
      await act(async () => {
        video.dispatchEvent(new Event('ended'))
        video.dispatchEvent(new Event('ended'))
      })
      expect(action.mock.calls.filter(call => call[0] === 'end')).toEqual([['end', first.duration, 'video-1']])
      rendered.unmount()
      const count = action.mock.calls.length
      video.dispatchEvent(new Event('pause'))
      expect(action).toHaveBeenCalledTimes(count)
    }
  )

  it('reports the end of a delivery without a transcode session', async () => {
    vi.mocked(negotiateMediaDelivery)
      .mockReset()
      .mockResolvedValue({
        kind: 'original',
        url: 'https://media.baander.app/signed/original.mp4?exp=99999999999',
        jobId: null
      } as never)
    const containerRef = { current: container }
    mounted.push(
      renderHook(() =>
        useBaanderPlayer({
          videoId: 'video-1',
          containerRef,
          coordinated: true,
          onCompleted: completed
        })
      )
    )
    completed.mockClear()
    await waitFor(
      () => {
        expect(vi.mocked(attachNativePlayback)).toHaveBeenCalledTimes(1)
      },
      { timeout: 3000 }
    )
    const video = container.querySelector('video')!
    Object.defineProperty(video, 'readyState', { configurable: true, value: 4 })
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
    })
    Object.defineProperty(video, 'ended', { configurable: true, value: true })

    await act(async () => {
      video.dispatchEvent(new Event('ended'))
    })
    await act(async () => {
      video.dispatchEvent(new Event('ended'))
    })

    expect(completed).toHaveBeenCalledTimes(1)
  })

  it.each([
    { pause: 'reached the session', status: 'paused' },
    { pause: 'failed to reach the session', status: 'running' }
  ])(
    'leaves a finished player alone when it is asked to pause and its ending pause $pause',
    async ({ status }) => {
      const { video, state, execution } = await mount()
      await act(async () => {
        await execution.execute('play', undefined, signal())
      })
      if (status === 'running') {
        // The ending pause is answered, but the session keeps running.
        const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
        vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
          async (path: string, payload?: unknown) => {
            if (
              path === '/api/stream/sign' ||
              (payload as PositionBody).action !== 'pause'
            )
              return post(path, payload)
            controls.push({
              ...(payload as PositionBody),
              session: path.split('/')[4]
            })
            return { data: { data: {} } }
          }
        )
      }
      await playToEnd(video, state)
      await waitFor(() => {
        expect(
          controls.filter((control) => control.action === 'pause')
        ).toHaveLength(1)
      })
      await waitFor(() => {
        expect(server.status).toBe(status)
      })
      const sent = controls.length

      // The playback session's pause comes back to the player that already stands at its end.
      let observation: Awaited<ReturnType<typeof execution.execute>> | undefined
      await act(async () => {
        observation = await execution.execute('pause', undefined, signal())
      })

      expect(observation).toMatchObject({
        observedState: 'paused',
        position: 223.59
      })
      expect(controls).toHaveLength(sent)
      expect(
        controls
          .filter((control) => control.action === 'pause')
          .map((control) => control.position)
      ).toEqual([223.59])
      expect(execution.observe().position).toBe(223.59)
      expect(seeks()).toEqual([])

      // Played again, it restarts from zero as it did before: one seek to zero, no further pause.
      state.ended = false
      await act(async () => {
        await video.play()
      })
      await waitFor(() => {
        expect(seeks()).toEqual([0])
      })
      await waitFor(
        () => {
          expect(attachments()).toBe(2)
        },
        { timeout: 3000 }
      )
      await waitFor(() => {
        expect(state.paused).toBe(false)
      })
      expect(
        controls.filter((control) => control.action === 'pause')
      ).toHaveLength(1)
      expect(
        controls.filter((control) => control.action === 'resume').length
      ).toBeLessThanOrEqual(1)
    }
  )

  it('holds an encoded seek until the restored buffer has six seconds of runway', async () => {
    const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
    await act(async () => { await execution.execute('play', undefined, signal()) })
    state.buffered = [[0, 21]]
    act(() => rendered.result.current.seekTo(80))
    await waitFor(() => expect(seeks()).toContain(80))
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => { video.dispatchEvent(new Event('canplay')) })
    expect(execution.observe().position).toBe(80)
    expect(state.paused).toBe(true)
    state.buffered = [[0, 21], [22, 40]]
    await act(async () => { video.dispatchEvent(new Event('progress')) })
    expect(state.paused).toBe(true)
    state.buffered = [[0, 32]]
    await act(async () => { video.dispatchEvent(new Event('progress')) })
    await waitFor(() => expect(state.paused).toBe(false))
    expect(execution.observe().position).toBe(80)
  })

  it('keeps a paused encoded restore settled while its playback buffer fills', async () => {
    const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
    state.buffered = []
    let seek!: Promise<unknown>
    act(() => { seek = execution.execute('seek', 80, signal()) })
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await seek
    })
    expect(state.paused).toBe(true)
    expect(execution.observe().position).toBe(80)
    act(() => rendered.result.current.play())
    await waitFor(() => expect(server.status).toBe('running'))
    expect(state.paused).toBe(true)
    state.buffered = [[0, 32]]
    await act(async () => { video.dispatchEvent(new Event('progress')) })
    await waitFor(() => expect(state.paused).toBe(false))
  })

  it('bounds recovery runway by the remaining source near the movie end', async () => {
    const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
    await act(async () => { await execution.execute('play', undefined, signal()) })
    state.buffered = [[0, 25.59]]
    act(() => rendered.result.current.seekTo(221))
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => { video.dispatchEvent(new Event('canplay')) })
    await waitFor(() => expect(state.paused).toBe(false))
    expect(execution.observe().position).toBe(221)
  })

  it('discards pending recovery runway when a newer seek returns to the beginning', async () => {
    const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
    await act(async () => { await execution.execute('play', undefined, signal()) })
    state.buffered = []
    act(() => rendered.result.current.seekTo(80))
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => { video.dispatchEvent(new Event('canplay')) })
    expect(state.paused).toBe(true)
    act(() => rendered.result.current.seekTo(0))
    await waitFor(() => expect(attachments()).toBe(3))
    await act(async () => { video.dispatchEvent(new Event('canplay')) })
    await waitFor(() => expect(state.paused).toBe(false))
    expect(execution.observe().position).toBe(0)
  })

  it('applies a pause while an encoded recovery waits for its buffer', async () => {
    const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
    await act(async () => { await execution.execute('play', undefined, signal()) })
    state.buffered = []
    act(() => rendered.result.current.seekTo(80))
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => { video.dispatchEvent(new Event('canplay')) })
    await act(async () => {
      await execution.execute('pause', undefined, signal())
    })
    expect(server.status).toBe('paused')
    state.buffered = [[0, 32]]
    await act(async () => { video.dispatchEvent(new Event('progress')) })
    expect(state.paused).toBe(true)
    await act(async () => { await execution.execute('play', undefined, signal()) })
    expect(state.paused).toBe(false)
  })

  it('names a media failure that no answer explained, so the player never fails silently', async () => {
    const { rendered, video } = await mount()

    await act(async () => {
      video.dispatchEvent(new Event('error'))
    })

    expect(rendered.result.current.state).toBe('error')
    expect(rendered.result.current.error).toBe('This video could not be played.')
  })

  it('leaves a refused control to name its own failure, as the player can still recover from it', async () => {
    const { rendered, video, execution } = await mount()
    await act(async () => {
      await execution.execute('play', undefined, signal())
    })
    const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
      async (path: string, payload?: unknown) => {
        if ((payload as PositionBody | undefined)?.action === 'pause')
          throw Object.assign(new Error('Request failed with status code 409'), {
            isAxiosError: true,
            response: { status: 409, data: {} }
          })
        return post(path, payload)
      }
    )

    await act(async () => {
      video.pause()
    })

    await waitFor(() => {
      expect(rendered.result.current.state).toBe('error')
    })
    expect(rendered.result.current.error).toBeNull()
  })

  it('mounts a player for the video its failed player showed without that failure', async () => {
    const containerRef = { current: container }
    const rendered = renderHook(
      ({ videoId }) => useBaanderPlayer({ videoId, containerRef, coordinated: true }),
      { initialProps: { videoId: 'video-1' } }
    )
    mounted.push(rendered)
    await waitFor(() => {
      expect(signs.length > 0 || attachments() > 0).toBe(true)
    })
    await act(async () => {
      container.querySelector('video')!.dispatchEvent(new Event('error'))
    })
    expect(rendered.result.current.state).toBe('error')

    act(() => rendered.rerender({ videoId: '' }))
    // The unmounted player has no failure left to show while its replacement mounts.
    expect(rendered.result.current.state).toBeNull()
    expect(rendered.result.current.error).toBeNull()
    act(() => rendered.rerender({ videoId: 'video-1' }))

    expect(rendered.result.current.state).not.toBe('error')
    expect(rendered.result.current.error).toBeNull()
  })

  it('takes a play that a pause interrupts as no failure, and plays at the next Play', async () => {
    const { rendered, execution, state, video } = await mount()
    const play = video.play
    const pause = video.pause
    // A browser rejects a pending play() with an AbortError once pause() interrupts it.
    let interrupt: (() => void) | null = null
    video.play = vi.fn(() => new Promise<void>((_resolve, reject) => {
      state.paused = false
      video.dispatchEvent(new Event('play'))
      interrupt = () => reject(new DOMException('The play() request was interrupted by a call to pause().', 'AbortError'))
    }))
    video.pause = vi.fn(() => {
      interrupt?.()
      interrupt = null
      pause.call(video)
    })

    // The coordinator retires the play that the pause supersedes.
    const superseded = new AbortController()
    let playing: Promise<unknown> = Promise.resolve()
    act(() => { playing = execution.execute('play', undefined, superseded.signal).catch(() => {}) })
    await waitFor(() => expect(interrupt).not.toBeNull())
    await act(async () => { await execution.execute('pause', undefined, signal()) })
    superseded.abort()
    await act(async () => { await playing })

    expect(state.paused).toBe(true)
    expect(rendered.result.current.error).toBeNull()
    expect(rendered.result.current.state).not.toBe('error')
    video.play = play
    await act(async () => { await execution.execute('play', undefined, signal()) })
    expect(state.paused).toBe(false)
    expect(rendered.result.current.error).toBeNull()
  })

  // The element changes `paused` at once, and the browser fires the event in a later task. An
  // answer of the server can come in between.
  it.each([
    { control: 'pause', reported: 'pause', before: 'running', paused: true },
    { control: 'play', reported: 'resume', before: 'paused', paused: false }
  ] as const)('keeps a $control of the element whose event has not fired yet when the session answers', async ({ control, reported, before, paused }) => {
    const { execution, state, video } = await mount()
    await act(async () => { await execution.execute('play', undefined, signal()) })
    if (before === 'paused') await act(async () => { video.pause() })
    await waitFor(() => expect(server.status).toBe(before))
    controls.length = 0
    const answered = signs.length

    state.paused = paused
    server = { ...server, revision: server.revision + 1 }
    await waitFor(() => expect(signs.length).toBeGreaterThan(answered + 1), { timeout: 4000 })

    expect(state.paused).toBe(paused)
    expect(controls.filter(({ action }) => action !== 'progress')).toEqual([])
    await act(async () => { video.dispatchEvent(new Event(control)) })
    await waitFor(() => expect(controls.map(({ action }) => action)).toContain(reported))
    expect(state.paused).toBe(paused)
  })

  it('negotiates manual quality and retains accepted quality on admission failure', async () => {
    const { rendered } = await mount()
    vi.mocked(negotiateMediaDelivery).mockRejectedValueOnce(
      new Error('Selected quality is unavailable.')
    )
    await act(async () => {
      await expect(
        rendered.result.current.presentationCommands.setQuality('480p')
      ).rejects.toThrow('Selected quality is unavailable.')
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledWith(
      expect.objectContaining({ qualityTier: '480p' }),
      expect.any(AbortSignal),
      expect.any(Function)
    )
    expect(rendered.result.current.settings).toMatchObject({
      quality: 'auto',
      pendingQuality: null
    })
    expect(attachments()).toBe(2)
  })

  it.each(['paused', 'playing'] as const)(
    'negotiates quality at the %s source cursor and confirms only after restoration',
    async (desiredState) => {
      const { rendered, state, video } = await mount({ seekable: 223.59 })
      if (desiredState === 'playing') {
        await act(async () => {
          await rendered.result.current.execution.execute(
            'play',
            undefined,
            signal()
          )
        })
      }
      state.time = 70
      act(() => {
        rendered.result.current.presentationCommands.setSubtitle('s2')
        rendered.result.current.presentationCommands.setSubtitleOffset(800)
      })
      server = { ...first, jobId: 'quality-job', sessionId: 'quality-session' }
      vi.mocked(negotiateMediaDelivery).mockResolvedValueOnce({
        kind: 'encoded',
        jobId: 'quality-job'
      } as never)
      let change!: Promise<void>
      act(() => {
        change = rendered.result.current.presentationCommands.setQuality('480p')
      })
      expect(rendered.result.current.settings).toMatchObject({
        quality: 'auto',
        pendingQuality: '480p'
      })
      await waitFor(() => expect(seeks()).toContain(70))
      await act(async () => {
        video.dispatchEvent(new Event('canplay'))
        await change
      })
      expect(rendered.result.current.settings).toMatchObject({
        quality: '480p',
        pendingQuality: null,
        subtitle: 's2',
        subtitleOffsetMs: 800
      })
      expect(state.paused).toBe(desiredState === 'paused')
      expect(rendered.result.current.execution.observe().position).toBe(70)
      expect(signs).toContainEqual(
        expect.objectContaining({ qualityTier: '480p' })
      )
      expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
        expect.objectContaining({ qualityTier: '480p' }),
        expect.any(AbortSignal),
        expect.any(Function)
      )
    }
  )

  it('continues in Auto when a restart finds the chosen quality no longer offered', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    server = { ...first, jobId: 'quality-job', jobIds: ['quality-job'], sessionId: 'quality-session', renditionSet: 'quality-job.1' }
    vi.mocked(negotiateMediaDelivery).mockResolvedValueOnce({ kind: 'encoded', jobId: 'quality-job' } as never)
    let change!: Promise<void>
    act(() => {
      change = rendered.result.current.presentationCommands.setQuality('480p')
    })
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await change
    })
    expect(rendered.result.current.settings.quality).toBe('480p')
    const attached = attachments()

    // The 480p session expires; the restart's negotiation finds 480p no longer offered.
    const auto: Snapshot = { ...first, jobId: 'auto-job', jobIds: ['auto-job'], sessionId: 'auto-session', renditionSet: 'auto-job.1' }
    vi.mocked(negotiateMediaDelivery).mockResolvedValueOnce({ kind: 'incompatible', reason: 'requested_quality_unavailable' } as never)
    sign = (body) => {
      if (body.refresh === true && server.sessionId === 'quality-session') throw gone('expired')
      if (body.refresh !== true) server = auto
      return server
    }

    await waitFor(() => expect(attachments()).toBe(attached + 1), { timeout: 4000 })

    expect(rendered.result.current.state).not.toBe('error')
    expect(rendered.result.current.settings.quality).toBe('auto')
    expect(rendered.result.current.error).toBe(
      'The chosen quality is not available for this video, so it plays in Auto quality.'
    )
    expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
      expect.not.objectContaining({ qualityTier: expect.anything() }),
      expect.any(AbortSignal),
      expect.any(Function)
    )
  })

  it('plays Auto when delivery no longer offers the quality a change names', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    server = { ...first, jobId: 'auto-job', jobIds: ['auto-job'], sessionId: 'auto-session', renditionSet: 'auto-job.1' }
    vi.mocked(negotiateMediaDelivery)
      .mockResolvedValueOnce({ kind: 'incompatible', reason: 'requested_quality_unavailable' } as never)
      .mockResolvedValueOnce({ kind: 'encoded', jobId: 'auto-job' } as never)
    const negotiated = vi.mocked(negotiateMediaDelivery).mock.calls.length
    let change!: Promise<void>
    act(() => {
      change = rendered.result.current.presentationCommands.setQuality('1080p')
    })
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await change
    })

    expect(rendered.result.current.state).not.toBe('error')
    expect(rendered.result.current.error).toBe(
      'The chosen quality is not available for this video, so it plays in Auto quality.'
    )
    expect(rendered.result.current.settings).toMatchObject({ quality: 'auto', pendingQuality: null })
    expect(vi.mocked(negotiateMediaDelivery).mock.calls.slice(negotiated).map(([input]) => input.qualityTier))
      .toEqual(['1080p', undefined])
    expect(signs.some((body) => (body as { qualityTier?: string }).qualityTier === '1080p')).toBe(false)
  })

  it('stops retrying a start while its tab is fenced and runs one start after rearming', async () => {
    sign = (body) => {
      if (body.refresh !== true) throw unavailable('1')
      return server
    }
    const { rendered } = await mount()
    const recovery = rendered.result.current.execution.localRecovery
    const starts = () => signs.filter((body) => body.refresh !== true).length
    act(() => {
      recovery.fence()
    })
    await new Promise((resolve) => setTimeout(resolve, 1300))
    const fenced = starts()
    await new Promise((resolve) => setTimeout(resolve, 1300))
    expect(starts()).toBe(fenced)

    act(() => {
      recovery.rearmAfterRegistration()
      recovery.rearmAfterRegistration()
    })
    await new Promise((resolve) => setTimeout(resolve, 2500))

    // One start retrying once a second signs about three times in 2.5 seconds; two would sign six.
    expect(starts() - fenced).toBeGreaterThan(0)
    expect(starts() - fenced).toBeLessThanOrEqual(3)
    expect(rendered.result.current.state).not.toBe('error')
  }, 12_000)

  it('plays Auto and says so when the server refuses the quality a change names', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    sign = (body) => {
      if (body.refresh !== true && (body as { qualityTier?: string }).qualityTier === '1080p') throw qualityUnavailable('1080p')
      return server
    }
    server = { ...first, jobId: 'auto-job', jobIds: ['auto-job'], sessionId: 'auto-session', renditionSet: 'auto-job.1' }
    vi.mocked(negotiateMediaDelivery).mockResolvedValueOnce({ kind: 'encoded', jobId: 'quality-job' } as never)
    let change!: Promise<void>
    act(() => {
      change = rendered.result.current.presentationCommands.setQuality('1080p')
    })
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await change
    })

    expect(rendered.result.current.state).not.toBe('error')
    expect(rendered.result.current.error).toBe(
      'The chosen quality is not available for this video, so it plays in Auto quality.'
    )
    expect(rendered.result.current.settings).toMatchObject({ quality: 'auto', pendingQuality: null })
    const starts = signs.filter((body) => body.refresh !== true) as Array<{ qualityTier?: string }>
    expect(starts.slice(-2).map((body) => body.qualityTier)).toEqual(['1080p', undefined])
    expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
      expect.not.objectContaining({ qualityTier: expect.anything() }),
      expect.any(AbortSignal),
      expect.any(Function)
    )
  })

  it('records whether the destination plays the source quality and requests it like a tier', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    expect(rendered.result.current.settings.sourceQualityAvailable).toBe(false)
    state.time = 70
    server = { ...first, jobId: 'source-job', sessionId: 'source-session' }
    vi.mocked(negotiateMediaDelivery).mockResolvedValueOnce({
      kind: 'encoded',
      jobId: 'source-job',
      sourceQualityAvailable: true
    } as never)
    let change!: Promise<void>
    act(() => {
      change = rendered.result.current.presentationCommands.setQuality('source')
    })
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await change
    })
    expect(rendered.result.current.settings).toMatchObject({
      quality: 'source',
      pendingQuality: null,
      sourceQualityAvailable: true
    })
    expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
      expect.objectContaining({ qualityTier: 'source' }),
      expect.any(AbortSignal),
      expect.any(Function)
    )
    expect(signs).toContainEqual(expect.objectContaining({ qualityTier: 'source' }))
  })

  it.each(['audio', 'quality'] as const)(
    'merges pending %s with a newer presentation request and fences the old completion',
    async (firstSelection) => {
      const { rendered, state, video } = await mount({ seekable: 223.59 })
      state.time = 70
      let resolveAudio!: (
        value: Awaited<ReturnType<typeof negotiateMediaDelivery>>
      ) => void
      vi.mocked(negotiateMediaDelivery).mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            resolveAudio = resolve
          })
      )
      let audio!: Promise<unknown>
      act(() => {
        const commands = rendered.result.current.presentationCommands
        const change = firstSelection === 'audio'
          ? commands.setAudio(3, 600)
          : commands.setQuality('360p')
        audio = change.catch((error) => error)
      })
      await waitFor(() => expect(resolveAudio).toBeDefined())
      server = { ...first, jobId: 'merged-job', sessionId: 'merged-session' }
      let quality!: Promise<void>
      act(() => {
        const commands = rendered.result.current.presentationCommands
        quality = firstSelection === 'audio'
          ? commands.setQuality('360p')
          : commands.setAudio(3, 600)
      })
      await act(async () => {
        resolveAudio({ kind: 'encoded', jobId: 'stale-job' } as never)
        expect(await audio).toMatchObject({ name: 'AbortError' })
      })
      await waitFor(() => expect(seeks()).toContain(70))
      expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
        expect.objectContaining({
          qualityTier: '360p',
          audioStreamIndex: 3,
          audioOffsetMs: 600
        }),
        expect.any(AbortSignal),
        expect.any(Function)
      )
      await act(async () => {
        video.dispatchEvent(new Event('canplay'))
        await quality
      })
      expect(rendered.result.current.settings).toMatchObject({
        quality: '360p',
        audioStreamIndex: 3,
        audioOffsetMs: 600,
        pendingQuality: null,
        pendingAudio: null
      })
      expect(attachments()).toBe(2)
    }
  )

  it('discards a stale quality negotiation failure after a newer audio intent is confirmed', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    let reject!: (error: Error) => void
    vi.mocked(negotiateMediaDelivery).mockImplementationOnce(
      () =>
        new Promise((_resolve, fail) => {
          reject = fail
        })
    )
    let firstChange!: Promise<unknown>
    act(() => {
      firstChange = rendered.result.current.presentationCommands
        .setQuality('480p')
        .catch((error) => error)
    })
    await waitFor(() => expect(reject).toBeDefined())
    let secondChange!: Promise<void>
    act(() => {
      secondChange = rendered.result.current.presentationCommands.setAudio(3, 100)
    })
    await act(async () => {
      reject(new Error('Stale network failure.'))
      expect(await firstChange).toMatchObject({ name: 'AbortError' })
    })
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await secondChange
    })
    expect(rendered.result.current.settings).toMatchObject({
      quality: '480p',
      audioStreamIndex: 3,
      audioOffsetMs: 100,
      pendingQuality: null,
      pendingAudio: null
    })
    expect(rendered.result.current.error).toBeNull()
  })

  it('restores a paused manual-quality replacement at the source end', async () => {
    server = {
      ...first,
      startTime: 204,
      position: 223.59,
      status: 'paused'
    }
    const { rendered, execution, state, video } = await mount({ seekable: 19.59 })
    await act(async () => {
      await execution.prepare(223.59, false, signal())
    })
    server = {
      ...server,
      jobId: 'end-quality-job',
      sessionId: 'end-quality-session'
    }
    let change!: Promise<void>
    act(() => {
      change = rendered.result.current.presentationCommands.setQuality('480p')
    })
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await change
    })
    expect(rendered.result.current.settings.quality).toBe('480p')
    expect(execution.observe().position).toBe(223.59)
    expect(state.paused).toBe(true)
    expect(seeks()).toEqual([])
  })

  it('retries the same retirement before restoring the accepted presentation', async () => {
    const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    let allowRetirement!: () => void
    vi.mocked(AXIOS_INSTANCE.delete)
      .mockRejectedValueOnce(new Error('Cancellation is unavailable.'))
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            allowRetirement = () => resolve({ data: {} })
          })
      )
    await act(async () => {
      await expect(
        rendered.result.current.presentationCommands.setQuality('480p')
      ).rejects.toThrow('Cancellation is unavailable.')
    })
    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledTimes(1)
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(1)
    await waitFor(() => expect(allowRetirement).toBeDefined(), { timeout: 2000 })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(1)
    await act(async () => allowRetirement())
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await execution.ready(signal())
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(2)
    expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
      expect.not.objectContaining({ qualityTier: expect.anything() }),
      expect.any(AbortSignal),
      expect.any(Function)
    )
    expect(rendered.result.current.settings.quality).toBe('auto')
    expect(execution.observe().position).toBe(70)
    expect(state.paused).toBe(true)
  })

  it('waits for an in-flight group retirement before reporting a quiesced handoff', async () => {
    const { rendered, execution, state } = await mount({ seekable: 223.59 })
    state.time = 70
    let cancelled!: () => void
    vi.mocked(AXIOS_INSTANCE.delete).mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          cancelled = () => resolve({ data: {} })
        })
    )
    let change!: Promise<unknown>
    act(() => {
      change = rendered.result.current.presentationCommands
        .setQuality('480p')
        .catch((error) => error)
    })
    await waitFor(() => expect(cancelled).toBeDefined())
    let handoff!: Promise<Awaited<ReturnType<typeof execution.quiesce>>>
    let quiesced = false
    act(() => {
      handoff = execution.quiesce(signal()).then((observation) => {
        quiesced = true
        return observation
      })
    })
    await act(async () => {})
    expect(quiesced).toBe(false)
    await act(async () => {
      cancelled()
      expect(await change).toMatchObject({ name: 'AbortError' })
      expect(await handoff).toMatchObject({
        observedState: 'paused',
        position: 70
      })
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(1)
    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledTimes(1)
  })

  it('rejects handoff when its in-flight cancellation fails instead of admitting a successor', async () => {
    const { rendered, execution } = await mount()
    let rejectCancellation!: (error: Error) => void
    vi.mocked(AXIOS_INSTANCE.delete).mockImplementationOnce(
      () =>
        new Promise((_resolve, reject) => {
          rejectCancellation = reject
        })
    )
    let change!: Promise<unknown>
    act(() => {
      change = rendered.result.current.presentationCommands
        .setQuality('480p')
        .catch((error) => error)
    })
    await waitFor(() => expect(rejectCancellation).toBeDefined())
    const cancellationError = new Error('Cancellation outcome is unknown.')
    const handoff = execution.quiesce(signal()).catch((error) => error)
    await act(async () => {
      rejectCancellation(cancellationError)
      expect(await change).toMatchObject({ name: 'AbortError' })
      expect(await handoff).toBe(cancellationError)
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(1)
  })

  it('quiesces a pending presentation without waiting for its media readiness', async () => {
    const { rendered, execution, state } = await mount({ seekable: 223.59 })
    state.time = 70
    vi.mocked(attachHlsPlayback).mockImplementationOnce(() => () => {})
    let change!: Promise<unknown>
    act(() => {
      change = rendered.result.current.presentationCommands
        .setQuality('480p')
        .catch((error) => error)
    })
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => {
      expect(await execution.quiesce(signal())).toMatchObject({
        observedState: 'paused',
        position: 70
      })
      expect(await change).toMatchObject({ name: 'AbortError' })
    })
    expect(rendered.result.current.settings.quality).toBe('auto')
  })

  it('rejects handoff while a group cancellation outcome remains unconfirmed', async () => {
    const { rendered, execution, state } = await mount({ seekable: 223.59 })
    state.time = 70
    vi.mocked(AXIOS_INSTANCE.delete).mockRejectedValue(
      new Error('Cancellation outcome is unknown.')
    )
    await act(async () => {
      await expect(
        rendered.result.current.presentationCommands.setQuality('480p')
      ).rejects.toThrow('Cancellation outcome is unknown.')
    })
    await act(async () => {
      await expect(execution.quiesce(signal())).rejects.toThrow(
        'Cancellation outcome is unknown.'
      )
    })
    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledTimes(1)
    expect(rendered.result.current.settings.quality).toBe('auto')
  })

  it.each(['encoded', 'copy'] as const)(
    'retries a failed %s candidate cleanup before readmitting the accepted presentation',
    async (kind) => {
      const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
      state.time = 70
      server = { ...first, jobId: 'candidate-job', sessionId: 'candidate-session' }
      const identity = {
        jobId: 'candidate-job',
        requestId: 'client-request',
        selection: null,
        reason: null
      }
      vi.mocked(negotiateMediaDelivery).mockResolvedValueOnce(
        kind === 'copy'
          ? {
              ...identity,
              kind: 'copy',
              url: '/candidate/master.m3u8',
              sessionId: 'candidate-session'
            }
          : { ...identity, kind: 'encoded', url: null }
      )
      vi.mocked(attachHlsPlayback).mockImplementationOnce((options) => {
        options.onError()
        return () => {}
      })
      let allowCleanup!: () => void
      vi.mocked(AXIOS_INSTANCE.delete)
        .mockResolvedValueOnce({ data: {} })
        .mockRejectedValueOnce(new Error('Candidate cancellation is unconfirmed.'))
        .mockImplementationOnce(
          () =>
            new Promise((resolve) => {
              allowCleanup = () => resolve({ data: {} })
            })
        )
      await act(async () => {
        await expect(
          rendered.result.current.presentationCommands.setQuality('480p')
        ).rejects.toThrow('Candidate cancellation is unconfirmed.')
      })
      expect(rendered.result.current.settings).toMatchObject({
        quality: 'auto',
        pendingQuality: null,
        audioStreamIndex: null,
        audioOffsetMs: 0
      })
      await waitFor(() => expect(allowCleanup).toBeDefined(), { timeout: 2000 })
      expect(negotiateMediaDelivery).toHaveBeenCalledTimes(2)
      expect(AXIOS_INSTANCE.delete).toHaveBeenNthCalledWith(
        3,
        '/api/transcode/sessions/candidate-session',
        expect.objectContaining({ signal: expect.any(AbortSignal) })
      )
      server = { ...first, sessionId: 'recovered-session' }
      await act(async () => allowCleanup())
      await waitFor(() => expect(attachments()).toBe(3))
      await act(async () => {
        video.dispatchEvent(new Event('canplay'))
        await execution.ready(signal())
      })
      expect(negotiateMediaDelivery).toHaveBeenCalledTimes(3)
      expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
        expect.not.objectContaining({ qualityTier: expect.anything() }),
        expect.any(AbortSignal),
        expect.any(Function)
      )
      expect(rendered.result.current.settings.quality).toBe('auto')
      expect(execution.observe().position).toBe(70)
      expect(state.paused).toBe(true)
    }
  )

  it('keeps a failed candidate fenced across a newer intent whose retirement also fails', async () => {
    const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    server = { ...first, jobId: 'candidate-job', sessionId: 'candidate-session' }
    vi.mocked(attachHlsPlayback).mockImplementationOnce((options) => {
      options.onError()
      return () => {}
    })
    let allowCleanup!: () => void
    vi.mocked(AXIOS_INSTANCE.delete)
      .mockResolvedValueOnce({ data: {} })
      .mockRejectedValueOnce(new Error('Candidate cleanup is unknown.'))
      .mockRejectedValueOnce(new Error('Candidate cleanup remains unknown.'))
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            allowCleanup = () => resolve({ data: {} })
          })
      )
    await act(async () => {
      await expect(
        rendered.result.current.presentationCommands.setQuality('480p')
      ).rejects.toThrow('Candidate cleanup is unknown.')
    })
    await act(async () => {
      await expect(
        rendered.result.current.presentationCommands.setQuality('360p')
      ).rejects.toThrow('Candidate cleanup remains unknown.')
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(2)
    await waitFor(() => expect(allowCleanup).toBeDefined(), { timeout: 2000 })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(2)
    expect(AXIOS_INSTANCE.delete).toHaveBeenNthCalledWith(
      4,
      '/api/transcode/sessions/candidate-session',
      expect.objectContaining({ signal: expect.any(AbortSignal) })
    )
    server = { ...first, sessionId: 'accepted-recovery' }
    await act(async () => allowCleanup())
    await waitFor(() => expect(attachments()).toBe(3))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await execution.ready(signal())
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(3)
    expect(rendered.result.current.settings.quality).toBe('auto')
    expect(execution.observe().position).toBe(70)
  })

  it('blocks handoff while an admitted candidate cleanup remains unconfirmed', async () => {
    const { rendered, execution } = await mount({ seekable: 223.59 })
    server = { ...first, jobId: 'candidate-job', sessionId: 'candidate-session' }
    vi.mocked(attachHlsPlayback).mockImplementationOnce((options) => {
      options.onError()
      return () => {}
    })
    vi.mocked(AXIOS_INSTANCE.delete)
      .mockResolvedValueOnce({ data: {} })
      .mockRejectedValue(new Error('Candidate cancellation is unconfirmed.'))
    await act(async () => {
      await expect(
        rendered.result.current.presentationCommands.setQuality('480p')
      ).rejects.toThrow('Candidate cancellation is unconfirmed.')
    })
    await act(async () => {
      await expect(execution.quiesce(signal())).rejects.toThrow(
        'Candidate cancellation is unconfirmed.'
      )
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(2)
    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledTimes(2)
    expect(rendered.result.current.settings).toMatchObject({
      quality: 'auto',
      pendingQuality: null
    })
  })

  it.each(['audio', 'quality'] as const)(
    'reports the retained source cursor while %s replacement resets the native clock',
    async (setting) => {
      const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
      state.time = 10
      let retired!: () => void
      vi.mocked(AXIOS_INSTANCE.delete).mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            retired = () => resolve({ data: {} })
          })
      )
      let change!: Promise<void>
      act(() => {
        const commands = rendered.result.current.presentationCommands
        change = setting === 'quality'
          ? commands.setQuality('480p')
          : commands.setAudio(3, 100)
      })
      await waitFor(() => expect(retired).toBeDefined())
      state.time = 0
      expect(execution.observe()).toMatchObject({
        observedState: 'paused',
        position: 10
      })
      await act(async () => retired())
      await waitFor(() => expect(attachments()).toBe(2))
      await act(async () => {
        video.dispatchEvent(new Event('canplay'))
        await change
      })
      expect(execution.observe().position).toBe(10)
      state.time = 12
      expect(execution.observe().position).toBe(12)
    }
  )

  it.each([
    { entry: 'direct', target: 120 },
    { entry: 'execution', target: 120 },
    { entry: 'direct', target: 0 },
    { entry: 'execution', target: 0 },
  ])(
    'retains a $entry seek to $target while a quality replacement retires its session',
    async ({ entry, target }) => {
      const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
      state.time = 70
      let retired!: () => void
      vi.mocked(AXIOS_INSTANCE.delete).mockImplementationOnce(
        () => new Promise((resolve) => {
          retired = () => resolve({ data: {} })
        })
      )
      let change!: Promise<void>
      act(() => {
        change = rendered.result.current.presentationCommands.setQuality('480p')
      })
      await waitFor(() => expect(retired).toBeDefined())
      let seek: Promise<unknown> | undefined
      act(() => {
        if (entry === 'direct') rendered.result.current.seekTo(target)
        else seek = execution.execute('seek', target, signal()).catch(error => error)
      })
      await waitFor(() => expect(execution.observe().position).toBe(target))
      expect(seeks()).toEqual([])
      await act(async () => retired())
      await waitFor(() => expect(attachments()).toBe(2))
      if (target > 0) expect(seeks()).toContain(target)
      await act(async () => {
        video.dispatchEvent(new Event('canplay'))
        await change
        if (seek) expect(await seek).not.toBeInstanceOf(Error)
      })
      expect(execution.observe().position).toBe(target)
      expect(state.paused).toBe(true)
      expect(rendered.result.current.settings.quality).toBe('480p')
    }
  )

  it('retains a pause requested while the replacement signing is pending', async () => {
    const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
    await act(async () => { await execution.execute('play', undefined, signal()) })
    state.time = 70
    const send = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    let signed!: () => void
    let waiting = true
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(async (path: string, body?: unknown) => {
      if (waiting && path === '/api/stream/sign') {
        waiting = false
        return new Promise(resolve => {
          signed = () => resolve({ data: server })
        })
      }
      return send(path, body)
    })
    let change!: Promise<void>
    act(() => { change = rendered.result.current.presentationCommands.setQuality('480p') })
    await waitFor(() => expect(signed).toBeDefined())
    let paused = false
    let pause!: Promise<unknown>
    act(() => {
      pause = execution.execute('pause', undefined, signal()).then(result => {
        paused = true
        return result
      }).catch(error => error)
    })
    await waitFor(() => expect(paused).toBe(true))
    await act(async () => signed())
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await change
      expect(await pause).toMatchObject({ observedState: 'paused' })
    })
    expect(state.paused).toBe(true)
    expect(server.status).toBe('paused')
    expect(execution.observe().position).toBe(70)
  })

  it('waits for group cancellation before admitting the latest merged selection', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    let cancelled!: () => void
    vi.mocked(AXIOS_INSTANCE.delete).mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          cancelled = () => resolve({ data: {} })
        })
    )
    let firstChange!: Promise<unknown>
    act(() => {
      firstChange = rendered.result.current.presentationCommands
        .setQuality('480p')
        .catch((error) => error)
    })
    await waitFor(() => expect(cancelled).toBeDefined())
    let secondChange!: Promise<void>
    act(() => {
      secondChange = rendered.result.current.presentationCommands.setQuality('360p')
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(1)
    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledTimes(1)
    await act(async () => {
      cancelled()
      expect(await firstChange).toMatchObject({ name: 'AbortError' })
    })
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await secondChange
    })
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(2)
    expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
      expect.objectContaining({ qualityTier: '360p' }),
      expect.any(AbortSignal),
      expect.any(Function)
    )
    expect(AXIOS_INSTANCE.delete).toHaveBeenCalledTimes(1)
    expect(rendered.result.current.settings.quality).toBe('360p')
    expect(rendered.result.current.execution.observe().position).toBe(70)
  })

  it('cancels a superseded copy admission using its own session before the successor starts', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    let completeCopy!: (
      decision: Awaited<ReturnType<typeof negotiateMediaDelivery>>
    ) => void
    vi.mocked(negotiateMediaDelivery).mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          completeCopy = resolve
        })
    )
    let firstChange!: Promise<unknown>
    act(() => {
      firstChange = rendered.result.current.presentationCommands
        .setQuality('480p')
        .catch((error) => error)
    })
    await waitFor(() => expect(completeCopy).toBeDefined())
    let secondChange!: Promise<void>
    act(() => {
      secondChange = rendered.result.current.presentationCommands.setQuality('360p')
    })
    await act(async () => {
      completeCopy({
        kind: 'copy',
        url: '/copy/master.m3u8',
        jobId: 'copy-job',
        sessionId: 'superseded-copy-session',
        requestId: 'client-request',
        selection: null,
        reason: null
      })
      expect(await firstChange).toMatchObject({ name: 'AbortError' })
    })
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await secondChange
    })
    expect(AXIOS_INSTANCE.delete).toHaveBeenNthCalledWith(
      2,
      '/api/transcode/sessions/superseded-copy-session',
      expect.objectContaining({ signal: expect.any(AbortSignal) })
    )
    expect(negotiateMediaDelivery).toHaveBeenCalledTimes(3)
    expect(rendered.result.current.settings.quality).toBe('360p')
  })

  it.each(['playing', 'pause', 'play'] as const)(
    'retains %s intent through overlapping quality replacement preparation',
    async (intent) => {
      const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
      if (intent !== 'play') {
        await act(async () => {
          await execution.execute('play', undefined, signal())
        })
      }
      state.time = 70
      const send = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
      let release!: () => void
      let held = false
      vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
        async (path: string, body?: unknown) => {
          if (path === '/api/stream/sign' && !held) {
            held = true
            return new Promise((resolve) => {
              release = () => resolve({
                data: { ...server, sessionId: 'superseded-session' }
              })
            })
          }
          return send(path, body)
        }
      )
      let firstChange!: Promise<unknown>
      act(() => {
        firstChange = rendered.result.current.presentationCommands
          .setQuality('480p')
          .catch((error) => error)
      })
      await waitFor(() => expect(release).toBeDefined())
      if (intent === 'pause') act(() => rendered.result.current.pause())
      if (intent === 'play') act(() => rendered.result.current.play())
      let secondChange!: Promise<void>
      act(() => {
        secondChange = rendered.result.current.presentationCommands.setQuality('360p')
      })
      await act(async () => {
        release()
        expect(await firstChange).toMatchObject({ name: 'AbortError' })
      })
      await waitFor(() => expect(seeks()).toContain(70))
      await act(async () => {
        video.dispatchEvent(new Event('canplay'))
        await secondChange
      })
      expect(AXIOS_INSTANCE.delete).toHaveBeenLastCalledWith(
        '/api/transcode/sessions/superseded-session',
        expect.objectContaining({ signal: expect.any(AbortSignal) })
      )
      expect(state.paused).toBe(intent === 'pause')
      expect(execution.observe().position).toBe(70)
      expect(rendered.result.current.settings.quality).toBe('360p')
    }
  )

  it.each(['paused', 'playing'] as const)(
    'automatically restores the accepted presentation at its %s cursor after replacement signing fails',
    async (desiredState) => {
      const { rendered, execution, state, video } = await mount({ seekable: 223.59 })
      if (desiredState === 'playing') {
        await act(async () => {
          await execution.execute('play', undefined, signal())
        })
      }
      state.time = 70
      const initialSign = sign
      let failed = false
      sign = (body) => {
        if (!failed) {
          failed = true
          throw broken()
        }
        return initialSign(body)
      }
      await act(async () => {
        await expect(
          rendered.result.current.presentationCommands.setQuality('480p')
        ).rejects.toThrow('Video source could not be prepared.')
      })
      await waitFor(() => expect(attachments()).toBe(2))
      await act(async () => {
        video.dispatchEvent(new Event('canplay'))
        await execution.ready(signal())
      })
      expect(negotiateMediaDelivery).toHaveBeenLastCalledWith(
        expect.not.objectContaining({ qualityTier: expect.anything() }),
        expect.any(AbortSignal),
        expect.any(Function)
      )
      expect(rendered.result.current.settings).toMatchObject({
        quality: 'auto',
        pendingQuality: null,
        audioStreamIndex: null,
        audioOffsetMs: 0
      })
      expect(execution.observe().position).toBe(70)
      expect(state.paused).toBe(desiredState === 'paused')
    }
  )

  it('retains the saved cursor when a newer request supersedes automatic recovery after the native clock resets', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    const send = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    let attempts = 0
    let recover!: () => void
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(
      async (path: string, body?: unknown) => {
        if (path === '/api/stream/sign') {
          attempts++
          if (attempts === 1) throw broken()
          if (attempts === 2) {
            return new Promise((resolve) => {
              recover = () => resolve({ data: server })
            })
          }
        }
        return send(path, body)
      }
    )
    let firstChange!: Promise<unknown>
    act(() => {
      firstChange = rendered.result.current.presentationCommands
        .setQuality('480p')
        .catch((error) => error)
    })
    await waitFor(() => expect(recover).toBeDefined())
    state.time = 0
    let secondChange!: Promise<void>
    act(() => {
      secondChange = rendered.result.current.presentationCommands.setQuality('360p')
    })
    await act(async () => {
      recover()
      expect(await firstChange).toMatchObject({ name: 'AbortError' })
    })
    await waitFor(() => expect(attachments()).toBe(2))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await secondChange
    })
    expect(rendered.result.current.execution.observe().position).toBe(70)
    expect(rendered.result.current.settings.quality).toBe('360p')
  })

  it('retains a useful cursor when replacement preparation fails and a newer quality is requested', async () => {
    const { rendered, state, video } = await mount({ seekable: 223.59 })
    state.time = 70
    sign = () => {
      throw broken()
    }
    await act(async () => {
      await expect(
        rendered.result.current.presentationCommands.setQuality('480p')
      ).rejects.toThrow('Video source could not be prepared.')
    })
    expect(rendered.result.current.settings).toMatchObject({
      quality: 'auto',
      pendingQuality: null
    })
    sign = () => server
    let change!: Promise<void>
    act(() => {
      change = rendered.result.current.presentationCommands.setQuality('360p')
    })
    await waitFor(() => expect(seeks()).toContain(70))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await change
    })
    expect(rendered.result.current.settings.quality).toBe('360p')
    expect(rendered.result.current.execution.observe().position).toBe(70)
  })

  it('fences quality admission after local ownership is lost', async () => {
    let local = true
    const { rendered } = await mount({ canControlPresentation: () => local })
    let resolve!: (
      value: Awaited<ReturnType<typeof negotiateMediaDelivery>>
    ) => void
    vi.mocked(negotiateMediaDelivery).mockImplementationOnce(
      () =>
        new Promise((complete) => {
          resolve = complete
        })
    )
    let change!: Promise<unknown>
    act(() => {
      change = rendered.result.current.presentationCommands
        .setQuality('480p')
        .catch((error) => error)
    })
    await waitFor(() => expect(resolve).toBeDefined())
    local = false
    await act(async () => {
      resolve({ kind: 'encoded', jobId: 'remote-candidate' } as never)
      expect(await change).toMatchObject({ name: 'AbortError' })
    })
    expect(rendered.result.current.settings.quality).toBe('auto')
    expect(rendered.result.current.error).toBeNull()
    expect(attachments()).toBe(1)
  })

  it.each([
    { failure: 'bitmap', previous: 'off' },
    { failure: 'bitmap', previous: 's2' },
    { failure: 'renderer failure', previous: 'off' },
    { failure: 'renderer failure', previous: 's2' }
  ])('restores $previous and timing when $failure burn-in admission fails', async ({ failure, previous }) => {
    const { rendered } = await mount()
    const attached = attachments()
    const nativeTrack = {
      key: 's2', index: 2, codec: 'subrip', sourceKind: 'embedded', fontKeys: [],
      language: 'en', title: 'Previous', isText: true, isDefault: false,
      isForced: false, isSdh: false
    }
    subtitleInformation = {
      qualityChoices: [], audioTracks: [], chapters: [],
      preview: { state: 'unavailable', url: null, interval: 0, width: 0, height: 0, columns: 0, count: 0 },
      subtitleTracks: [nativeTrack, {
        ...nativeTrack, key: 's3', index: 3, title: 'Selected',
        codec: failure === 'bitmap' ? 'hdmv_pgs_subtitle' : 'ass',
        isText: failure !== 'bitmap'
      }]
    } as VideoPlaybackInformation
    await act(async () => { rendered.rerender() })
    await act(async () => {
      await rendered.result.current.selectSubtitle(previous, false, true, 700)
    })
    vi.mocked(negotiateMediaDelivery).mockRejectedValueOnce(new Error('No subtitle slot.'))
    if (failure === 'renderer failure') {
      subtitleRuntime.select.mockImplementationOnce(async () => {
        subtitleRuntime.fail?.(new Error('Canvas initialization failed.'))
      })
    }
    await act(async () => {
      await expect(rendered.result.current.selectSubtitle('s3', false, true, 1500))
        .rejects.toThrow('No subtitle slot.')
    })
    expect(rendered.result.current.settings).toMatchObject({
      subtitle: previous, subtitleOffsetMs: 700
    })
    expect(subtitleRuntime.clock).toHaveBeenLastCalledWith(expect.any(Number), 700)
    expect(attachments()).toBe(attached + 1)
    expect(signs.at(-1)).toMatchObject({ selectedSubtitleKey: null, subtitleOffsetMs: 700 })
    expect(vi.mocked(negotiateMediaDelivery).mock.calls.at(-1)?.[0]).toMatchObject({
      selectedSubtitleKey: previous === 'off' ? null : previous,
      subtitleRendererSupported: true,
      subtitleOffsetMs: 700
    })
    expect(rendered.result.current.error).toBe('No subtitle slot.')
  })

  it('aborts cold subtitle signing with the receiver command and restores its previous presentation', async () => {
    const { rendered } = await mount()
    subtitleInformation = {
      qualityChoices: [], audioTracks: [], chapters: [],
      preview: { state: 'unavailable', url: null, interval: 0, width: 0, height: 0, columns: 0, count: 0 },
      subtitleTracks: [{
        key: 's3', index: 3, codec: 'hdmv_pgs_subtitle', sourceKind: 'embedded',
        fontKeys: [], language: 'en', title: 'Bitmap', isText: false,
        isDefault: false, isForced: false, isSdh: false
      }]
    }
    await act(async () => { rendered.rerender() })
    const original = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    let coldRequests = 0
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(async (path: string, body?: unknown, options?: unknown) => {
      if (path === '/api/stream/sign' && (body as { selectedSubtitleKey?: string }).selectedSubtitleKey === 's3') {
        coldRequests++
        throw Object.assign(new Error('Preparing subtitles'), {
          isAxiosError: true,
          response: { status: 503, headers: { 'retry-after': '2' }, data: {
            error: { details: { reason: 'subtitle_preparation_pending' } }
          } }
        })
      }
      return original(path, body, options as never)
    })
    const command = new AbortController()
    let result!: Promise<unknown>
    act(() => {
      result = rendered.result.current.selectSubtitle('s3', false, false, 0, command.signal)
        .catch((error: unknown) => error)
    })
    await waitFor(() => expect(coldRequests).toBe(1))
    await act(async () => {
      command.abort()
      expect(await result).toMatchObject({ name: 'AbortError' })
    })
    expect(coldRequests).toBe(1)
    expect(rendered.result.current.settings.subtitle).toBe('off')
    expect(signs.at(-1)).toMatchObject({ selectedSubtitleKey: null })
  })

  const subtitleInformationFor = (codec: string): VideoPlaybackInformation => ({
    qualityChoices: [], audioTracks: [], chapters: [],
    preview: { state: 'unavailable', url: null, interval: 0, width: 0, height: 0, columns: 0, count: 0 },
    subtitleTracks: [{
      key: 's3', index: 3, codec, sourceKind: 'embedded', fontKeys: [],
      language: 'en', title: 'Selected', isText: codec === 'ass', isDefault: false,
      isForced: false, isSdh: false
    }]
  })

  it('retains a pending subtitle choice when an independent quality change fails', async () => {
    const { rendered, video } = await mount({ seekable: 223.59 })
    subtitleInformation = subtitleInformationFor('hdmv_pgs_subtitle')
    await act(async () => { rendered.rerender() })
    let selected!: () => void
    subtitleRuntime.select.mockImplementationOnce(() => new Promise<void>(resolve => {
      selected = resolve
    }))
    let subtitle!: Promise<void>
    act(() => {
      subtitle = rendered.result.current.selectSubtitle('s3', false, false, 700)
    })
    await waitFor(() => expect(selected).toBeDefined())
    vi.mocked(negotiateMediaDelivery).mockRejectedValueOnce(new Error('Quality unavailable.'))
    await act(async () => {
      await expect(rendered.result.current.presentationCommands.setQuality('480p'))
        .rejects.toThrow('Quality unavailable.')
    })
    await act(async () => selected())
    await waitFor(() => expect(signs.at(-1)).toMatchObject({
      selectedSubtitleKey: 's3', subtitleOffsetMs: 700,
    }))
    await act(async () => {
      video.dispatchEvent(new Event('canplay'))
      await subtitle
    })
    expect(rendered.result.current.settings).toMatchObject({
      quality: 'auto', subtitle: 's3', subtitleOffsetMs: 700,
    })
  })

  it('saves an explicit series choice after successful renderer-failure burn-in fallback', async () => {
    const { rendered } = await mount({ episodeId: 'episode-1' })
    subtitleInformation = subtitleInformationFor('ass')
    await act(async () => { rendered.rerender() })
    subtitleRuntime.select.mockImplementationOnce(async () => {
      subtitleRuntime.fail?.(new Error('Canvas failed.'))
    })
    await act(async () => { await rendered.result.current.selectSubtitle('s3', true) })
    expect(saveSeriesSubtitlePreference).toHaveBeenCalledWith(
      { videoId: 'video-1', episodeId: 'episode-1' }, 's3', 0, expect.any(AbortSignal)
    )
    expect(rendered.result.current.settings.subtitle).toBe('s3')
  })

  it('goes on into the next episode of its file, and saves a choice for the episode that plays', async () => {
    const element = { episodeId: 'episode-1' }
    const { rendered, video } = await mount(element)
    subtitleInformation = subtitleInformationFor('ass')
    const starts = signs.length

    element.episodeId = 'episode-2'
    await act(async () => { rendered.rerender() })

    expect(container.querySelector('video')).toBe(video)
    expect(signs).toHaveLength(starts)
    await act(async () => { await rendered.result.current.selectSubtitle('s3', true) })
    expect(saveSeriesSubtitlePreference).toHaveBeenCalledWith(
      { videoId: 'video-1', episodeId: 'episode-2' }, 's3', 0, expect.any(AbortSignal)
    )
  })

  it('starts a fresh preference read when the previous caller was aborted', async () => {
    const { rendered } = await mount({ episodeId: 'episode-1' })
    let rejectFirst!: (error: unknown) => void
    vi.mocked(readSubtitlePreferences)
      .mockResolvedValue({ version: 7, effectiveTrackKey: null, choice: null, source: 'source' })
      .mockImplementationOnce(() => new Promise((_resolve, reject) => { rejectFirst = reject }))
    const controller = new AbortController()
    let first!: Promise<unknown>
    act(() => {
      first = rendered.result.current.selectSubtitle('off', true, true, 0, controller.signal)
        .catch((error: unknown) => error)
    })
    await waitFor(() => expect(rejectFirst).toBeDefined())
    controller.abort()
    await act(async () => { await rendered.result.current.selectSubtitle('off', true) })
    rejectFirst(new DOMException('Preference request cancelled.', 'AbortError'))
    await act(async () => { expect(await first).toMatchObject({ name: 'AbortError' }) })
    expect(readSubtitlePreferences).toHaveBeenCalledTimes(2)
    expect(saveSeriesSubtitlePreference).toHaveBeenCalledWith(
      { videoId: 'video-1', episodeId: 'episode-1' }, null, 7, expect.any(AbortSignal)
    )
  })

  it('lets Off replace a burn-in admission while the prior replacement has no snapshot', async () => {
    const { rendered } = await mount()
    subtitleInformation = subtitleInformationFor('hdmv_pgs_subtitle')
    await act(async () => { rendered.rerender() })
    let release!: (result: Awaited<ReturnType<typeof negotiateMediaDelivery>>) => void
    vi.mocked(negotiateMediaDelivery).mockImplementationOnce(() => new Promise((resolve) => { release = resolve }))
    let first!: Promise<unknown>
    act(() => { first = rendered.result.current.selectSubtitle('s3').catch((error: unknown) => error) })
    await waitFor(() => expect(release).toBeDefined())
    let replacement!: Promise<void>
    act(() => { replacement = rendered.result.current.selectSubtitle('off') })
    await act(async () => {
      release({ kind: 'encoded', jobId: 'old-candidate' } as never)
      expect(await first).toMatchObject({ name: 'AbortError' })
      await replacement
    })
    expect(rendered.result.current.settings.subtitle).toBe('off')
    expect(vi.mocked(negotiateMediaDelivery).mock.calls.at(-1)?.[0]).toMatchObject({
      selectedSubtitleKey: null, subtitleRendererSupported: true
    })
  })

  it('does not change the rendered clock when a delayed command carries a stale source revision', async () => {
    const { rendered } = await mount()
    await act(async () => { await rendered.result.current.selectSubtitle('off', false, true, 700) })
    subtitleInformation = subtitleInformationFor('ass')
    await act(async () => { rendered.rerender() })
    subtitleRuntime.clock.mockClear()
    subtitleRuntime.select.mockRejectedValueOnce(new SubtitleRevisionError())
    await act(async () => {
      await expect(rendered.result.current.selectSubtitle('s3', false, true, 1500, undefined, 'old-revision'))
        .rejects.toBeInstanceOf(SubtitleRevisionError)
    })
    expect(rendered.result.current.settings).toMatchObject({ subtitle: 'off', subtitleOffsetMs: 700 })
    expect(subtitleRuntime.clock).not.toHaveBeenCalledWith(expect.any(Number), 1500)
  })

  it('releases native subtitle selection when inventory arrives after an original-video attachment', async () => {
    const native = await vi.importActual<typeof import('../native-playback')>('../native-playback')
    const events = new EventTarget()
    const tracks = Object.assign([] as TextTrack[], {
      addEventListener: events.addEventListener.bind(events),
      removeEventListener: vi.fn(events.removeEventListener.bind(events))
    })
    vi.mocked(attachNativePlayback).mockImplementationOnce((options) => {
      Object.defineProperty(options.video, 'textTracks', { configurable: true, value: tracks })
      return native.attachNativePlayback(options)
    })
    vi.mocked(negotiateMediaDelivery).mockResolvedValueOnce({
      kind: 'original', url: 'https://media.baander.app/original.mp4',
      selection: { transport: 'file' }, requestId: 'client-request', jobId: null
    } as never)
    const { rendered, video } = await mount()
    expect(vi.mocked(attachNativePlayback).mock.calls.at(-1)?.[0]).toMatchObject({ manageSubtitles: true })
    video.dispatchEvent(new Event('loadedmetadata'))
    subtitleInformation = subtitleInformationFor('subrip')
    await act(async () => { rendered.rerender() })
    expect(tracks.removeEventListener).toHaveBeenCalledWith('change', expect.any(Function))
    expect(tracks.removeEventListener).toHaveBeenCalledWith('addtrack', expect.any(Function))
    const selected = { kind: 'subtitles', label: 'English (s3)', language: 'en', mode: 'showing' } as TextTrack
    tracks.push(selected)
    events.dispatchEvent(new Event('addtrack'))
    events.dispatchEvent(new Event('change'))
    expect(selected.mode).toBe('showing')
    expect(rendered.result.current.settings.subtitle).toBe('off')
  })

  it('keeps the accepted source revision when a changed inventory rehydrates a selection', async () => {
    const { rendered } = await mount()
    subtitleInformation = subtitleInformationFor('ass')
    await act(async () => { rendered.rerender() })
    await act(async () => {
      await rendered.result.current.selectSubtitle('s3', false, true, 0, undefined, 'accepted-revision')
    })
    subtitleRuntime.select.mockClear()
    subtitleInformation = {
      ...subtitleInformation,
      subtitleTracks: subtitleInformation.subtitleTracks.map((track) => ({ ...track, title: 'Updated title' }))
    }
    await act(async () => { rendered.rerender() })
    expect(subtitleRuntime.select).toHaveBeenCalledWith(
      'video-1', expect.objectContaining({ key: 's3' }), undefined,
      expect.any(Array), true, expect.any(AbortSignal), 'accepted-revision'
    )
  })

  it('does not replace a pending selection on equivalent inventory or preview-only updates', async () => {
    const { rendered } = await mount()
    subtitleInformation = subtitleInformationFor('ass')
    await act(async () => { rendered.rerender() })
    subtitleRuntime.select.mockClear()
    let finish!: () => void
    subtitleRuntime.select.mockImplementationOnce(() => new Promise<void>((resolve) => { finish = resolve }))
    let selection!: Promise<void>
    act(() => {
      selection = rendered.result.current.selectSubtitle('s3', false, true, 0, undefined, 'accepted-revision')
    })
    await waitFor(() => expect(finish).toBeDefined())
    subtitleInformation = {
      ...subtitleInformation,
      subtitleTracks: subtitleInformation.subtitleTracks.map((track) => ({ ...track })),
      preview: { ...subtitleInformation.preview, state: 'ready' }
    }
    await act(async () => { rendered.rerender() })
    expect(subtitleRuntime.select).toHaveBeenCalledTimes(1)
    await act(async () => { finish(); await selection })
    expect(rendered.result.current.settings.subtitle).toBe('s3')
  })

  it('attaches the delivery it signed when a subtitle choice starts another start meanwhile', async () => {
    // The first start waits for the subtitle preferences, so a choice made meanwhile is part of it.
    let preferencesRead!: () => void
    vi.mocked(readSubtitlePreferences).mockImplementationOnce(() => new Promise((resolve) => {
      preferencesRead = () => resolve({ version: 0, effectiveTrackKey: null, choice: null, source: 'source' })
    }))
    let signed!: () => void
    let signCalls = 0
    const answer = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
    vi.mocked(AXIOS_INSTANCE.post).mockImplementation(async (path: string, payload?: unknown) => {
      if (path === '/api/stream/sign' && signCalls++ === 0) {
        await new Promise<void>((resolve) => { signed = resolve })
      }
      return answer(path, payload)
    })
    subtitleInformation = subtitleInformationFor('ass')
    const containerRef = { current: container }
    const rendered = renderHook(() =>
      useBaanderPlayer({ videoId: 'video-1', containerRef, coordinated: true })
    )
    mounted.push(rendered)
    await waitFor(() => expect(preferencesRead).toBeDefined())
    let selected!: () => void
    subtitleRuntime.select.mockImplementationOnce(() => new Promise<void>((resolve) => { selected = resolve }))
    let selection!: Promise<void>
    act(() => {
      selection = rendered.result.current.selectSubtitle('s3', false, true, 0, undefined, 'accepted-revision')
    })
    await waitFor(() => expect(selected).toBeDefined())
    await act(async () => { preferencesRead() })
    await waitFor(() => expect(signed).toBeDefined())
    // The choice settles while the first start is signing and begins a second start, which
    // clears the shared delivery until its own negotiation answers.
    let negotiated!: () => void
    vi.mocked(negotiateMediaDelivery).mockImplementationOnce(() => new Promise((resolve) => {
      negotiated = () => resolve({ kind: 'encoded', jobId: 'job-1' } as never)
    }))
    await act(async () => { selected() })
    await waitFor(() => expect(negotiated).toBeDefined())
    await act(async () => { signed() })
    await act(async () => {
      negotiated()
      await selection
    })
    expect(rendered.result.current.state).not.toBe('error')
    expect(attachments()).toBeGreaterThan(0)
  })

  it.each([
    ['loads', (settle: { resolve: () => void; reject: (error: Error) => void }) => settle.resolve(), 's3'],
    ['fails to load', (settle: { resolve: () => void; reject: (error: Error) => void }) => settle.reject(new Error('Subtitle file unavailable.')), null]
  ])('starts the stream when a subtitle chosen during the start %s after the delivery was answered', async (_outcome, finish, subtitle) => {
    let negotiated!: () => void
    vi.mocked(negotiateMediaDelivery).mockImplementationOnce(() => new Promise((resolve) => {
      negotiated = () => resolve({ kind: 'encoded', jobId: 'job-1' } as never)
    }))
    subtitleInformation = subtitleInformationFor('ass')
    const containerRef = { current: container }
    const rendered = renderHook(() =>
      useBaanderPlayer({ videoId: 'video-1', containerRef, coordinated: true })
    )
    mounted.push(rendered)
    await waitFor(() => expect(negotiated).toBeDefined())
    let settle!: { resolve: () => void; reject: (error: Error) => void }
    subtitleRuntime.select.mockImplementationOnce(() => new Promise<void>((resolve, reject) => { settle = { resolve, reject } }))
    let selection!: Promise<unknown>
    act(() => {
      selection = rendered.result.current.selectSubtitle('s3', false, true, 0, undefined, 'accepted-revision').catch((error: unknown) => error)
    })
    await waitFor(() => expect(settle).toBeDefined())
    // The choice called this start off, so its answer signs nothing.
    await act(async () => { negotiated() })
    expect(attachments()).toBe(0)
    await act(async () => {
      finish(settle)
      await selection
    })
    await waitFor(() => expect(attachments()).toBe(1))
    const starts = vi.mocked(AXIOS_INSTANCE.post).mock.calls.filter(([path]) => path === '/api/stream/sign')
    expect(starts).toHaveLength(1)
    expect(vi.mocked(negotiateMediaDelivery).mock.calls.at(-1)?.[0]).toMatchObject({ selectedSubtitleKey: subtitle })
    expect(rendered.result.current.state).not.toBe('error')
  })

  it.each([
    ['loads', true, []],
    ['fails to load', false, ['off']]
  ])('leaves a subtitle to its command when the stream starts before the file %s', async (_outcome, loads, restored) => {
    subtitleInformation = subtitleInformationFor('ass')
    let preferences!: () => void
    const read = new Promise<void>((resolve) => { preferences = resolve })
    vi.mocked(readSubtitlePreferences).mockImplementation(() => read.then(() => ({ version: 0, effectiveTrackKey: null }) as never))
    const containerRef = { current: container }
    const rendered = renderHook(() =>
      useBaanderPlayer({ videoId: 'video-1', containerRef, coordinated: true })
    )
    mounted.push(rendered)
    await waitFor(() => expect(readSubtitlePreferences).toHaveBeenCalled())
    let settle!: { resolve: () => void; reject: (error: Error) => void }
    subtitleRuntime.select.mockImplementationOnce(() => new Promise<void>((resolve, reject) => { settle = { resolve, reject } }))
    subtitleRuntime.choosing = true
    let selection!: Promise<unknown>
    act(() => {
      selection = rendered.result.current.selectSubtitle('s3', false, true, 0, undefined, 'accepted-revision').catch((error: unknown) => error)
    })
    await waitFor(() => expect(settle).toBeDefined())
    // The start reads the choice, so it is not called off and attaches while the file loads.
    await act(async () => { preferences() })
    await waitFor(() => expect(attachments()).toBe(1))
    expect(vi.mocked(negotiateMediaDelivery).mock.calls.at(-1)?.[0]).toMatchObject({ selectedSubtitleKey: 's3' })
    expect(subtitleRuntime.select).toHaveBeenCalledTimes(1)
    subtitleRuntime.choosing = false
    await act(async () => {
      if (loads) settle.resolve()
      else settle.reject(new Error('Subtitle file unavailable.'))
      await selection
    })
    expect((subtitleRuntime.select.mock.calls as unknown[][]).slice(1).map(([, track]) => (track as { key: string } | null)?.key ?? 'off')).toEqual(restored)
    expect(rendered.result.current.settings.subtitle).toBe(loads ? 's3' : 'off')
    expect(attachments()).toBe(1)
  })

  it('reports a failed audio change and restores the accepted presentation', async () => {
    const { rendered } = await mount()
    const attached = attachments()
    vi.mocked(negotiateMediaDelivery).mockRejectedValueOnce(
      new Error('Selected audio is unavailable.')
    )
    await act(async () => {
      await expect(
        rendered.result.current.presentationCommands.setAudio(3, 250)
      ).rejects.toThrow('Selected audio is unavailable.')
    })
    expect(rendered.result.current.settings).toMatchObject({
      audioStreamIndex: null,
      audioOffsetMs: 0,
      pendingAudio: null
    })
    expect(attachments()).toBe(attached + 1)
    expect(rendered.result.current.error).toBe('Selected audio is unavailable.')
  })

  it('ignores a superseded audio negotiation and preserves independent subtitle correction', async () => {
    const { rendered } = await mount()
    let resolveFirst!: (
      value: Awaited<ReturnType<typeof negotiateMediaDelivery>>
    ) => void
    vi.mocked(negotiateMediaDelivery).mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          resolveFirst = resolve
        })
    )
    let first!: Promise<unknown>
    act(() => {
      rendered.result.current.presentationCommands.setSubtitleOffset(700)
      first = rendered.result.current.presentationCommands
        .setAudio(2, 100)
        .catch((error) => error)
    })
    await waitFor(() => expect(resolveFirst).toBeDefined())
    vi.mocked(negotiateMediaDelivery).mockRejectedValueOnce(
      new Error('Second choice failed.')
    )
    await act(async () => {
      const second = rendered.result.current.presentationCommands.setAudio(3, -100)
      resolveFirst({ kind: 'encoded', jobId: 'old-candidate' } as never)
      await expect(second).rejects.toThrow('Second choice failed.')
      const error = await first
      expect(error).toMatchObject({ name: 'AbortError' })
    })
    expect(rendered.result.current.settings).toMatchObject({
      audioStreamIndex: null,
      audioOffsetMs: 0,
      pendingAudio: null,
      subtitleOffsetMs: 700
    })
    expect(attachments()).toBe(2)
  })

  it.each(['paused', 'playing'] as const)(
    'replaces audio at the %s source cursor and confirms settings only after restoration',
    async (desiredState) => {
      const { rendered, state, video } = await mount({ seekable: 223.59 })
      if (desiredState === 'playing') {
        await act(async () => {
          await rendered.result.current.execution.execute(
            'play',
            undefined,
            signal()
          )
        })
      }
      state.time = 70
      act(() =>
        rendered.result.current.presentationCommands.setSubtitleOffset(800)
      )
      server = { ...first, jobId: 'audio-job', sessionId: 'audio-session' }
      vi.mocked(negotiateMediaDelivery).mockResolvedValueOnce({
        kind: 'encoded',
        jobId: 'audio-job'
      } as never)
      let change!: Promise<void>
      act(() => {
        change = rendered.result.current.presentationCommands.setAudio(4, 500)
      })
      expect(rendered.result.current.settings.pendingAudio).toEqual({
        audioStreamIndex: 4,
        audioOffsetMs: 500
      })
      expect(rendered.result.current.settings.audioOffsetMs).toBe(0)
      await waitFor(() => expect(seeks()).toContain(70))
      await act(async () => {
        video.dispatchEvent(new Event('canplay'))
        await change
      })
      expect(rendered.result.current.settings).toMatchObject({
        audioStreamIndex: 4,
        audioOffsetMs: 500,
        pendingAudio: null,
        subtitleOffsetMs: 800
      })
      expect(state.paused).toBe(desiredState === 'paused')
      expect(rendered.result.current.execution.observe().position).toBe(70)
      expect(
        signs.some(
          (body) =>
            (body as unknown as Record<string, unknown>).audioOffsetMs === 500
        )
      ).toBe(true)
    }
  )

  describe('waiting for the picture', () => {
    const presentation = () => useVideoPresentation.getState()
    const waitingPort: PlaybackWaitingPort = {
      read: () => useVideoPresentation.getState().waiting,
      update: (transition) => useVideoPresentation.getState().updateWaiting(transition)
    }
    // While set, the session answers for a generation a seek started without its media.
    let producing = false
    const canplay = (video: HTMLVideoElement) => act(async () => {
      video.dispatchEvent(new Event('canplay'))
    })
    const recordWaiting = () => {
      const seen: Array<PlaybackWaiting | null> = []
      const unsubscribe = useVideoPresentation.subscribe((state, previous) => {
        if (state.waiting !== previous.waiting) seen.push(state.waiting)
      })
      return { seen, unsubscribe }
    }
    const pauseFor = (ms: number) => act(async () => {
      await new Promise((resolve) => setTimeout(resolve, ms))
    })

    beforeEach(() => {
      presentation().select('')
      producing = false
      sign = () => producing && server.generation > 1
        ? {
            ...server,
            ready: false,
            url: null as never,
            startTime: null as never,
            preparationStage: 'producing'
          }
        : server
    })

    it('shows a burst of skips as one wait from its first input, and plays only the last target', async () => {
      const { execution, video } = await mount({ seekable: 60, waiting: waitingPort })
      const { seen, unsubscribe } = recordWaiting()
      for (const at of [1000, 1100, 1200]) {
        presentation().beginWaiting('skip', (presentation().waiting?.target ?? 100) + 10, at)
      }

      // The session collapsed the queued seeks, so only the last one reaches the player.
      await act(async () => {
        await execution.execute('seek', 130, signal())
      })
      await canplay(video)
      unsubscribe()

      expect(seeks()).toEqual([130])
      expect(seen.at(-1)).toBeNull()
      const shown = seen.slice(0, -1)
      expect(shown.every((wait) => wait?.startedAt === 1000)).toBe(true)
      expect([...new Set(shown.map((wait) => wait?.target))]).toEqual([110, 120, 130])
      expect(execution.observe().position).toBe(130)
    })

    it('keeps the newest target when the command for an earlier skip reaches the player first', async () => {
      const { execution, video } = await mount({ seekable: 60, waiting: waitingPort })
      const { seen, unsubscribe } = recordWaiting()
      let earlier!: Promise<PlaybackObservation>
      act(() => {
        presentation().beginWaiting('skip', 100, 1000)
        earlier = execution.execute('seek', 100, signal())
        presentation().beginWaiting('skip', 110, 1100)
        presentation().beginWaiting('skip', 120, 1200)
      })
      await act(async () => {
        await earlier
      })
      await canplay(video)

      // The earlier target stands ready on screen, but the viewer asked for a later one.
      expect(execution.observe().position).toBe(100)
      expect(presentation().waiting).toMatchObject({ target: 120, startedAt: 1000, joined: false })

      await act(async () => {
        await execution.execute('seek', 120, signal())
      })
      await canplay(video)
      unsubscribe()

      expect(seeks()).toEqual([100, 120])
      const targets = seen.map((wait) => wait?.target ?? null)
      expect(targets.at(-1)).toBeNull()
      expect(targets.slice(targets.indexOf(120), -1).every((target) => target === 120)).toBe(true)
    })

    it('confirms a seek once the session accepted it, while the media for its target is still produced', async () => {
      producing = true
      const { execution } = await mount({ seekable: 60, waiting: waitingPort })
      let observation!: PlaybackObservation

      await act(async () => {
        observation = await execution.execute('seek', 150, signal())
      })

      expect(observation.position).toBe(150)
      expect(seeks()).toEqual([150])
      expect(attachments()).toBe(1)
      // No input on this tab announced the seek, so the player begins the wait itself.
      expect(presentation().waiting).toMatchObject({ cause: 'skip', target: 150, generation: 2, joined: true })
    })

    it('never shows the stage of a superseded skip for the newer target', async () => {
      producing = true
      const { execution } = await mount({ seekable: 60, waiting: waitingPort })
      await act(async () => {
        presentation().beginWaiting('skip', 150, 1000)
        await execution.execute('seek', 150, signal())
      })
      expect(presentation().waiting).toMatchObject({ target: 150, stage: 'producing' })

      act(() => presentation().beginWaiting('skip', 40, 1500))
      const polled = signs.length
      // The session still answers for the generation of the skip to 150.
      await waitFor(() => expect(signs.length).toBeGreaterThan(polled), { timeout: 3000 })
      await act(async () => {})
      expect(presentation().waiting).toMatchObject({ target: 40, stage: null, startedAt: 1000 })

      await act(async () => {
        await execution.execute('seek', 40, signal())
      })
      expect(presentation().waiting).toMatchObject({ target: 40, stage: 'producing', generation: 3 })
    })

    it('does not end a skip on an answer for the generation it leaves', async () => {
      const { execution, video } = await mount({ seekable: 60, waiting: waitingPort })
      const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
      let accept: (() => void) | undefined
      vi.mocked(AXIOS_INSTANCE.post).mockImplementation(async (path: string, payload?: unknown) => {
        if (path.includes('/position') && (payload as PositionBody).action === 'seek') {
          await new Promise<void>((resolve) => {
            accept = resolve
          })
        }
        return post(path, payload)
      })
      let seek!: Promise<PlaybackObservation>
      act(() => {
        presentation().beginWaiting('skip', 150, 1000)
        seek = execution.execute('seek', 150, signal())
      })
      await waitFor(() => expect(accept).toBeDefined())
      const polled = signs.length

      await waitFor(() => expect(signs.length).toBeGreaterThan(polled), { timeout: 3000 })
      await act(async () => {})
      expect(server).toMatchObject({ generation: 1, ready: true })
      expect(presentation().waiting).toMatchObject({ target: 150, joined: true })

      await act(async () => {
        accept!()
        await seek
      })
      await canplay(video)
      expect(presentation().waiting).toBeNull()
    })

    it('answers a pause during a skip before the target plays, and shows and reports the target paused', async () => {
      producing = true
      const onViewingAction = vi.fn()
      const { execution, state } = await mount({ seekable: 60, waiting: waitingPort, onViewingAction })
      await act(async () => {
        await execution.execute('play', undefined, signal())
      })
      await act(async () => {
        presentation().beginWaiting('skip', 150, 1000)
        await execution.execute('seek', 150, signal())
      })

      await act(async () => {
        await execution.execute('pause', undefined, signal())
      })
      expect(attachments()).toBe(1)
      expect(onViewingAction).toHaveBeenLastCalledWith('pause', 150, 'video-1')
      expect(presentation().waiting).toMatchObject({ target: 150 })
      state.log.length = 0

      producing = false
      await waitFor(() => expect(presentation().waiting).toBeNull(), { timeout: 3000 })
      expect(attachments()).toBe(2)
      expect(state.paused).toBe(true)
      expect(state.log).not.toContain('play')
      expect(execution.observe()).toMatchObject({ observedState: 'paused', position: 150 })
      // The session holds the pause at the target, as every other device sees it.
      expect(server).toMatchObject({ status: 'paused', position: 150 })
    })

    it('plays at the target of a skip when Play is asked of a paused player before the target is there', async () => {
      producing = true
      const { execution, state } = await mount({ seekable: 60, waiting: waitingPort })
      await act(async () => {
        await execution.execute('play', undefined, signal())
        await execution.execute('seek', 150, signal())
        await execution.execute('pause', undefined, signal())
      })
      producing = false
      await waitFor(() => expect(attachments()).toBe(2), { timeout: 3000 })
      await waitFor(() => expect(execution.observe()).toMatchObject({ observedState: 'paused', position: 150 }))

      producing = true
      await act(async () => { await execution.execute('seek', 200, signal()) })
      let played: Promise<unknown> | undefined
      act(() => { played = execution.execute('play', undefined, signal()) })
      await waitFor(() => expect(server).toMatchObject({ status: 'running', position: 200 }))
      producing = false

      await act(async () => { await played })
      expect(state.paused).toBe(false)
      expect(execution.observe()).toMatchObject({ observedState: 'playing', position: 200 })
    })

    it('takes a second seek during a skip, and names no stage for it until the session accepted it', async () => {
      producing = true
      const { execution } = await mount({ seekable: 60, waiting: waitingPort })
      await act(async () => {
        presentation().beginWaiting('skip', 150, 1000)
        await execution.execute('seek', 150, signal())
      })
      expect(presentation().waiting).toMatchObject({ target: 150, stage: 'producing' })
      const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
      let accept: (() => void) | undefined
      vi.mocked(AXIOS_INSTANCE.post).mockImplementation(async (path: string, payload?: unknown) => {
        if (path.includes('/position') && (payload as PositionBody).position === 200) {
          await new Promise<void>((resolve) => {
            accept = resolve
          })
        }
        return post(path, payload)
      })

      // Another device skips again; no input on this tab announced it.
      let seek!: Promise<PlaybackObservation>
      act(() => {
        seek = execution.execute('seek', 200, signal())
      })
      await waitFor(() => expect(accept).toBeDefined())
      const polled = signs.length
      // The session still answers for the generation of the skip to 150.
      await waitFor(() => expect(signs.length).toBeGreaterThan(polled), { timeout: 3000 })
      await act(async () => {})
      expect(presentation().waiting).toMatchObject({ target: 200, stage: null, startedAt: 1000, joined: true })

      await act(async () => {
        accept!()
        await seek
      })
      expect(seeks()).toEqual([150, 200])
      expect(attachments()).toBe(1)
      expect(presentation().waiting).toMatchObject({ target: 200, stage: 'producing', generation: 3 })

      producing = false
      await waitFor(() => expect(presentation().waiting).toBeNull(), { timeout: 3000 })
      expect(execution.observe().position).toBe(200)
    })

    it('ends a skip on the first frame painted at its target', async () => {
      const { execution, video } = await mount({ seekable: 60, waiting: waitingPort })
      const frames: Array<() => void> = []
      Object.defineProperty(video, 'requestVideoFrameCallback', {
        configurable: true,
        value: vi.fn((callback: () => void) => frames.push(callback))
      })
      await act(async () => {
        await execution.execute('play', undefined, signal())
      })
      const input = performance.now()
      await act(async () => {
        presentation().beginWaiting('skip', 150, input)
        await execution.execute('seek', 150, signal())
      })
      await canplay(video)

      // The target is attached and plays; its first frame is still on its way to the screen.
      expect(execution.observe()).toMatchObject({ observedState: 'playing', position: 150 })
      expect(presentation().waiting).toMatchObject({ target: 150, startedAt: input })
      expect(frames).toHaveLength(1)

      act(() => frames[0]!())
      expect(presentation().waiting).toBeNull()
    })

    it('confirms a seek in a file without a transcode session only once the element stands there', async () => {
      vi.mocked(negotiateMediaDelivery).mockResolvedValue({
        kind: 'original',
        url: 'https://media.baander.app/signed/original.mp4?exp=99999999999',
        sessionId: null,
        jobId: null,
        selection: null,
        requestId: 'client-request',
        reason: null
      } as never)
      const { execution, state, video } = await mount({ seekable: 200, staysSeeking: true, waiting: waitingPort })
      let confirmed = false
      act(() => {
        presentation().beginWaiting('skip', 40, 1000)
        execution.execute('seek', 40, signal()).then(() => {
          confirmed = true
        }).catch(() => {})
      })
      await waitFor(() => expect(state.sought).toContain(40))
      await pauseFor(200)
      expect(confirmed).toBe(false)
      expect(presentation().waiting).toMatchObject({ target: 40, joined: true })

      state.seeking = false
      await act(async () => {
        video.dispatchEvent(new Event('seeked'))
      })
      await waitFor(() => expect(confirmed).toBe(true))
      expect(presentation().waiting).toBeNull()
      expect(controls).toEqual([])
    })

    it('ends a skip to the end of the video once the video stands at its end', async () => {
      const { execution, rendered, video } = await mount({ seekable: 19.59, waiting: waitingPort })
      await act(async () => {
        await execution.execute('pause', undefined, signal())
      })
      expect(server.status).toBe('paused')

      await act(async () => {
        presentation().beginWaiting('skip', first.duration, 1000)
        await execution.execute('seek', first.duration, signal())
      })
      await canplay(video)

      await waitFor(() => expect(rendered.result.current.state).toBe('ended'), { timeout: 3000 })
      expect(presentation().waiting).toBeNull()
    })

    it('ends a skip when the session it waits on is cancelled', async () => {
      producing = true
      const { execution, rendered } = await mount({ seekable: 60, waiting: waitingPort })
      await act(async () => {
        presentation().beginWaiting('skip', 150, 1000)
        await execution.execute('seek', 150, signal())
      })
      expect(presentation().waiting).toMatchObject({ target: 150 })

      server = { ...server, status: 'cancelled' }
      await waitFor(() => expect(rendered.result.current.state).toBe('ended'), { timeout: 3000 })
      expect(presentation().waiting).toBeNull()
    })

    // A restart above zero asks the new session to start at the kept cursor once the old answer is in.
    it.each([
      { target: 150, attached: 2 },
      { target: 0, attached: 2 }
    ])('ends a skip to $target whose session expired before it accepted the seek, once the new session plays there', async ({ target, attached }) => {
      const { execution, video, state } = await mount({ seekable: 60, waiting: waitingPort })
      state.time = 70
      const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
      // The ended session answers the seek only after the player replaced it, without a generation.
      let answer: (() => void) | undefined
      vi.mocked(AXIOS_INSTANCE.post).mockImplementation(async (path: string, payload?: unknown) => {
        if (path.includes('/session-1/position') && (payload as PositionBody).action === 'seek') {
          await new Promise<void>((resolve) => {
            answer = resolve
          })
          return { data: { data: {} } }
        }
        return post(path, payload)
      })
      sign = (body) => {
        if (body.refresh === true && server.sessionId === 'session-1') throw gone('expired')
        if (body.refresh !== true)
          server = {
            ...first,
            jobId: 'job-2',
            jobIds: ['job-2'],
            sessionId: 'session-2',
            renditionSet: 'job-2.1',
            url: 'https://media.baander.app/signed/master.m3u8?set=job-2.1',
            startTime: target > 0 ? 132 : 0,
            position: target
          }
        return server
      }
      // The replaced session's player rejects the seek it never finished; the restart carries on.
      let seek!: Promise<unknown>
      act(() => {
        presentation().beginWaiting('skip', target, 1000)
        seek = execution.execute('seek', target, signal()).catch(() => undefined)
      })
      await waitFor(() => expect(answer).toBeDefined())

      await waitFor(() => expect(attachments()).toBe(2), { timeout: 6000 })
      await act(async () => {
        answer!()
        await seek
      })
      await waitFor(() => expect(attachments()).toBe(attached), { timeout: 3000 })
      await canplay(video)

      await waitFor(() => expect(presentation().waiting).toBeNull(), { timeout: 3000 })
    }, 15000)

    it('shows the frame it captured while a quality change waits, and no frame when the capture fails', async () => {
      const { rendered, video } = await mount({ seekable: 223.59, waiting: waitingPort })
      Object.defineProperties(video, {
        videoWidth: { configurable: true, value: 1920 },
        videoHeight: { configurable: true, value: 1080 },
        clientWidth: { configurable: true, value: 960 },
        clientHeight: { configurable: true, value: 540 }
      })
      const drawImage = vi.fn()
      const context = vi.spyOn(HTMLCanvasElement.prototype, 'getContext')
        .mockReturnValue({ drawImage } as unknown as CanvasRenderingContext2D)
      const encode = vi.spyOn(HTMLCanvasElement.prototype, 'toBlob')
        .mockImplementation((callback) => callback(new Blob(['frame'], { type: 'image/jpeg' })))
      const publish = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:https://baander.app/frame')
      const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
      const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
      // The replacement's start is held, so the change keeps waiting.
      let admit: (() => void) | undefined
      vi.mocked(AXIOS_INSTANCE.post).mockImplementation(async (path: string, payload?: unknown) => {
        if (path === '/api/stream/sign' && (payload as SignBody).refresh !== true) {
          await new Promise<void>((resolve) => {
            admit = resolve
          })
        }
        return post(path, payload)
      })
      try {
        let change!: Promise<void>
        act(() => {
          change = rendered.result.current.presentationCommands.setQuality('480p')
        })
        await waitFor(() => expect(admit).toBeDefined())
        expect(presentation().waiting).toMatchObject({
          cause: 'change',
          change: 'quality',
          picture: 'blob:https://baander.app/frame'
        })
        expect(drawImage).toHaveBeenCalledWith(video, 0, 0, 960, 540)
        await act(async () => {
          admit!()
          await change
        })
        expect(presentation().waiting).toBeNull()
        expect(revoke).toHaveBeenCalledExactlyOnceWith('blob:https://baander.app/frame')

        admit = undefined
        drawImage.mockImplementation(() => {
          throw new DOMException('The video is not same-origin.', 'SecurityError')
        })
        act(() => {
          change = rendered.result.current.presentationCommands.setQuality('720p')
        })
        await waitFor(() => expect(admit).toBeDefined())
        expect(presentation().waiting).toMatchObject({ cause: 'change', picture: null })
        await act(async () => {
          admit!()
          await change
        })
        expect(presentation().waiting).toBeNull()
      } finally {
        context.mockRestore()
        encode.mockRestore()
        publish.mockRestore()
        revoke.mockRestore()
      }
    })

    it('releases a captured frame that finishes encoding after its change has ended', async () => {
      const { rendered, video } = await mount({ seekable: 223.59, waiting: waitingPort })
      Object.defineProperties(video, {
        videoWidth: { configurable: true, value: 1920 },
        videoHeight: { configurable: true, value: 1080 },
        clientWidth: { configurable: true, value: 960 },
        clientHeight: { configurable: true, value: 540 }
      })
      const context = vi.spyOn(HTMLCanvasElement.prototype, 'getContext')
        .mockReturnValue({ drawImage: vi.fn() } as unknown as CanvasRenderingContext2D)
      let encoded: BlobCallback | undefined
      const encode = vi.spyOn(HTMLCanvasElement.prototype, 'toBlob')
        .mockImplementation((callback) => {
          encoded = callback
        })
      const publish = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:https://baander.app/late-frame')
      const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
      try {
        await act(async () => {
          await rendered.result.current.presentationCommands.setQuality('480p')
        })
        expect(presentation().waiting).toBeNull()
        expect(encoded).toBeDefined()

        act(() => {
          encoded!(new Blob(['frame'], { type: 'image/jpeg' }))
        })

        expect(presentation().waiting).toBeNull()
        expect(revoke).toHaveBeenCalledExactlyOnceWith('blob:https://baander.app/late-frame')
      } finally {
        context.mockRestore()
        encode.mockRestore()
        publish.mockRestore()
        revoke.mockRestore()
      }
    })

    it('shows a quality change at its position on the input, and ends that wait when the presentation is lost before the change runs', async () => {
      let controls = true
      const { rendered, state } = await mount({
        seekable: 223.59,
        waiting: waitingPort,
        canControlPresentation: () => controls
      })
      state.time = 70
      let change!: Promise<void>
      let atInput: PlaybackWaiting | null = null
      act(() => {
        change = rendered.result.current.presentationCommands.setQuality('480p')
        atInput = presentation().waiting
        controls = false
      })

      expect(atInput).toMatchObject({ cause: 'change', change: 'quality', target: 70, generation: null })
      await act(async () => {
        await expect(change).rejects.toMatchObject({ name: 'AbortError' })
      })
      expect(presentation().waiting).toBeNull()
    })

    it('ends the wait of a presentation change that fails', async () => {
      const { rendered } = await mount({ seekable: 223.59, waiting: waitingPort })
      vi.mocked(negotiateMediaDelivery).mockRejectedValueOnce(new Error('The quality could not be negotiated.'))
      const { seen, unsubscribe } = recordWaiting()

      await act(async () => {
        await rendered.result.current.presentationCommands.setQuality('480p').catch(() => {})
      })
      unsubscribe()

      expect(seen[0]).toMatchObject({ cause: 'change', change: 'quality' })
      expect(rendered.result.current.error).toBe('The quality could not be negotiated.')
      expect(presentation().waiting).toBeNull()
    })

    it('names an audio change as one while it waits', async () => {
      const { rendered } = await mount({ seekable: 223.59, waiting: waitingPort })
      vi.mocked(negotiateMediaDelivery).mockRejectedValueOnce(new Error('The audio could not be negotiated.'))
      const { seen, unsubscribe } = recordWaiting()

      await act(async () => {
        await rendered.result.current.presentationCommands.setAudio(3, 0).catch(() => {})
      })
      unsubscribe()

      expect(seen[0]).toMatchObject({ cause: 'change', change: 'audio' })
    })

    it('holds the slot stage of a start that waits for a free video slot, and keeps its start time across the retry', async () => {
      const post = vi.mocked(AXIOS_INSTANCE.post).getMockImplementation()!
      let answerFirst: (() => void) | undefined
      let starts = 0
      vi.mocked(AXIOS_INSTANCE.post).mockImplementation(async (path: string, payload?: unknown) => {
        if (path === '/api/stream/sign' && (payload as SignBody).refresh !== true && ++starts === 1) {
          signs.push(payload as SignBody)
          await new Promise<void>((resolve) => {
            answerFirst = resolve
          })
          throw busy('awaiting_video_slot')
        }
        return post(path, payload)
      })
      // Play on the detail page shows the start before its request leaves.
      presentation().beginWaiting('start', null, 1000)
      const { execution } = await mount({ waiting: waitingPort })
      let prepared!: Promise<void>
      act(() => {
        prepared = execution.prepare(0, false, signal())
      })

      await act(async () => {
        answerFirst!()
      })
      await waitFor(() => expect(presentation().waiting).toMatchObject({
        cause: 'start',
        stage: 'awaiting_video_slot',
        startedAt: 1000
      }))

      await act(async () => {
        await prepared
      })
      expect(starts).toBe(2)
      expect(presentation().waiting).toBeNull()
    })

    it('begins no second wait when the start of a prepared player finds its picture on screen', async () => {
      presentation().beginWaiting('start', null, 1000)
      const { execution, video } = await mount({ seekable: 60, waiting: waitingPort })
      await act(async () => {
        await execution.prepare(0, true, signal())
      })
      await canplay(video)
      expect(presentation().waiting).toBeNull()

      const { seen, unsubscribe } = recordWaiting()
      await act(async () => {
        await execution.prepare(0, true, signal())
        await execution.execute('play', undefined, signal())
      })
      expect(seen).toEqual([])

      await act(async () => {
        await execution.prepare(30, true, signal())
      })
      unsubscribe()
      expect(seen[0]).toMatchObject({ cause: 'start', target: 30 })
    })

    it('shows a stall only outside another wait, once it lasts half a second short of the recovery runway', async () => {
      const { execution, video, state } = await mount({ seekable: 60, waiting: waitingPort })
      await act(async () => {
        await execution.execute('play', undefined, signal())
      })
      // The element waits on its own source swap during a skip: that is the skip's wait.
      act(() => {
        presentation().beginWaiting('skip', 150, 1000)
        video.dispatchEvent(new Event('waiting'))
      })
      await pauseFor(600)
      expect(presentation().waiting).toMatchObject({ cause: 'skip' })
      await act(async () => {
        await execution.execute('seek', 150, signal())
      })
      await canplay(video)
      expect(presentation().waiting).toBeNull()

      // Playback runs dry with a second of media buffered ahead of the playhead.
      state.buffered = [[0, state.time + 1]]
      act(() => {
        video.dispatchEvent(new Event('waiting'))
      })
      await pauseFor(300)
      expect(presentation().waiting).toBeNull()
      await waitFor(() => expect(presentation().waiting).toMatchObject({ cause: 'stall' }), { timeout: 1000 })

      act(() => {
        video.dispatchEvent(new Event('playing'))
      })
      expect(presentation().waiting).toBeNull()

      // A stall also ends when the frame moves on, or when the viewer pauses.
      for (const recover of [
        () => {
          state.time += 0.1
          video.dispatchEvent(new Event('timeupdate'))
        },
        () => video.dispatchEvent(new Event('pause'))
      ]) {
        act(() => {
          video.dispatchEvent(new Event('waiting'))
        })
        await waitFor(() => expect(presentation().waiting).toMatchObject({ cause: 'stall' }), { timeout: 1000 })
        act(recover)
        expect(presentation().waiting).toBeNull()
      }
    })

    it('ends the wait it holds when it goes away, and leaves the wait a Play began for the next video', async () => {
      producing = true
      const held = await mount({ seekable: 60, waiting: waitingPort })
      await act(async () => {
        await held.execution.execute('seek', 150, signal())
      })
      expect(presentation().waiting).toMatchObject({ target: 150 })
      act(() => held.rendered.unmount())
      expect(presentation().waiting).toBeNull()

      server = { ...first }
      const next = await mount({ seekable: 60, waiting: waitingPort })
      await act(async () => {
        await next.execution.execute('seek', 150, signal())
      })
      act(() => presentation().beginWaiting('start', null, 5000))
      const play = presentation().waiting
      act(() => next.rendered.unmount())
      expect(presentation().waiting).toBe(play)
    })
  })
})
