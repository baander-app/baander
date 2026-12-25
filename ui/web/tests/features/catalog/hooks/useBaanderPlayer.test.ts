import { createElement, StrictMode } from 'react'
import { AxiosError, CanceledError } from 'axios'
import { act, renderHook, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useBaanderPlayer } from '@/features/catalog/hooks/useBaanderPlayer'
import { PLAYBACK_START_TIMEOUT_MS } from '@/features/player/services/playback-start'
import type { SubtitlePreference } from '@/features/catalog/hooks/hls-playback'

interface TestAttachment {
  onError: (failure?: 'network') => void
  onReady: () => void
  position: number
  dispose: ReturnType<typeof vi.fn>
  getSubtitlePreference: () => SubtitlePreference | undefined
  onSubtitlePreferenceChange: (preference: SubtitlePreference) => void
}

type MockAttachmentOptions = Omit<TestAttachment, 'dispose'> & {
  video: HTMLVideoElement
  url: string
}

const { post, attachments, loader, clientIdentity, negotiate, detect } =
  vi.hoisted(() => ({
    post: vi.fn(),
    clientIdentity: vi.fn(),
    negotiate: vi.fn(),
    detect: vi.fn(),
    loader: { ready: true },
    attachments: [] as TestAttachment[]
  }))
vi.mock('@/features/catalog/hooks/use-video-playback-information', () => ({
  useVideoPlaybackInformation: () => ({ data: undefined })
}))
vi.mock('@/features/player/services/media-delivery', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/features/player/services/media-delivery')>()
  return {
    detectDestinationCapabilities: detect,
    negotiateMediaDelivery: negotiate,
    MediaCompatibilityError: class extends Error {
      constructor(readonly reason: string) {
        super(reason)
      }
    },
    transcodeSessionLimitError: actual.transcodeSessionLimitError,
    partyNoStreamError: actual.partyNoStreamError
  }
})
vi.mock('@/features/session/services/playback-session-coordinator', () => ({
  getPlaybackClientRequestId: clientIdentity
}))
vi.mock('@/features/catalog/hooks/hls-playback', () => ({
  attachHlsPlayback: ({
    video,
    url,
    position,
    onReady,
    onError,
    getSubtitlePreference,
    onSubtitlePreferenceChange
  }: MockAttachmentOptions) => {
    const dispose = vi.fn()
    attachments.push({
      onError,
      onReady,
      position,
      dispose,
      getSubtitlePreference,
      onSubtitlePreferenceChange
    })
    video.src = url
    if (loader.ready) onReady()
    return dispose
  }
}))
vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { post, delete: vi.fn(async () => ({ data: {} })) }
}))

describe('useBaanderPlayer authorization', () => {
  beforeEach(() => {
    post.mockReset()
    detect.mockReset().mockResolvedValue({ containers: ['mp4'] })
    negotiate
      .mockReset()
      .mockResolvedValue({
        kind: 'encoded',
        url: null,
        selection: null,
        jobId: null,
        requestId: null
      })
    clientIdentity
      .mockReset()
      .mockResolvedValue('f8bf4989-7537-46ac-9fb6-910ea8e1d465')
    attachments.length = 0
    loader.ready = true
    const trackEvents = new EventTarget()
    const tracks = Object.assign([], {
      addEventListener: trackEvents.addEventListener.bind(trackEvents),
      removeEventListener: trackEvents.removeEventListener.bind(trackEvents)
    })
    vi.spyOn(HTMLMediaElement.prototype, 'textTracks', 'get').mockReturnValue(
      tracks as unknown as TextTrackList
    )
    vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => {})
    vi.spyOn(HTMLMediaElement.prototype, 'pause').mockImplementation(() => {})
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue()
    vi.spyOn(HTMLMediaElement.prototype, 'duration', 'get').mockReturnValue(
      1200
    )
    vi.spyOn(HTMLMediaElement.prototype, 'readyState', 'get').mockReturnValue(
      HTMLMediaElement.HAVE_METADATA
    )
    const availableMedia = {
      length: 1,
      start: () => 0,
      end: () => 1200
    }
    // The mocked attachments in this suite have their segments ready to play.
    vi.spyOn(HTMLMediaElement.prototype, 'seekable', 'get').mockReturnValue(availableMedia)
    vi.spyOn(HTMLMediaElement.prototype, 'buffered', 'get').mockReturnValue(availableMedia)
    window.__BAANDER_API_URL__ = 'https://media.baander.app'
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
  })

  it('attaches original files natively and seeks without producer controls', async () => {
    negotiate.mockResolvedValue({
      kind: 'original',
      url: '/original.mp4',
      selection: { transport: 'file' }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    expect(video.src).toBe('https://media.baander.app/original.mp4')
    act(() => video.dispatchEvent(new Event('loadedmetadata')))
    act(() => result.current.seekTo(90))
    expect(video.currentTime).toBe(90)
    expect(result.current.duration).toBe(1200)
    expect(attachments).toHaveLength(0)
    expect(post).not.toHaveBeenCalled()
    expect(negotiate).toHaveBeenCalledWith(
      expect.objectContaining({
        requestId: 'f8bf4989-7537-46ac-9fb6-910ea8e1d465'
      }),
      expect.any(AbortSignal),
      expect.any(Function)
    )
  })

  it.each(['original', 'copy', 'encoded'] as const)(
    'renegotiates quality from %s without browser rendition controls and returns to Auto',
    async (kind) => {
      post.mockResolvedValue({
        data: {
          url: '/manifest',
          jobId: 'job',
          jobIds: ['job'],
          sessionId: 'session',
          generation: 1,
          revision: 1,
          renditionSet: 'job.1',
          ready: true,
          position: 0,
          startTime: 0,
          duration: 1200,
          status: 'paused'
        }
      })
      negotiate.mockResolvedValueOnce({
        kind,
        url: kind === 'original' ? '/original.mp4' : null,
        jobId: 'job',
        selection: { transport: kind === 'original' ? 'file' : 'hls' }
      })
      const containerRef = { current: document.createElement('div') }
      const { result, rerender, unmount } = renderHook(
        ({ videoId }) => useBaanderPlayer({ videoId, containerRef }),
        { initialProps: { videoId: 'first-video' } }
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      act(() => video.dispatchEvent(new Event('loadedmetadata')))
      act(() => {
        result.current.seekTo(90)
        result.current.presentationCommands.setSubtitle('s3')
        result.current.presentationCommands.setSubtitleOffset(400)
      })
      negotiate.mockResolvedValue({
        kind: 'cached',
        url: '/manual/master.m3u8',
        selection: { transport: 'hls' }
      })
      let change!: Promise<void>
      act(() => {
        change = result.current.presentationCommands.setQuality('480p')
      })
      await act(async () => {})
      act(() => video.dispatchEvent(new Event('loadedmetadata')))
      await act(async () => change)
      expect(negotiate).toHaveBeenLastCalledWith(
        expect.objectContaining({ qualityTier: '480p' }),
        expect.any(AbortSignal),
        expect.any(Function)
      )
      expect(result.current.settings).toMatchObject({
        quality: '480p',
        pendingQuality: null,
        subtitle: 's3',
        subtitleOffsetMs: 400
      })
      expect(result.current.execution.observe().position).toBe(90)
      expect(video.play).not.toHaveBeenCalled()
      act(() => {
        change = result.current.presentationCommands.setQuality('auto')
      })
      await act(async () => {})
      act(() => video.dispatchEvent(new Event('loadedmetadata')))
      await act(async () => change)
      expect(negotiate.mock.lastCall![0]).not.toHaveProperty('qualityTier')
      expect(result.current.settings.quality).toBe('auto')
      rerender({ videoId: 'second-video' })
      await act(async () => {})
      expect(result.current.settings).toMatchObject({
        quality: 'auto',
        pendingQuality: null,
        audioStreamIndex: null,
        audioOffsetMs: 0,
        subtitleOffsetMs: 0
      })
      unmount()
    }
  )

  it('carries accepted manual quality through native seeking and signed delivery renewal', async () => {
    vi.useFakeTimers()
    const expiry = Math.floor(Date.now() / 1000) + 4
    negotiate.mockResolvedValueOnce({
      kind: 'original',
      url: '/original.mp4',
      selection: { transport: 'file' }
    })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    act(() => video.dispatchEvent(new Event('loadedmetadata')))
    act(() => result.current.seekTo(90))
    negotiate
      .mockResolvedValueOnce({
        kind: 'cached',
        url: `/manual/master.m3u8?exp=${expiry}`,
        selection: { transport: 'hls' }
      })
      .mockResolvedValue({
        kind: 'cached',
        url: `/manual/master.m3u8?exp=${expiry + 120}`,
        selection: { transport: 'hls' }
      })
    let change!: Promise<void>
    act(() => {
      change = result.current.presentationCommands.setQuality('480p')
    })
    await act(async () => {})
    act(() => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => {
      await vi.advanceTimersByTimeAsync(40)
      await change
    })
    act(() => result.current.seekTo(120))
    await act(async () => vi.advanceTimersByTimeAsync(5000))
    act(() => video.dispatchEvent(new Event('loadedmetadata')))
    expect(
      negotiate.mock.calls.slice(1).map(([input]) => input.qualityTier)
    ).toEqual(['480p', '480p'])
    expect(result.current.settings.quality).toBe('480p')
    expect(result.current.execution.observe().position).toBe(120)
    expect(post).not.toHaveBeenCalled()
    unmount()
  })

  it('plays cached immutable HLS without producer controls', async () => {
    negotiate.mockResolvedValue({
      kind: 'cached',
      url: '/cached/master.m3u8',
      selection: { transport: 'hls' }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    let paused = true
    Object.defineProperty(video, 'paused', { get: () => paused })
    vi.mocked(video.pause).mockImplementation(() => {
      paused = true
    })
    vi.mocked(video.play).mockImplementation(async () => {
      paused = false
      video.dispatchEvent(new Event('play'))
    })
    act(() => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => {
      await result.current.execution.execute(
        'play',
        undefined,
        new AbortController().signal
      )
    })
    act(() => video.dispatchEvent(new Event('canplay')))
    expect(paused).toBe(false)
    await act(async () => {
      await result.current.execution.execute(
        'seek',
        90,
        new AbortController().signal
      )
    })
    expect(result.current.execution.observe().position).toBe(90)
    expect(attachments).toHaveLength(1)
    expect(post).not.toHaveBeenCalled()
  })

  it('renews cached delivery with the same identity and preserves a natively paused cursor', async () => {
    vi.useFakeTimers()
    const expiry = Math.floor(Date.now() / 1000) + 4
    negotiate
      .mockResolvedValueOnce({
        kind: 'cached',
        url: `/cached/master.m3u8?exp=${expiry}`,
        selection: { transport: 'hls' }
      })
      .mockResolvedValue({
        kind: 'cached',
        url: `/cached/master.m3u8?exp=${expiry + 120}`,
        selection: { transport: 'hls' }
      })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    act(() => video.dispatchEvent(new Event('loadedmetadata')))
    act(() => result.current.seekTo(90))
    act(() => {
      video.dispatchEvent(new Event('play'))
      video.dispatchEvent(new Event('pause'))
    })
    await act(async () => {
      await vi.advanceTimersByTimeAsync(5000)
    })
    act(() => video.dispatchEvent(new Event('loadedmetadata')))
    expect(attachments).toHaveLength(2)
    expect(attachments[1]!.position).toBe(90)
    expect(video.currentTime).toBe(90)
    expect(video.play).not.toHaveBeenCalled()
    expect(negotiate.mock.calls.map(([input]) => input.requestId)).toEqual([
      'f8bf4989-7537-46ac-9fb6-910ea8e1d465',
      'f8bf4989-7537-46ac-9fb6-910ea8e1d465'
    ])
    expect(post).not.toHaveBeenCalled()
  })

  it('ignores an old negotiation after a different video is selected', async () => {
    let resolveOld!: (value: unknown) => void
    negotiate
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            resolveOld = resolve
          })
      )
      .mockResolvedValue({
        kind: 'original',
        url: '/new.mp4',
        selection: { transport: 'file' }
      })
    const containerRef = { current: document.createElement('div') }
    const { rerender } = renderHook(
      ({ videoId }) => useBaanderPlayer({ videoId, containerRef }),
      { initialProps: { videoId: 'old' } }
    )
    await act(async () => {})
    rerender({ videoId: 'new' })
    await act(async () => {})
    await act(async () => {
      resolveOld({
        kind: 'original',
        url: '/old.mp4',
        selection: { transport: 'file' }
      })
    })
    expect(containerRef.current.querySelector('video')!.src).toBe(
      'https://media.baander.app/new.mp4'
    )
    expect(post).not.toHaveBeenCalled()
  })

  it('signs an admitted copy job with the same identity and exact job ownership', async () => {
    negotiate.mockResolvedValue({
      kind: 'copy',
      url: '/unused',
      jobId: 'copy-job',
      selection: { transport: 'hls' }
    })
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['copy-job'],
        jobId: 'copy-job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 0,
        duration: 180,
        position: 0,
        status: 'running'
      }
    })
    const containerRef = { current: document.createElement('div') }
    renderHook(() => useBaanderPlayer({ videoId: 'video', containerRef }))
    await act(async () => {})
    expect(post).toHaveBeenCalledWith(
      '/api/stream/sign',
      {
        path: '/api/transcode/video/master.m3u8',
        refresh: true,
        jobIds: ['copy-job'],
        requestId: 'f8bf4989-7537-46ac-9fb6-910ea8e1d465',
        audioStreamIndex: null,
        audioOffsetMs: 0,
        selectedSubtitleKey: null,
        subtitleOffsetMs: 0
      },
      expect.any(Object)
    )
  })

  it('keeps incompatible delivery terminal and exposes its explanation', async () => {
    negotiate.mockResolvedValue({
      kind: 'incompatible',
      reason: 'This browser cannot play the available codecs.'
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    expect(result.current.state).toBe('error')
    expect(result.current.error).toBe(
      'This browser cannot play the available codecs.'
    )
    expect(post).not.toHaveBeenCalled()
  })

  it('waits for the receiving client identity and keeps it on exact-job refreshes', async () => {
    vi.useFakeTimers()
    let identify!: (id: string) => void
    clientIdentity.mockReturnValue(
      new Promise<string>((resolve) => {
        identify = resolve
      })
    )
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobId: 'low',
        jobIds: ['low', 'high'],
        renditionSet: 'set',
        sessionId: 'session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 0,
        duration: 100,
        position: 0,
        status: 'paused'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2000)
    })
    expect(post).not.toHaveBeenCalled()
    await act(async () => identify('81b42c41-c2bb-47f2-b0b6-f2eeed3d14fe'))
    expect(post.mock.calls[0][1]).toEqual({
      path: '/api/transcode/video/master.m3u8',
      requestId: '81b42c41-c2bb-47f2-b0b6-f2eeed3d14fe',
      audioStreamIndex: null,
      audioOffsetMs: 0,
      selectedSubtitleKey: null,
      subtitleOffsetMs: 0
    })
    await act(async () => {
      await vi.advanceTimersByTimeAsync(1000)
    })
    // The refresh of an attached player names the rendition set it plays.
    expect(post.mock.calls.at(-1)?.[1]).toEqual({
      path: '/api/transcode/video/master.m3u8',
      requestId: '81b42c41-c2bb-47f2-b0b6-f2eeed3d14fe',
      refresh: true,
      jobIds: ['low', 'high'],
      attachedSet: 'set',
      audioStreamIndex: null,
      audioOffsetMs: 0,
      selectedSubtitleKey: null,
      subtitleOffsetMs: 0
    })
    unmount()
  })

  it('does not admit playback after unmount while client identity is pending', async () => {
    let identify!: (id: string) => void
    clientIdentity.mockReturnValue(
      new Promise<string>((resolve) => {
        identify = resolve
      })
    )
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    unmount()
    await act(async () => identify('81b42c41-c2bb-47f2-b0b6-f2eeed3d14fe'))
    expect(post).not.toHaveBeenCalled()
    expect(clientIdentity.mock.calls[0][0].aborted).toBe(true)
  })

  it('prepares an acknowledged source without starting native playback', async () => {
    loader.ready = false
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 24,
        duration: 180,
        position: 42,
        status: 'running'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
    )
    await act(async () => {})
    const prepared = vi.fn()
    const readiness = result.current.execution
      .ready(new AbortController().signal)
      .then(prepared)
    await act(async () => {})
    expect(prepared).not.toHaveBeenCalled()
    await act(async () => {
      attachments[0].onReady()
      containerRef.current
        .querySelector('video')!
        .dispatchEvent(new Event('loadedmetadata'))
      await readiness
    })
    expect(prepared).toHaveBeenCalledOnce()
    expect(containerRef.current.querySelector('video')!.controls).toBe(false)
    expect(HTMLMediaElement.prototype.play).not.toHaveBeenCalled()
    expect(result.current.execution.observe().position).toBe(42)
  })

  it('rejects native play failure instead of acknowledging playback', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 0,
        duration: 180,
        position: 0,
        status: 'running'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
    )
    await act(async () => {})
    vi.mocked(HTMLMediaElement.prototype.play).mockRejectedValueOnce(
      new Error('Playback blocked')
    )
    await act(async () => {
      await expect(
        result.current.execution.execute(
          'play',
          undefined,
          new AbortController().signal
        )
      ).rejects.toThrow('Playback blocked')
    })
  })

  it('keeps a page-hidden video fenced through BFCache restoration until registration rearms it', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 0,
        duration: 180,
        position: 0,
        status: 'running'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    let paused = true
    Object.defineProperty(video, 'paused', { get: () => paused })
    vi.mocked(video.pause).mockImplementation(() => {
      paused = true
    })
    vi.mocked(video.play).mockImplementation(async () => {
      paused = false
    })
    await act(async () => {
      await result.current.execution.execute(
        'play',
        undefined,
        new AbortController().signal
      )
    })
    expect(paused).toBe(false)
    act(() => window.dispatchEvent(new Event('pagehide')))
    expect(paused).toBe(true)
    act(() => window.dispatchEvent(new Event('pageshow')))
    await expect(
      result.current.execution.execute(
        'play',
        undefined,
        new AbortController().signal
      )
    ).rejects.toMatchObject({ name: 'AbortError' })
    expect(paused).toBe(true)
    act(() => result.current.execution.localRecovery.rearmAfterRegistration())
    expect(paused).toBe(true)
    await act(async () => {
      await result.current.execution.execute(
        'play',
        undefined,
        new AbortController().signal
      )
    })
    expect(paused).toBe(false)
  })

  it('rejects a late native start after the synchronous recovery fence', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 0,
        duration: 180,
        position: 0,
        status: 'running'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    let paused = true
    let finishPlay!: () => void
    Object.defineProperty(video, 'paused', { get: () => paused })
    vi.mocked(video.pause).mockImplementation(() => {
      paused = true
    })
    vi.mocked(video.play).mockImplementation(
      () =>
        new Promise<void>((resolve) => {
          finishPlay = () => {
            paused = false
            video.dispatchEvent(new Event('play'))
            resolve()
          }
        })
    )
    const playing = result.current.execution.execute(
      'play',
      undefined,
      new AbortController().signal
    )
    const rejected = expect(playing).rejects.toMatchObject({
      name: 'AbortError'
    })
    await waitFor(() => expect(finishPlay).toBeTypeOf('function'))
    expect(result.current.execution.localRecovery.eligible).toBe(false)
    expect(result.current.execution.localRecovery.fence()).toBeNull()
    expect(paused).toBe(true)
    await act(async () => {
      finishPlay()
      await rejected
    })
    expect(paused).toBe(true)
  })

  it('requires preventive local routing controls for a recoverable stopped proof', async () => {
    const properties = [
      [HTMLMediaElement.prototype, 'disableRemotePlayback'],
      [HTMLMediaElement.prototype, 'remote'],
      [HTMLVideoElement.prototype, 'disablePictureInPicture']
    ] as const
    const descriptors = properties.map(([target, key]) =>
      Object.getOwnPropertyDescriptor(target, key)
    )
    const route = { state: 'disconnected' }
    Object.defineProperty(HTMLMediaElement.prototype, 'disableRemotePlayback', {
      configurable: true,
      writable: true,
      value: false
    })
    Object.defineProperty(
      HTMLVideoElement.prototype,
      'disablePictureInPicture',
      { configurable: true, writable: true, value: false }
    )
    Object.defineProperty(HTMLMediaElement.prototype, 'remote', {
      configurable: true,
      value: route
    })
    vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue(
      'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0.0.0'
    )
    try {
      post.mockResolvedValue({
        data: {
          url: '/manifest',
          jobIds: ['job'],
          jobId: 'job',
          renditionSet: 'set',
          sessionId: 'owned-session',
          generation: 1,
          revision: 1,
          ready: true,
          startTime: 0,
          duration: 180,
          position: 0,
          status: 'running'
        }
      })
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      expect(video.disableRemotePlayback).toBe(true)
      expect(video.disablePictureInPicture).toBe(true)
      expect(video.getAttribute('x-webkit-airplay')).toBe('deny')
      expect(result.current.execution.localRecovery.eligible).toBe(true)
      expect(result.current.execution.localRecovery.fence()).toMatchObject({
        observedState: 'stopped',
        position: 0
      })
      route.state = 'connected'
      expect(result.current.execution.localRecovery.eligible).toBe(false)
      expect(result.current.execution.localRecovery.fence()).toBeNull()
      unmount()
    } finally {
      properties.forEach(([target, key], index) => {
        const descriptor = descriptors[index]
        if (descriptor) Object.defineProperty(target, key, descriptor)
        else Reflect.deleteProperty(target, key)
      })
    }
  })

  it('stops native execution and releases its source while preserving the acknowledged cursor', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 24,
        duration: 180,
        position: 42,
        status: 'paused'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
    )
    await act(async () => {})
    await act(async () => {
      await result.current.execution.ready(new AbortController().signal)
    })
    const video = containerRef.current.querySelector('video')!
    const source = video.src
    Object.defineProperty(video, 'src', {
      configurable: true,
      get: () => source,
      set: (value: string) => {
        if (value === '') video.currentTime = 0
      }
    })
    await act(async () => {
      await expect(
        result.current.execution.execute(
          'stop',
          undefined,
          new AbortController().signal
        )
      ).resolves.toMatchObject({ observedState: 'stopped', position: 42 })
    })
    expect(containerRef.current.querySelector('video')).toBeNull()
    expect(attachments[0].dispose).toHaveBeenCalledOnce()
    expect(HTMLMediaElement.prototype.play).not.toHaveBeenCalled()
  })

  it('quiesces a pending native play and fences its late completion', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 24,
        duration: 180,
        position: 42,
        status: 'running'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    let paused = true
    let finishPlay!: () => void
    Object.defineProperty(video, 'paused', { get: () => paused })
    vi.mocked(video.pause).mockImplementation(() => {
      paused = true
    })
    vi.mocked(video.play).mockImplementation(
      () =>
        new Promise<void>((resolve) => {
          finishPlay = () => {
            paused = false
            video.dispatchEvent(new Event('play'))
            resolve()
          }
        })
    )
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    const playing = result.current.execution.execute(
      'play',
      undefined,
      new AbortController().signal
    )
    const rejected = expect(playing).rejects.toMatchObject({
      name: 'AbortError'
    })
    await waitFor(() => expect(finishPlay).toBeTypeOf('function'))
    const observed = await result.current.execution.quiesce(
      new AbortController().signal
    )
    expect(observed).toMatchObject({ observedState: 'paused', position: 42 })
    await act(async () => {
      finishPlay()
      await rejected
    })
    expect(video.paused).toBe(true)
  })

  it('cancels readiness without admitting a stale attachment', async () => {
    loader.ready = false
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 0,
        duration: 180,
        position: 0,
        status: 'running'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, coordinated: true })
    )
    await act(async () => {})
    const abort = new AbortController()
    const ready = result.current.execution.ready(abort.signal)
    abort.abort()
    await expect(ready).rejects.toMatchObject({ name: 'AbortError' })
    await act(async () => attachments[0].onReady())
    expect(HTMLMediaElement.prototype.play).not.toHaveBeenCalled()
  })

  it.each([
    {
      position: 0,
      startTime: 0,
      status: 'running',
      nativeTime: 0,
      shouldSeek: false
    },
    {
      position: 0,
      startTime: 0,
      status: 'running',
      nativeTime: 0.002,
      shouldSeek: false
    },
    {
      position: 162,
      startTime: 162,
      status: 'paused',
      nativeTime: 0.002,
      shouldSeek: false
    },
    {
      position: 0,
      startTime: 0,
      status: 'paused',
      nativeTime: 1,
      shouldSeek: true
    },
    // A restore into the last second of the presentation first lands where that second starts.
    {
      position: 180,
      startTime: 162,
      status: 'paused',
      nativeTime: 0,
      shouldSeek: true,
      landing: 17
    }
  ] as {
    position: number
    startTime: number
    status: string
    nativeTime: number
    shouldSeek: boolean
    landing?: number
  }[])(
    'restores $status global position $position from native time $nativeTime without unnecessary seeking',
    async ({
      position,
      startTime,
      status,
      nativeTime,
      shouldSeek,
      landing
    }) => {
      post.mockResolvedValue({
        data: {
          url: '/manifest',
          jobIds: ['job'],
          jobId: 'job',
          renditionSet: 'set',
          sessionId: 'owned-session',
          generation: 1,
          revision: 1,
          ready: true,
          startTime,
          duration: 180,
          position,
          status
        }
      })
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      let seeking = false
      const setTime = vi.fn(() => {
        seeking = true
      })
      Object.defineProperty(video, 'currentTime', {
        configurable: true,
        get: () => nativeTime,
        set: setTime
      })
      Object.defineProperty(video, 'seeking', {
        configurable: true,
        get: () => seeking
      })
      vi.mocked(video.pause).mockClear()
      vi.mocked(video.play).mockClear()
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      if (shouldSeek)
        expect(setTime).toHaveBeenCalledExactlyOnceWith(
          landing ?? position - startTime
        )
      else expect(setTime).not.toHaveBeenCalled()
      expect(video.seeking).toBe(shouldSeek)
      if (status === 'paused') expect(video.pause).toHaveBeenCalled()
      else expect(video.play).toHaveBeenCalled()
      unmount()
    }
  )

  it.each(['paused', 'running'])(
    'renews the same execution near expiry while preserving its %s cursor',
    async (status) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const initialExpiry = Math.floor(Date.now() / 1000) + 20
      post.mockImplementation(() =>
        Promise.resolve({
          data: {
            url: `/manifest?exp=${Math.floor(Date.now() / 1000) + 20}`,
            jobIds: ['job'],
            jobId: 'job',
            generation: 1,
            revision: 1,
            renditionSet: 'job.1',
            ready: true,
            position: 42,
            startTime: 24,
            duration: 180,
            status
          }
        })
      )
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      video.currentTime = 30
      vi.mocked(video.play).mockClear()
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(1)
      await act(async () => vi.advanceTimersByTimeAsync(15000))
      expect(attachments).toHaveLength(2)
      expect(attachments[0].dispose).toHaveBeenCalledOnce()
      expect(attachments[1].position).toBe(30)
      expect(
        Number(new URL(video.src).searchParams.get('exp'))
      ).toBeGreaterThan(initialExpiry)
      if (status === 'paused') expect(video.play).not.toHaveBeenCalled()
      else expect(video.play).toHaveBeenCalled()
      video.currentTime = 0
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(video.currentTime).toBe(30)
      expect(post.mock.calls.filter((call) => call[1]?.action)).toHaveLength(0)
      unmount()
    }
  )

  it.each(['', 'exp=invalid', 'exp=-1', 'exp=1.5', 'exp=9007199254740992'])(
    'does not loop when an attached expiry is missing or malformed: %s',
    async (query) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      post
        .mockResolvedValueOnce({
          data: {
            url: `/manifest?${query}`,
            jobIds: ['job'],
            jobId: 'job',
            generation: 1,
            revision: 1,
            renditionSet: 'job.1',
            ready: true,
            position: 0,
            startTime: 0,
            duration: 100,
            status: 'paused'
          }
        })
        .mockImplementation(() =>
          Promise.resolve({
            data: {
              url: `/manifest?exp=${Math.floor(Date.now() / 1000) + 20}`,
              jobIds: ['job'],
              jobId: 'job',
              generation: 1,
              revision: 1,
              renditionSet: 'job.1',
              ready: true,
              position: 0,
              startTime: 0,
              duration: 100,
              status: 'paused'
            }
          })
        )
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef })
      )
      await act(async () => {})
      await act(async () =>
        containerRef.current
          .querySelector('video')!
          .dispatchEvent(new Event('loadedmetadata'))
      )
      await act(async () => vi.advanceTimersByTimeAsync(30000))
      expect(attachments).toHaveLength(1)
      unmount()
    }
  )

  it.each(['restoration', 'native seek'])(
    'defers capability renewal until %s releases the attached cursor',
    async (owner) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      post.mockImplementation(() =>
        Promise.resolve({
          data: {
            url: `/manifest?exp=${Math.floor(Date.now() / 1000) + 20}`,
            jobIds: ['job'],
            jobId: 'job',
            generation: 1,
            revision: 1,
            renditionSet: 'job.1',
            ready: true,
            position: 42,
            startTime: 24,
            duration: 180,
            status: 'paused'
          }
        })
      )
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      // The player also restores on its one-second tick once the element has metadata, so the
      // restoration stays pending only while the element has none.
      let metadata = owner === 'native seek'
      Object.defineProperty(video, 'readyState', {
        configurable: true,
        get: () =>
          metadata
            ? HTMLMediaElement.HAVE_METADATA
            : HTMLMediaElement.HAVE_NOTHING
      })
      if (owner === 'native seek') {
        await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
        video.currentTime = 30
        Object.defineProperty(video, 'seeking', {
          configurable: true,
          value: true
        })
      }
      await act(async () => vi.advanceTimersByTimeAsync(16000))
      expect(attachments).toHaveLength(1)
      if (owner === 'restoration') {
        metadata = true
        await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      } else Object.defineProperty(video, 'seeking', { value: false })
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(2)
      expect(attachments[1].position).toBe(owner === 'restoration' ? 18 : 30)
      unmount()
    }
  )

  it('renews a short capability before its last valid second ends and rejects older deadlines', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
    const seconds = Math.floor(Date.now() / 1000)
    let expiry = seconds + 3
    post.mockImplementation(() =>
      Promise.resolve({
        data: {
          url: `/manifest?exp=${expiry}`,
          jobIds: ['job'],
          jobId: 'job',
          generation: 1,
          revision: 1,
          renditionSet: 'job.1',
          ready: true,
          position: 0,
          startTime: 0,
          duration: 180,
          status: 'paused'
        }
      })
    )
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expiry--
    await act(async () => vi.advanceTimersByTimeAsync(2000))
    expect(attachments).toHaveLength(1)
    expiry = seconds + 10
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments).toHaveLength(2)
    expect(Date.now()).toBeLessThan((seconds + 4) * 1000)
    expect(Number(new URL(video.src).searchParams.get('exp'))).toBe(expiry)
    unmount()
  })

  it.each([false, true])(
    'recovers an expired network attachment through an outage and keeps its cursor with expanded renditions: %s',
    async (expanded) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const expiry = Math.floor(Date.now() / 1000) + 20
      const snapshot = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        sessionId: 'owned',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 42,
        startTime: 24,
        duration: 180,
        status: 'running'
      }
      post.mockResolvedValue({ data: snapshot })
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      video.currentTime = 30
      vi.setSystemTime((expiry + 2) * 1000)
      await act(async () => attachments[0].onError('network'))
      expect(attachments[0].dispose).toHaveBeenCalledOnce()
      expect(result.current.state).toBe('preparing')
      video.currentTime = 0
      Object.defineProperty(video, 'paused', {
        configurable: true,
        value: false
      })
      await act(async () => attachments[0].onError('network'))
      post
        .mockRejectedValueOnce(new AxiosError('Offline', 'ERR_NETWORK'))
        .mockResolvedValue({
          data: {
            ...snapshot,
            url: `/manifest?exp=${expiry + 60}`,
            position: 90,
            renditionSet: expanded ? 'job.1,sibling.1' : 'job.1'
          }
        })
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(onError).not.toHaveBeenCalled()
      expect(post.mock.calls.filter((call) => call[1]?.action)).toHaveLength(0)
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(2)
      expect(attachments[1].position).toBe(30)
      await act(async () => {
        attachments[0].onReady()
        attachments[0].onError()
        video.dispatchEvent(new Event('loadedmetadata'))
      })
      expect(result.current.currentTime).toBe(54)
      expect(onError).not.toHaveBeenCalled()
      unmount()
      await act(async () => vi.advanceTimersByTimeAsync(30000))
      expect(attachments[1].dispose).toHaveBeenCalledOnce()
      expect(attachments).toHaveLength(2)
    }
  )

  it('submits user pause with the preserved recovery cursor after the native clock resets', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
    const expiry = Math.floor(Date.now() / 1000) + 20
    const snapshot = {
      url: `/manifest?exp=${expiry}`,
      jobIds: ['job'],
      jobId: 'job',
      sessionId: 'owned',
      generation: 1,
      revision: 1,
      renditionSet: 'job.1',
      ready: true,
      position: 42,
      startTime: 24,
      duration: 180,
      status: 'running'
    }
    post.mockImplementation((path: string) =>
      path === '/api/stream/sign'
        ? Promise.resolve({ data: snapshot })
        : new Promise(() => {})
    )
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 30
    vi.setSystemTime((expiry + 2) * 1000)
    await act(async () => attachments[0].onError('network'))
    video.currentTime = 0
    await act(async () => result.current.pause())
    expect(post).toHaveBeenCalledWith(
      '/api/transcode/sessions/owned/position',
      { position: 54, action: 'pause' },
      { signal: expect.any(AbortSignal), timeout: 5000 }
    )
    unmount()
  })

  it.each([
    { expired: false, failure: 'network' as const },
    { expired: true, failure: undefined }
  ])(
    'fences terminal media failure against future signing (expired=$expired, failure=$failure)',
    async ({ expired, failure }) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const expiry = Math.floor(Date.now() / 1000) + 20
      const snapshot = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 0,
        startTime: 0,
        duration: 180,
        status: 'running'
      }
      post.mockResolvedValue({ data: snapshot })
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      if (expired) vi.setSystemTime((expiry + 2) * 1000)
      await act(async () => attachments[0].onError(failure))
      post.mockResolvedValue({
        data: {
          ...snapshot,
          url: `/manifest?exp=${expiry + 60}`,
          renditionSet: 'job.1,sibling.1'
        }
      })
      await act(async () => vi.advanceTimersByTimeAsync(30000))
      await act(async () => {
        attachments[0].onReady()
        result.current.play()
      })
      expect(attachments).toHaveLength(1)
      expect(onError).toHaveBeenCalledOnce()
      expect(result.current.state).toBe('error')
      expect(post).toHaveBeenCalledTimes(1)
      unmount()
    }
  )

  it('keeps signing refusal terminal during expired network recovery', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
    const expiry = Math.floor(Date.now() / 1000) + 20
    const snapshot = {
      url: `/manifest?exp=${expiry}`,
      jobIds: ['job'],
      jobId: 'job',
      generation: 1,
      revision: 1,
      renditionSet: 'job.1',
      ready: true,
      position: 0,
      startTime: 0,
      duration: 180,
      status: 'paused'
    }
    post.mockResolvedValue({ data: snapshot })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    vi.setSystemTime((expiry + 2) * 1000)
    await act(async () => attachments[0].onError('network'))
    post.mockRejectedValueOnce(
      Object.assign(new AxiosError('Refused'), { response: { status: 403 } })
    )
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    post.mockResolvedValue({
      data: { ...snapshot, url: `/manifest?exp=${expiry + 60}` }
    })
    await act(async () => vi.advanceTimersByTimeAsync(30000))
    expect(result.current.state).toBe('error')
    expect(attachments).toHaveLength(1)
    unmount()
  })

  it('keeps renewal behind a source seek acknowledgement and restores the accepted target first', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
    let accept!: (value: unknown) => void
    let position = 42
    let revision = 1
    post.mockImplementation((path: string) => {
      if (path !== '/api/stream/sign')
        return new Promise((resolve) => {
          accept = resolve
        })
      return Promise.resolve({
        data: {
          url: `/manifest?exp=${Math.floor(Date.now() / 1000) + 20}`,
          jobIds: ['job'],
          jobId: 'job',
          sessionId: 'owned',
          generation: 1,
          revision,
          renditionSet: 'job.1',
          ready: true,
          position,
          startTime: 24,
          duration: 180,
          status: 'paused'
        }
      })
    })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => result.current.seekTo(90))
    await act(async () => vi.advanceTimersByTimeAsync(16000))
    expect(attachments).toHaveLength(1)
    expect(attachments[0].dispose).not.toHaveBeenCalled()
    position = 90
    revision = 2
    await act(async () => accept({ data: { data: { acceptedGeneration: 1 } } }))
    expect(video.currentTime).toBe(66)
    expect(attachments).toHaveLength(1)
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments).toHaveLength(2)
    expect(attachments[1].position).toBe(66)
    expect(
      post.mock.calls.filter((call) => call[1]?.action === 'seek')
    ).toHaveLength(1)
    unmount()
  })

  it.each(['native network', 'native decode', 'play rejection'])(
    'limits expired capability recovery to delivery failures: %s',
    async (failure) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const expiry = Math.floor(Date.now() / 1000) + 20
      const snapshot = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 42,
        startTime: 24,
        duration: 180,
        status: 'running'
      }
      post.mockResolvedValue({ data: snapshot })
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      video.currentTime = 30
      vi.setSystemTime((expiry + 2) * 1000)
      if (failure === 'play rejection') {
        vi.mocked(video.play).mockRejectedValueOnce(
          new Error('Playback refused')
        )
        await act(async () => result.current.play())
      } else {
        Object.defineProperty(video, 'error', {
          configurable: true,
          value: { code: failure === 'native network' ? 2 : 3 }
        })
        await act(async () => video.dispatchEvent(new Event('error')))
        video.currentTime = 0
        await act(async () => video.dispatchEvent(new Event('pause')))
        Object.defineProperty(video, 'error', { value: null })
      }
      post.mockResolvedValue({
        data: { ...snapshot, url: `/manifest?exp=${expiry + 60}` }
      })
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      if (failure === 'native network') {
        expect(attachments).toHaveLength(2)
        expect(attachments[1].position).toBe(30)
        expect(onError).not.toHaveBeenCalled()
      } else {
        expect(result.current.state).toBe('error')
        expect(attachments).toHaveLength(1)
        expect(onError).toHaveBeenCalledOnce()
      }
      unmount()
    }
  )

  it.each([false, true])(
    'recovers an unexpired attachment after a signing outage, including delayed media failure after a successful poll: %s',
    async (successfulPoll) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const expiry = Math.floor(Date.now() / 1000) + 3600
      const snapshot = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 30,
        startTime: 12,
        duration: 180,
        status: 'paused'
      }
      post.mockResolvedValue({ data: snapshot })
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, onError })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(video.currentTime).toBe(18)
      post.mockRejectedValueOnce(
        new AxiosError('Web unavailable', 'ERR_NETWORK')
      )
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      if (successfulPoll)
        await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => attachments[0].onError('network'))
      expect(result.current.state).toBe('preparing')
      expect(onError).not.toHaveBeenCalled()
      video.currentTime = 0
      post
        .mockRejectedValueOnce(
          new AxiosError('Still unavailable', 'ERR_NETWORK')
        )
        .mockResolvedValue({
          data: {
            ...snapshot,
            url: `/manifest?exp=${expiry + 60}`,
            position: 90
          }
        })
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(onError).not.toHaveBeenCalled()
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(2)
      expect(attachments[1].position).toBe(18)
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(result.current.currentTime).toBe(30)
      expect(video.play).not.toHaveBeenCalled()
      await act(async () => attachments[1].onError('network'))
      expect(result.current.state).toBe('error')
      expect(onError).toHaveBeenCalledOnce()
      expect(
        post.mock.calls.filter((call) => call[1]?.action === 'seek')
      ).toHaveLength(0)
      unmount()
    }
  )

  it.each(['older', 'same', 'expired', 'malformed', 'expired original'])(
    'waits for a newer valid capability when outage recovery expands renditions: %s',
    async (candidate) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const seconds = Math.floor(Date.now() / 1000)
      const expiry = seconds + 3600
      const snapshot = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 30,
        startTime: 12,
        duration: 180,
        status: 'paused'
      }
      post.mockResolvedValue({ data: snapshot })
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, onError })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      post.mockRejectedValueOnce(
        new AxiosError('Web unavailable', 'ERR_NETWORK')
      )
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      if (candidate === 'expired original')
        vi.setSystemTime((expiry + 2) * 1000)
      await act(async () => attachments[0].onError('network'))
      video.currentTime = 0
      const invalidExpiry =
        candidate === 'older' || candidate === 'expired original'
          ? expiry - 1
          : candidate === 'same'
            ? expiry
            : candidate === 'expired'
              ? seconds - 1
              : 'invalid'
      post.mockResolvedValue({
        data: {
          ...snapshot,
          url: `/manifest?exp=${invalidExpiry}`,
          position: 90,
          renditionSet: 'job.1,sibling.1'
        }
      })
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(1)
      expect(result.current.state).toBe('preparing')
      expect(onError).not.toHaveBeenCalled()
      post.mockResolvedValue({
        data: {
          ...snapshot,
          url: `/manifest?exp=${expiry + 60}`,
          position: 90,
          renditionSet: 'job.1,sibling.1'
        }
      })
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(2)
      expect(attachments[1].position).toBe(18)
      await act(async () => attachments[1].onError('network'))
      expect(result.current.state).toBe('error')
      expect(onError).toHaveBeenCalledOnce()
      unmount()
    }
  )

  it.each(['preparing', 'attachment loading'])(
    'preserves accepted %s intent across transient signing failures',
    async (phase) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const expiry = Math.floor(Date.now() / 1000) + 3600
      const snapshot = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 30,
        startTime: 12,
        duration: 180,
        status: 'paused'
      }
      loader.ready = false
      post
        .mockResolvedValueOnce({
          data:
            phase === 'preparing'
              ? {
                  ...snapshot,
                  url: null,
                  ready: false,
                  startTime: null,
                  duration: null,
                  renditionSet: ''
                }
              : snapshot
        })
        .mockRejectedValueOnce(
          new AxiosError('Network unavailable', 'ERR_NETWORK')
        )
        .mockRejectedValueOnce(
          Object.assign(new AxiosError('Server unavailable'), {
            response: { status: 503 }
          })
        )
        .mockResolvedValue({ data: snapshot })
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      await act(async () => {
        result.current.play()
        result.current.pause()
      })
      await act(async () => vi.advanceTimersByTimeAsync(2000))
      expect(onError).not.toHaveBeenCalled()
      expect(attachments).toHaveLength(phase === 'preparing' ? 0 : 1)
      if (attachments[0]) expect(attachments[0].dispose).not.toHaveBeenCalled()
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      const video = containerRef.current.querySelector('video')!
      await act(async () => {
        attachments[0].onReady()
        video.dispatchEvent(new Event('loadedmetadata'))
      })
      expect(video.currentTime).toBe(18)
      expect(video.play).not.toHaveBeenCalled()
      expect(onError).not.toHaveBeenCalled()
      unmount()
    }
  )

  it.each(['decoder', 'play rejection', 'signing refusal'])(
    'keeps %s terminal after an observed signing outage',
    async (failure) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const expiry = Math.floor(Date.now() / 1000) + 3600
      const snapshot = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 30,
        startTime: 12,
        duration: 180,
        status: 'running'
      }
      post.mockResolvedValue({ data: snapshot })
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      post.mockRejectedValueOnce(
        new AxiosError('Web unavailable', 'ERR_NETWORK')
      )
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      if (failure === 'play rejection') {
        vi.mocked(video.play).mockRejectedValueOnce(
          new Error('Playback refused')
        )
        await act(async () => result.current.play())
      } else if (failure === 'decoder')
        await act(async () => attachments[0].onError())
      else {
        await act(async () => attachments[0].onError('network'))
        post.mockRejectedValueOnce(
          Object.assign(new AxiosError('Refused'), {
            response: { status: 403 }
          })
        )
        await act(async () => vi.advanceTimersByTimeAsync(1000))
      }
      post.mockResolvedValue({
        data: { ...snapshot, url: `/manifest?exp=${expiry + 60}` }
      })
      await act(async () => vi.advanceTimersByTimeAsync(2000))
      expect(result.current.state).toBe('error')
      expect(attachments).toHaveLength(1)
      expect(onError).toHaveBeenCalledOnce()
      unmount()
    }
  )

  it('consumes an observed outage when a committed generation gets a fresh attachment', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
    const expiry = Math.floor(Date.now() / 1000) + 3600
    const snapshot = {
      url: `/manifest?exp=${expiry}`,
      jobIds: ['job'],
      jobId: 'job',
      generation: 1,
      revision: 1,
      renditionSet: 'job.1',
      ready: true,
      position: 30,
      startTime: 12,
      duration: 180,
      status: 'paused'
    }
    post.mockResolvedValue({ data: snapshot })
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, onError })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    post.mockRejectedValueOnce(new AxiosError('Web unavailable', 'ERR_NETWORK'))
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    post.mockResolvedValue({
      data: { ...snapshot, generation: 2, revision: 2, renditionSet: 'job.2' }
    })
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments).toHaveLength(2)
    await act(async () => attachments[1].onError('network'))
    expect(result.current.state).toBe('error')
    expect(onError).toHaveBeenCalledOnce()
    unmount()
  })

  it.each([false, true])(
    'restores an acknowledged same-generation source seek submitted while outage recovery owns the released attachment (later expanded set: %s)',
    async (laterExpandedSet) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const expiry = Math.floor(Date.now() / 1000) + 3600
      let snapshot = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        sessionId: 'owned',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 30,
        startTime: 12,
        duration: 180,
        status: 'paused'
      }
      post.mockImplementation((path: string) =>
        Promise.resolve(
          path === '/api/stream/sign'
            ? { data: snapshot }
            : { data: { data: { acceptedGeneration: 1 } } }
        )
      )
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, onError })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      post.mockRejectedValueOnce(
        new AxiosError('Web unavailable', 'ERR_NETWORK')
      )
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => attachments[0].onError('network'))
      video.currentTime = 0
      snapshot = {
        ...snapshot,
        url: `/manifest?exp=${expiry + (laterExpandedSet ? 0 : 60)}`,
        position: 60,
        revision: 2
      }
      await act(async () => result.current.seekTo(60))
      if (laterExpandedSet) {
        expect(attachments).toHaveLength(1)
        snapshot = {
          ...snapshot,
          url: `/manifest?exp=${expiry + 60}`,
          renditionSet: 'job.1,sibling.1'
        }
        await act(async () => vi.advanceTimersByTimeAsync(1000))
      }
      expect(attachments).toHaveLength(2)
      expect(attachments[1].position).toBe(48)
      expect(result.current.pendingSeekPosition).toBe(60)
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(result.current.currentTime).toBe(60)
      expect(result.current.pendingSeekPosition).toBeNull()
      expect(onError).not.toHaveBeenCalled()
      expect(
        post.mock.calls.filter((call) => call[1]?.action === 'seek')
      ).toHaveLength(1)
      unmount()
    }
  )

  it.each([false, true])(
    'recovers delivery after an authenticated publication interruption, including delayed failure after readiness returns: %s',
    async (lateFailure) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
      const expiry = Math.floor(Date.now() / 1000) + 86400
      const ready = {
        url: `/manifest?exp=${expiry}`,
        jobIds: ['job'],
        jobId: 'job',
        sessionId: 'owned-session',
        generation: 10,
        revision: 38,
        renditionSet: 'job.10',
        ready: true,
        position: 30,
        startTime: 12,
        duration: 180,
        status: 'running'
      }
      const unavailable = {
        ...ready,
        ready: false,
        url: null,
        startTime: null,
        duration: null,
        renditionSet: ''
      }
      let snapshot: { data: Partial<typeof ready> | typeof unavailable } = {
        data: ready
      }
      post.mockImplementation((path: string) =>
        Promise.resolve(path === '/api/stream/sign' ? snapshot : { data: {} })
      )
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      Object.defineProperty(video, 'paused', {
        configurable: true,
        value: false
      })
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      video.currentTime = 31.652
      snapshot = { data: { ...unavailable, revision: 46, position: 43.652 } }
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments[0].dispose).not.toHaveBeenCalled()
      if (lateFailure) {
        snapshot = { data: { ...ready, revision: 46, position: 43.652 } }
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        expect(attachments).toHaveLength(1)
      }
      await act(async () => attachments[0].onError('network'))
      expect(result.current.state).toBe('preparing')
      expect(onError).not.toHaveBeenCalled()
      video.currentTime = 0
      snapshot = {
        data: {
          ...ready,
          revision: 46,
          position: 43.652,
          url: `/manifest?exp=${expiry + 60}`
        }
      }
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(2)
      expect(attachments[1].position).toBeCloseTo(31.652, 6)
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(result.current.currentTime).toBeCloseTo(43.652, 6)
      await act(async () => attachments[1].onError('network'))
      expect(result.current.state).toBe('error')
      expect(onError).toHaveBeenCalledOnce()
      expect(
        post.mock.calls.filter(
          (call) => call[1].action && call[1].action !== 'progress'
        )
      ).toHaveLength(0)
      unmount()
    }
  )

  it('keeps polling through media retirement and restores a successor execution at its canonical paused cursor', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
    const expiry = Math.floor(Date.now() / 1000) + 86400
    const ready = {
      url: `/manifest?exp=${expiry}`,
      jobIds: ['job'],
      jobId: 'job',
      sessionId: 'owned-session',
      generation: 10,
      revision: 38,
      renditionSet: 'job.10',
      ready: true,
      position: 30,
      startTime: 12,
      duration: 180,
      status: 'running'
    }
    const unavailable = {
      ...ready,
      ready: false,
      url: null,
      startTime: null,
      duration: null,
      renditionSet: ''
    }
    let snapshot: { data: Partial<typeof ready> | typeof unavailable } = {
      data: ready
    }
    post.mockImplementation((path: string) =>
      Promise.resolve(path === '/api/stream/sign' ? snapshot : { data: {} })
    )
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video',
        containerRef,
        autoPlay: true,
        onError
      })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 31.652
    snapshot = { data: { ...unavailable, revision: 46, position: 43.652 } }
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    await act(async () => attachments[0].onError('network'))
    expect(result.current.state).toBe('preparing')
    video.currentTime = 0
    snapshot = {
      data: {
        ...snapshot.data,
        generation: 11,
        revision: 48,
        status: 'paused',
        position: 30
      }
    }
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments).toHaveLength(1)
    snapshot = {
      data: {
        ...ready,
        generation: 12,
        revision: 48,
        renditionSet: 'job.12',
        status: 'paused',
        url: `/manifest?exp=${expiry + 60}`
      }
    }
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments).toHaveLength(2)
    expect(attachments[1].position).toBe(18)
    Object.defineProperty(video, 'paused', { value: true })
    vi.mocked(video.play).mockClear()
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(result.current.currentTime).toBe(30)
    expect(video.play).not.toHaveBeenCalled()
    expect(onError).not.toHaveBeenCalled()
    expect(
      post.mock.calls.filter(
        (call) => call[1].action && call[1].action !== 'progress'
      )
    ).toHaveLength(0)
    unmount()
  })

  it.each([
    'initial preparation',
    'pending restoration',
    'stale snapshot',
    'cancelled',
    'malformed ready'
  ])('does not grant publication recovery for %s', async (kind) => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-23T10:00:00Z'))
    const expiry = Math.floor(Date.now() / 1000) + 86400
    const ready = {
      url: `/manifest?exp=${expiry}`,
      jobIds: ['job'],
      jobId: 'job',
      sessionId: 'owned-session',
      generation: 10,
      revision: 38,
      renditionSet: 'job.10',
      ready: true,
      position: 30,
      startTime: 12,
      duration: 180,
      status: 'paused'
    }
    const unavailable = {
      ...ready,
      ready: false,
      url: null,
      startTime: null,
      duration: null,
      renditionSet: ''
    }
    let snapshot: { data: Partial<typeof ready> | typeof unavailable } = {
      data: kind === 'initial preparation' ? unavailable : ready
    }
    post.mockImplementation((path: string) =>
      Promise.resolve(path === '/api/stream/sign' ? snapshot : { data: {} })
    )
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, onError })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    if (kind === 'initial preparation') {
      expect(attachments).toHaveLength(0)
      snapshot = { data: ready }
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    } else {
      // The player also restores on its one-second tick once the element has metadata, so a
      // restoration stays pending only while the element has none.
      if (kind === 'pending restoration')
        Object.defineProperty(video, 'readyState', {
          configurable: true,
          value: HTMLMediaElement.HAVE_NOTHING
        })
      else
        await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      snapshot = {
        data:
          kind === 'stale snapshot'
            ? { ...unavailable, generation: 9 }
            : kind === 'cancelled'
              ? { ...unavailable, status: 'cancelled' }
              : kind === 'malformed ready'
                ? { ...unavailable, ready: true }
                : kind === 'pending restoration'
                  ? { ...unavailable, revision: 39 }
                  : unavailable
      }
      await act(async () =>
        vi.advanceTimersByTimeAsync(
          kind === 'pending restoration' ? 2000 : 1000
        )
      )
    }
    await act(async () => attachments[0].onError('network'))
    expect(result.current.state).toBe('error')
    expect(onError).toHaveBeenCalledOnce()
    expect(attachments).toHaveLength(1)
    unmount()
  })

  it('waits for authorization and uses the signed manifest', async () => {
    let resolve!: (value: {
      data: {
        url: string
        ready?: boolean
        generation?: number
        revision?: number
        jobId?: string
        jobIds?: string[]
        sessionId?: string | null
        position?: number
        status?: string
        startTime?: number
        duration?: number
        renditionSet?: string
      }
    }) => void
    post.mockReturnValue(
      new Promise((done) => {
        resolve = done
      })
    )
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    const video = containerRef.current.querySelector('video')!
    expect(video.getAttribute('src')).toBeNull()
    await act(async () => {})
    expect(post).toHaveBeenCalledWith(
      '/api/stream/sign',
      {
        path: '/api/transcode/video/master.m3u8',
        requestId: 'f8bf4989-7537-46ac-9fb6-910ea8e1d465',
        audioStreamIndex: null,
        audioOffsetMs: 0,
        selectedSubtitleKey: null,
        subtitleOffsetMs: 0
      },
      { signal: expect.any(AbortSignal), timeout: PLAYBACK_START_TIMEOUT_MS }
    )
    await act(async () =>
      resolve({
        data: {
          url: '/api/transcode/video/master.m3u8?sig=proof&exp=100',
          ready: true,
          startTime: 0,
          duration: 100,
          generation: 1,
          revision: 1,
          jobIds: ['job'],
          jobId: 'job',
          renditionSet: 'set',
          sessionId: null,
          position: 0,
          status: 'running'
        }
      })
    )
    expect(video.src).toBe(
      'https://media.baander.app/api/transcode/video/master.m3u8?sig=proof&exp=100'
    )
    expect(video.play).toHaveBeenCalledOnce()
    unmount()
  })

  it('ignores stale attachment failures and rejected play promises after replacement', async () => {
    vi.useFakeTimers()
    let rejectPlay: (error: Error) => void = () => {}
    vi.mocked(HTMLMediaElement.prototype.play).mockImplementationOnce(
      () =>
        new Promise((_resolve, reject) => {
          rejectPlay = reject
        })
    )
    const snapshot = (generation: number) => ({
      data: {
        url: `/manifest?generation=${generation}`,
        jobIds: ['job'],
        jobId: 'job',
        sessionId: 'owned',
        generation,
        revision: generation,
        renditionSet: `job.${generation}`,
        ready: true,
        position: 0,
        startTime: 0,
        duration: 100,
        status: 'running'
      }
    })
    post.mockResolvedValueOnce(snapshot(1)).mockResolvedValue(snapshot(2))
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video',
        containerRef,
        autoPlay: true,
        onError
      })
    )
    await act(async () => {})
    const oldAttachment = attachments[0]
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments).toHaveLength(2)
    await act(async () => {
      oldAttachment.onError()
      rejectPlay(new Error('Old source removed'))
    })
    expect(result.current.state).not.toBe('error')
    expect(onError).not.toHaveBeenCalled()
    await act(async () => attachments[1].onError())
    expect(result.current.state).toBe('error')
    expect(onError).toHaveBeenCalledOnce()
    unmount()
  })

  it('releases the active attachment through StrictMode replay and final cleanup', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        generation: 1,
        revision: 1,
        renditionSet: 'job.1',
        ready: true,
        position: 0,
        startTime: 0,
        duration: 100,
        status: 'paused'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(
      () => useBaanderPlayer({ videoId: 'video', containerRef }),
      {
        wrapper: ({ children }) => createElement(StrictMode, null, children)
      }
    )
    await act(async () => {})
    expect(containerRef.current.querySelectorAll('video')).toHaveLength(1)
    expect(attachments).toHaveLength(1)
    unmount()
    expect(attachments[0].dispose).toHaveBeenCalledOnce()
    expect(containerRef.current.querySelectorAll('video')).toHaveLength(0)
  })

  it('keeps a fatal restoration error terminal when an expanded snapshot arrives', async () => {
    vi.useFakeTimers()
    vi.spyOn(HTMLMediaElement.prototype, 'seekable', 'get').mockReturnValue({
      length: 0,
      start: () => 0,
      end: () => 0
    })
    const snapshot = (renditionSet: string) => ({
      data: {
        url: `/manifest?set=${renditionSet}`,
        jobId: 'job',
        generation: 1,
        revision: 1,
        renditionSet,
        ready: true,
        position: 18,
        startTime: 0,
        duration: 100,
        status: 'running'
      }
    })
    post
      .mockResolvedValueOnce(snapshot('job.1'))
      .mockResolvedValue(snapshot('job.1,sibling.1'))
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    await act(async () =>
      containerRef.current
        .querySelector('video')!
        .dispatchEvent(new Event('loadedmetadata'))
    )
    await act(async () => attachments[0].onError())
    expect(result.current.state).toBe('error')
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments).toHaveLength(1)
    expect(result.current.state).toBe('error')
    unmount()
  })

  it('preserves play then pause before a delayed attachment is ready', async () => {
    loader.ready = false
    post.mockImplementation((path: string) =>
      Promise.resolve(
        path === '/api/stream/sign'
          ? {
              data: {
                url: '/manifest',
                jobIds: ['job'],
                jobId: 'job',
                sessionId: 'owned',
                generation: 1,
                revision: 1,
                renditionSet: 'job.1',
                ready: true,
                position: 0,
                startTime: 0,
                duration: 100,
                status: 'running'
              }
            }
          : { data: {} }
      )
    )
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    expect(video.paused).toBe(true)
    await act(async () => {
      result.current.play()
      result.current.pause()
    })
    await act(async () => attachments[0].onReady())
    expect(video.play).not.toHaveBeenCalled()
    expect(
      post.mock.calls.filter((call) => call[1].action === 'pause')
    ).toHaveLength(1)
    unmount()
  })

  it('uses the new canonical origin after the retiring attachment fails during a backwards seek', async () => {
    vi.useFakeTimers()
    let generation = 1
    let ready = true
    post.mockImplementation((path: string) => {
      if (path !== '/api/stream/sign') {
        generation = 2
        ready = false
        return Promise.resolve({ data: { data: { acceptedGeneration: 2 } } })
      }
      return Promise.resolve({
        data: {
          url: ready ? `/manifest?generation=${generation}` : null,
          jobIds: ['job'],
          jobId: 'job',
          sessionId: 'owned',
          generation,
          revision: generation,
          renditionSet: ready ? `job.${generation}` : '',
          ready,
          position: generation === 1 ? 120 : 0,
          startTime: ready ? (generation === 1 ? 102 : 0) : null,
          duration: ready ? 180 : null,
          status: 'paused'
        }
      })
    })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(18)
    await act(async () => result.current.seekTo(0))
    expect(result.current.state).toBe('preparing')
    await act(async () => attachments[0].onError())
    video.currentTime = 0
    ready = true
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments.at(-1)?.position).toBe(0)
    unmount()
  })

  it.each([undefined, 503])(
    'preserves an attached cursor across a transient sign poll failure (%s)',
    async (status) => {
      vi.useFakeTimers()
      const snapshot = {
        data: {
          url: '/manifest',
          jobIds: ['job'],
          jobId: 'job',
          sessionId: 'owned',
          generation: 1,
          revision: 1,
          renditionSet: 'job.1',
          ready: true,
          position: 42,
          startTime: 24,
          duration: 180,
          status: 'paused'
        }
      }
      const outage = Object.assign(
        new AxiosError('Temporarily unavailable', 'ERR_NETWORK'),
        status ? { response: { status } } : {}
      )
      post
        .mockResolvedValueOnce(snapshot)
        .mockRejectedValueOnce(outage)
        .mockResolvedValue(snapshot)
      const containerRef = { current: document.createElement('div') }
      const onError = vi.fn()
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, onError })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(video.currentTime).toBe(18)
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments[0].dispose).not.toHaveBeenCalled()
      expect(onError).not.toHaveBeenCalled()
      expect(video.currentTime).toBe(18)
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(1)
      await act(async () => result.current.play())
      expect(video.play).toHaveBeenCalled()
      unmount()
    }
  )

  it.each([403, 404])(
    'disposes attached playback when sign polling refuses access (%s)',
    async (status) => {
      vi.useFakeTimers()
      const snapshot = {
        data: {
          url: '/manifest',
          jobIds: ['job'],
          jobId: 'job',
          generation: 1,
          revision: 1,
          renditionSet: 'job.1',
          ready: true,
          position: 0,
          startTime: 0,
          duration: 180,
          status: 'paused'
        }
      }
      post
        .mockResolvedValueOnce(snapshot)
        .mockRejectedValue(
          Object.assign(new AxiosError('Refused'), { response: { status } })
        )
      const containerRef = { current: document.createElement('div') }
      const onError = vi.fn()
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, onError })
      )
      await act(async () => {})
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments[0].dispose).toHaveBeenCalledOnce()
      expect(result.current.state).toBe('error')
      expect(onError).toHaveBeenCalledOnce()
      unmount()
    }
  )

  it('does not load a manifest when authorization fails', async () => {
    post.mockRejectedValue(new Error('Forbidden'))
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await waitFor(() => expect(result.current.state).toBe('error'))
    expect(
      containerRef.current.querySelector('video')!.getAttribute('src')
    ).toBeNull()
    unmount()
  })

  it('reloads the committed generation and preserves paused position', async () => {
    vi.useFakeTimers()
    const snapshot = (
      generation: number,
      position: number,
      status: string
    ) => ({
      data: {
        url: `/manifest?generation=${generation}`,
        generation,
        revision: generation,
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        ready: true,
        startTime: 0,
        duration: 100,
        position,
        status
      }
    })
    post
      .mockResolvedValueOnce(snapshot(1, 0, 'running'))
      .mockResolvedValueOnce(snapshot(2, 42, 'paused'))
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).toContain('generation=2')
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(42)
    expect(video.pause).toHaveBeenCalled()
    expect(post.mock.calls[1][1]).toEqual({
      path: '/api/transcode/video/master.m3u8',
      requestId: 'f8bf4989-7537-46ac-9fb6-910ea8e1d465',
      refresh: true,
      jobIds: ['job'],
      audioStreamIndex: null,
      audioOffsetMs: 0,
      selectedSubtitleKey: null,
      subtitleOffsetMs: 0
    })
    unmount()
    vi.useRealTimers()
  })

  it('ignores an older refresh that completes after a newer generation', async () => {
    vi.useFakeTimers()
    const snapshot = (generation: number) => ({
      data: {
        url: `/manifest?generation=${generation}`,
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        generation,
        revision: generation,
        ready: true,
        startTime: 0,
        duration: 100,
        position: generation * 10,
        status: 'paused'
      }
    })
    let resolveOld!: (value: ReturnType<typeof snapshot>) => void
    post
      .mockResolvedValueOnce(snapshot(1))
      .mockReturnValueOnce(
        new Promise((done) => {
          resolveOld = done
        })
      )
      .mockResolvedValueOnce(snapshot(3))
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    await act(async () => vi.advanceTimersByTimeAsync(2000))
    const video = containerRef.current.querySelector('video')!
    expect(video.src).toContain('generation=3')
    await act(async () => resolveOld(snapshot(2)))
    expect(video.src).toContain('generation=3')
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(30)
    unmount()
    vi.useRealTimers()
  })

  it("persists a native seek's cursor with the next pause, not as a server seek, through the authorized current session", async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest?generation=1',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 0,
        duration: 100,
        position: 0,
        status: 'running'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 42
    await act(async () => {
      video.dispatchEvent(new Event('seeking'))
      video.dispatchEvent(new Event('seeked'))
    })
    // A seek the element made by itself would restart the encoders; the moved cursor reaches the
    // session with the next report instead.
    expect(post.mock.calls.filter((call) => call[1].action === 'seek')).toEqual(
      []
    )
    await act(async () => video.dispatchEvent(new Event('pause')))
    expect(post).toHaveBeenCalledWith(
      '/api/transcode/sessions/owned-session/position',
      { position: 42, action: 'pause' },
      { signal: expect.any(AbortSignal), timeout: 5000 }
    )
    unmount()
  })

  it('keeps a decoder failure as an error without committing its native pause as user intent', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 1,
        ready: true,
        startTime: 0,
        duration: 100,
        position: 0,
        status: 'running'
      }
    })
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video',
        containerRef,
        autoPlay: true,
        onError
      })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    Object.defineProperty(video, 'error', {
      configurable: true,
      value: { code: 4, message: 'Media source is unavailable' }
    })
    await act(async () => video.dispatchEvent(new Event('error')))
    expect(result.current.state).toBe('error')
    await act(async () => video.dispatchEvent(new Event('pause')))
    expect(result.current.state).toBe('error')
    expect(onError).toHaveBeenCalledWith(video.error)
    expect(
      post.mock.calls.filter((call) => call[1].action === 'pause')
    ).toHaveLength(0)
    unmount()
  })

  it('sends bounded playing progress without repeated or paused heartbeats', async () => {
    vi.useFakeTimers()
    const snapshot = {
      url: '/manifest?generation=1',
      jobIds: ['job'],
      jobId: 'job',
      renditionSet: 'set',
      sessionId: 'owned-session',
      generation: 1,
      revision: 5,
      ready: true,
      startTime: 0,
      duration: 100,
      position: 0,
      status: 'running'
    }
    post.mockImplementation(
      async (path: string, payload: {
        action?: string
        position?: number
      }) => {
        if (path === '/api/stream/sign') return { data: { ...snapshot } }
        if (payload.action === 'pause') snapshot.status = 'paused'
        return { data: {} }
      }
    )
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 10
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    const progress = () =>
      post.mock.calls.filter((call) => call[1].action === 'progress')
    expect(progress()).toHaveLength(1)
    expect(progress()[0][1]).toEqual({
      action: 'progress',
      position: 10,
      generation: 1,
      revision: 5
    })
    await act(async () => vi.advanceTimersByTimeAsync(3000))
    expect(progress()).toHaveLength(1)
    Object.defineProperty(video, 'paused', { configurable: true, value: true })
    await act(async () => video.dispatchEvent(new Event('pause')))
    video.currentTime = 11
    await act(async () => vi.advanceTimersByTimeAsync(2000))
    expect(progress()).toHaveLength(1)
    unmount()
  })

  it.each(['ERR_NETWORK', 'ECONNABORTED', 'ETIMEDOUT', '503'])(
    'preserves running playback through a failed automatic progress request: %s',
    async (code) => {
      vi.useFakeTimers()
      const snapshot = {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 1,
        revision: 5,
        ready: true,
        startTime: 24,
        duration: 180,
        position: 24,
        status: 'running'
      }
      let attempts = 0
      post.mockImplementation(
        (path: string, payload: {
          action?: string
          position?: number
        }) => {
          if (path === '/api/stream/sign')
            return Promise.resolve({ data: { ...snapshot } })
          if (payload.action === 'progress' && ++attempts === 1)
            return Promise.reject(
              code === '503'
                ? Object.assign(new AxiosError('Server unavailable'), {
                    response: { status: 503 }
                  })
                : new AxiosError('Connection unavailable', code)
            )
          snapshot.position = payload.position!
          return Promise.resolve({ data: {} })
        }
      )
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      Object.defineProperty(video, 'paused', {
        configurable: true,
        value: false
      })
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      video.currentTime = 10
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments[0].dispose).not.toHaveBeenCalled()
      expect(onError).not.toHaveBeenCalled()
      expect(result.current.state).not.toBe('error')
      expect(video.currentTime).toBe(10)
      video.currentTime = 20
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      const progress = post.mock.calls.filter(
        (call) => call[1].action === 'progress'
      )
      expect(progress.map((call) => call[1])).toEqual([
        { action: 'progress', position: 34, generation: 1, revision: 5 },
        { action: 'progress', position: 44, generation: 1, revision: 5 }
      ])
      await act(async () => vi.advanceTimersByTimeAsync(2000))
      expect(
        post.mock.calls.filter((call) => call[1].action === 'progress')
      ).toHaveLength(2)
      expect(attachments).toHaveLength(1)
      expect(attachments[0].dispose).not.toHaveBeenCalled()
      expect(onError).not.toHaveBeenCalled()
      unmount()
    }
  )

  it('reconciles accepted progress after its response is lost and sends the latest eligible cursor next', async () => {
    vi.useFakeTimers()
    const snapshot = {
      url: '/manifest',
      jobIds: ['job'],
      jobId: 'job',
      renditionSet: 'set',
      sessionId: 'owned-session',
      generation: 1,
      revision: 5,
      ready: true,
      startTime: 0,
      duration: 180,
      position: 0,
      status: 'running'
    }
    let rejectProgress!: (error: Error) => void
    let attempts = 0
    post.mockImplementation(
      (path: string, payload: {
        action?: string
        position?: number
      }) => {
        if (path === '/api/stream/sign')
          return Promise.resolve({ data: { ...snapshot } })
        snapshot.position = payload.position!
        snapshot.revision++
        if (payload.action === 'progress' && ++attempts === 1)
          return new Promise((_resolve, reject) => {
            rejectProgress = reject
          })
        return Promise.resolve({ data: {} })
      }
    )
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video',
        containerRef,
        autoPlay: true,
        onError
      })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 10
    await act(async () => vi.advanceTimersByTimeAsync(2000))
    expect(snapshot.position).toBe(10)
    expect(attachments).toHaveLength(1)
    await act(async () =>
      rejectProgress(new AxiosError('Response lost', 'ERR_NETWORK'))
    )
    expect(attachments[0].dispose).not.toHaveBeenCalled()
    expect(onError).not.toHaveBeenCalled()
    video.currentTime = 20
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(
      post.mock.calls
        .filter((call) => call[1].action === 'progress')
        .map((call) => call[1])
    ).toEqual([
      { action: 'progress', position: 10, generation: 1, revision: 5 },
      { action: 'progress', position: 20, generation: 1, revision: 6 }
    ])
    expect(snapshot.position).toBe(20)
    expect(attachments).toHaveLength(1)
    unmount()
  })

  it('retains queued source seeks when their predecessor progress update loses its response', async () => {
    vi.useFakeTimers()
    let snapshot = {
      url: '/manifest?generation=1',
      jobIds: ['job'],
      jobId: 'job',
      renditionSet: 'job.1',
      sessionId: 'owned-session',
      generation: 1,
      revision: 5,
      ready: true,
      startTime: 0,
      duration: 180,
      position: 0,
      status: 'running'
    }
    let rejectProgress!: (error: Error) => void
    post.mockImplementation(
      (path: string, payload: {
        action?: string
        position?: number
      }) => {
        if (path === '/api/stream/sign')
          return Promise.resolve({ data: { ...snapshot } })
        if (payload.action === 'progress')
          return new Promise((_resolve, reject) => {
            rejectProgress = reject
          })
        const generation = snapshot.generation + 1
        snapshot = {
          ...snapshot,
          generation,
          revision: snapshot.revision + 1,
          position: payload.position!,
          url: `/manifest?generation=${generation}`,
          renditionSet: `job.${generation}`
        }
        return Promise.resolve({
          data: { data: { acceptedGeneration: generation } }
        })
      }
    )
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video',
        containerRef,
        autoPlay: true,
        onError
      })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 10
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    await act(async () => {
      result.current.seekTo(42)
      result.current.seekTo(60)
    })
    expect(
      post.mock.calls.filter((call) => call[1].action === 'seek')
    ).toHaveLength(0)
    await act(async () =>
      rejectProgress(new AxiosError('Response lost', 'ERR_NETWORK'))
    )
    expect(
      post.mock.calls
        .filter((call) => call[1].action === 'seek')
        .map((call) => call[1])
    ).toEqual([
      {
        action: 'seek',
        requestId: expect.any(String),
        position: 42,
        generation: 1
      },
      {
        action: 'seek',
        requestId: expect.any(String),
        position: 60,
        generation: 2
      }
    ])
    expect(result.current.pendingSeekPosition).toBe(60)
    expect(attachments.at(-1)?.position).toBe(60)
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(result.current.currentTime).toBe(60)
    expect(result.current.pendingSeekPosition).toBeNull()
    expect(onError).not.toHaveBeenCalled()
    unmount()
  })

  it.each(['unmounted', 'session replaced', 'generation replaced', 'terminal'])(
    'fences a failed progress completion after playback is %s',
    async (outcome) => {
      vi.useFakeTimers()
      let snapshot = {
        url: '/manifest?generation=1',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'job.1',
        sessionId: 'owned-session',
        generation: 1,
        revision: 5,
        ready: true,
        startTime: 0,
        duration: 180,
        position: 0,
        status: 'running'
      }
      let rejectProgress!: (error: Error) => void
      post.mockImplementation((path: string) =>
        path === '/api/stream/sign'
          ? Promise.resolve({ data: { ...snapshot } })
          : new Promise((_resolve, reject) => {
              rejectProgress = reject
            })
      )
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      Object.defineProperty(video, 'paused', {
        configurable: true,
        value: false
      })
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      video.currentTime = 10
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      if (outcome === 'unmounted') unmount()
      else if (outcome === 'terminal')
        await act(async () => attachments[0].onError())
      else {
        snapshot = {
          ...snapshot,
          generation: 2,
          revision: 6,
          url: '/manifest?generation=2',
          renditionSet: 'job.2',
          status: 'paused',
          ...(outcome === 'session replaced'
            ? {
                jobIds: ['replacement-job'],
                jobId: 'replacement-job',
                sessionId: 'replacement-session',
                renditionSet: 'replacement-job.2'
              }
            : {})
        }
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      }
      const requestCount = post.mock.calls.length
      await act(async () =>
        rejectProgress(new AxiosError('Old progress failed', 'ERR_NETWORK'))
      )
      if (outcome === 'unmounted') {
        await act(async () => vi.advanceTimersByTimeAsync(2000))
        expect(post).toHaveBeenCalledTimes(requestCount)
        expect(containerRef.current.querySelector('video')).toBeNull()
      } else if (outcome === 'terminal') {
        await act(async () => vi.advanceTimersByTimeAsync(2000))
        expect(result.current.state).toBe('error')
        expect(attachments).toHaveLength(1)
        expect(onError).toHaveBeenCalledOnce()
      } else {
        expect(attachments).toHaveLength(2)
        expect(attachments[1].dispose).not.toHaveBeenCalled()
        expect(result.current.state).not.toBe('error')
        expect(onError).not.toHaveBeenCalled()
      }
      if (outcome !== 'unmounted') unmount()
    }
  )

  it.each([
    '403',
    'ERR_BAD_OPTION',
    'ERR_BAD_REQUEST',
    'no Axios code',
    'unrelated exception',
    'canceled'
  ])('retains existing progress failure behavior for %s', async (kind) => {
    vi.useFakeTimers()
    const failure =
      kind === '403'
        ? Object.assign(new AxiosError('Forbidden'), {
            response: { status: 403 }
          })
        : kind === 'unrelated exception'
          ? new Error('Unexpected failure')
          : kind === 'canceled'
            ? new CanceledError('Canceled')
            : new AxiosError(
                'Invalid request',
                kind === 'no Axios code' ? undefined : kind
              )
    post.mockImplementation((path: string) =>
      path === '/api/stream/sign'
        ? Promise.resolve({
            data: {
              url: '/manifest',
              jobIds: ['job'],
              jobId: 'job',
              renditionSet: 'job.1',
              sessionId: 'owned-session',
              generation: 1,
              revision: 5,
              ready: true,
              startTime: 0,
              duration: 180,
              position: 0,
              status: 'running'
            }
          })
        : Promise.reject(failure)
    )
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video',
        containerRef,
        autoPlay: true,
        onError
      })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 10
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(attachments[0].dispose).toHaveBeenCalledOnce()
    expect(result.current.state).toBe('error')
    expect(onError).toHaveBeenCalledOnce()
    unmount()
  })

  it('preserves decoded playback after both explicit seek transport attempts fail', async () => {
    post.mockImplementation((path: string) =>
      path === '/api/stream/sign'
        ? Promise.resolve({
            data: {
              url: '/manifest',
              jobIds: ['job'],
              jobId: 'job',
              renditionSet: 'job.1',
              sessionId: 'owned-session',
              generation: 1,
              revision: 5,
              ready: true,
              startTime: 0,
              duration: 180,
              position: 0,
              status: 'running'
            }
          })
        : Promise.reject(new AxiosError('Connection lost', 'ERR_NETWORK'))
    )
    const onError = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video',
        containerRef,
        autoPlay: true,
        onError
      })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => result.current.seekTo(42))
    expect(attachments[0].dispose).not.toHaveBeenCalled()
    expect(result.current.state).not.toBe('error')
    expect(result.current.pendingSeekPosition).toBeNull()
    expect(
      post.mock.calls.filter((call) => call[1].action === 'seek')
    ).toHaveLength(2)
    expect(onError).not.toHaveBeenCalled()
    unmount()
  })

  describe('uncertain status delivery', () => {
    const playback = (status: string) => ({
      url: '/manifest',
      jobIds: ['job'],
      jobId: 'job',
      sessionId: 'owned-session',
      generation: 4,
      revision: 10,
      renditionSet: 'job.4',
      ready: true,
      position: 30,
      startTime: 12,
      duration: 180,
      status
    })
    const networkError = (code: string) =>
      code === '503'
        ? Object.assign(new AxiosError('Unavailable'), {
            response: { status: 503 }
          })
        : new AxiosError('Unavailable', code)
    const mount = async (initial: string) => {
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const hook = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      let paused = initial === 'paused'
      Object.defineProperty(video, 'paused', {
        configurable: true,
        get: () => paused
      })
      vi.mocked(video.play).mockImplementation(async () => {
        if (!paused) return
        paused = false
        video.dispatchEvent(new Event('play'))
      })
      vi.mocked(video.pause).mockImplementation(() => {
        if (paused) return
        paused = true
        video.dispatchEvent(new Event('pause'))
      })
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      let time = video.currentTime
      const assignTime = vi.fn((value: number) => {
        time = value
      })
      Object.defineProperty(video, 'currentTime', {
        configurable: true,
        get: () => time,
        set: assignTime
      })
      return {
        ...hook,
        video,
        onError,
        assignTime,
        setTime: (value: number) => {
          time = value
        }
      }
    }
    const cases = ['native', 'programmatic']
      .flatMap((gesture) =>
        ['pause', 'resume'].flatMap((action) =>
          [false, true].map((accepted) => ({
            gesture,
            action,
            accepted,
            code: 'ERR_NETWORK'
          }))
        )
      )
      .concat(
        ['ECONNABORTED', 'ETIMEDOUT', '503'].map((code) => ({
          gesture: 'programmatic',
          action: 'pause',
          accepted: false,
          code
        }))
      )

    it.each(cases)(
      'reconciles $gesture $action after $code (accepted=$accepted) without replaying or moving the cursor',
      async ({ gesture, action, accepted, code }) => {
        vi.useFakeTimers()
        const initial = action === 'pause' ? 'running' : 'paused'
        let snapshot = playback(initial)
        let rejectStatus!: (error: Error) => void
        post.mockImplementation(
          (path: string, payload: {
            action?: string
            position?: number
          }) => {
            if (path === '/api/stream/sign')
              return Promise.resolve({ data: { ...snapshot } })
            if (accepted)
              snapshot = {
                ...snapshot,
                status: action === 'pause' ? 'paused' : 'running',
                position: payload.position!,
                revision: snapshot.revision + 1
              }
            return new Promise((_resolve, reject) => {
              rejectStatus = reject
            })
          }
        )
        const player = await mount(initial)
        await act(async () => {
          if (gesture === 'programmatic') {
            if (action === 'pause') player.result.current.pause()
            else player.result.current.play()
          } else if (action === 'pause') player.video.pause()
          else await player.video.play()
        })
        if (action === 'resume') player.setTime(19.25)
        if (accepted) await act(async () => vi.advanceTimersByTimeAsync(1000))
        const time = player.video.currentTime
        await act(async () => rejectStatus(networkError(code)))
        expect(attachments[0].dispose).not.toHaveBeenCalled()
        expect(player.onError).not.toHaveBeenCalled()
        expect(player.video.paused).toBe(snapshot.status === 'paused')
        expect(player.video.currentTime).toBe(time)
        expect(player.assignTime).not.toHaveBeenCalled()
        expect(
          post.mock.calls
            .filter((call) => call[1].action)
            .map((call) => call[1].action)
        ).toEqual([action])
        expect(attachments).toHaveLength(1)
        player.unmount()
      }
    )

    it.each(['pause', 'resume'])(
      'keeps optimistic %s until a post-failure read succeeds, including unavailable publication',
      async (action) => {
        vi.useFakeTimers()
        const initial = action === 'pause' ? 'running' : 'paused'
        const snapshot = playback(initial)
        let signs = 0
        let rejectStatus!: (error: Error) => void
        let resolveOld!: (value: unknown) => void
        let rejectFresh!: (error: Error) => void
        let resolveFresh!: (value: unknown) => void
        post.mockImplementation((path: string) => {
          if (path !== '/api/stream/sign')
            return new Promise((_resolve, reject) => {
              rejectStatus = reject
            })
          signs++
          if (signs === 2)
            return new Promise((resolve) => {
              resolveOld = resolve
            })
          if (signs === 3)
            return new Promise((_resolve, reject) => {
              rejectFresh = reject
            })
          if (signs === 4)
            return new Promise((resolve) => {
              resolveFresh = resolve
            })
          return Promise.resolve({ data: { ...snapshot } })
        })
        const player = await mount(initial)
        await act(async () => {
          if (action === 'pause') player.result.current.pause()
          else player.result.current.play()
        })
        if (action === 'resume') player.setTime(19.25)
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        await act(async () => rejectStatus(networkError('ERR_NETWORK')))
        expect(signs).toBe(3)
        await act(async () => resolveOld({ data: snapshot }))
        expect(player.video.paused).toBe(action === 'pause')
        await act(async () => rejectFresh(networkError('ERR_NETWORK')))
        expect(player.video.paused).toBe(action === 'pause')
        expect(player.onError).not.toHaveBeenCalled()
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        await act(async () =>
          resolveFresh({
            data: {
              ...snapshot,
              ready: false,
              url: null,
              startTime: null,
              duration: null,
              renditionSet: ''
            }
          })
        )
        expect(player.video.paused).toBe(initial === 'paused')
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        expect(player.video.paused).toBe(initial === 'paused')
        expect(attachments[0].dispose).not.toHaveBeenCalled()
        expect(player.assignTime).not.toHaveBeenCalled()
        expect(
          post.mock.calls
            .filter((call) => call[1].action)
            .map((call) => call[1].action)
        ).toEqual([action])
        player.unmount()
      }
    )

    it('keeps a newer queued pause when an uncertain resume read completes late', async () => {
      vi.useFakeTimers()
      let snapshot = playback('paused')
      let rejectResume!: (error: Error) => void
      let resolveRead!: (value: unknown) => void
      let acceptPause!: (value: unknown) => void
      let signs = 0
      post.mockImplementation((path: string, payload: { action?: string }) => {
        if (path === '/api/stream/sign') {
          if (++signs === 2)
            return new Promise((resolve) => {
              resolveRead = resolve
            })
          return Promise.resolve({ data: { ...snapshot } })
        }
        if (payload.action === 'resume')
          return new Promise((_resolve, reject) => {
            rejectResume = reject
          })
        return new Promise((resolve) => {
          acceptPause = resolve
        })
      })
      const player = await mount('paused')
      await act(async () => player.result.current.play())
      await act(async () => rejectResume(networkError('ERR_NETWORK')))
      expect(signs).toBe(2)
      await act(async () => player.result.current.pause())
      snapshot = { ...snapshot, status: 'running', revision: 11 }
      await act(async () => resolveRead({ data: snapshot }))
      expect(player.video.paused).toBe(true)
      expect(attachments[0].dispose).not.toHaveBeenCalled()
      snapshot = { ...snapshot, status: 'paused', revision: 12 }
      await act(async () => acceptPause({ data: {} }))
      expect(player.video.paused).toBe(true)
      expect(player.onError).not.toHaveBeenCalled()
      expect(
        post.mock.calls
          .filter((call) => call[1].action)
          .map((call) => call[1].action)
      ).toEqual(['resume', 'pause'])
      expect(player.assignTime).not.toHaveBeenCalled()
      player.unmount()
    })

    it.each(['native', 'programmatic'])(
      'delivers a newer %s resume while an uncertain pause has unavailable publication',
      async (gesture) => {
        vi.useFakeTimers()
        let snapshot = playback('running')
        let rejectPause!: (error: Error) => void
        let acceptResume!: (value: unknown) => void
        let resolveOld!: (value: unknown) => void
        let rejectFresh!: (error: Error) => void
        let signs = 0
        post.mockImplementation(
          (path: string, payload: { action?: string }) => {
            if (path === '/api/stream/sign') {
              if (++signs === 1) return Promise.resolve({ data: snapshot })
              if (signs === 2)
                return new Promise((resolve) => {
                  resolveOld = resolve
                })
              if (signs === 3)
                return new Promise((_resolve, reject) => {
                  rejectFresh = reject
                })
              return Promise.resolve({
                data: {
                  ...snapshot,
                  ready: false,
                  url: null,
                  startTime: null,
                  duration: null,
                  renditionSet: ''
                }
              })
            }
            if (payload.action === 'pause')
              return new Promise((_resolve, reject) => {
                rejectPause = reject
              })
            return new Promise((resolve) => {
              acceptResume = resolve
            })
          }
        )
        const player = await mount('running')
        await act(async () => player.result.current.pause())
        snapshot = { ...snapshot, status: 'paused', revision: 11 }
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        await act(async () => rejectPause(networkError('ERR_NETWORK')))
        await act(async () =>
          resolveOld({
            data: {
              ...snapshot,
              ready: false,
              url: null,
              startTime: null,
              duration: null,
              renditionSet: ''
            }
          })
        )
        await act(async () => rejectFresh(networkError('ERR_NETWORK')))
        await act(async () => {
          if (gesture === 'native') await player.video.play()
          else player.result.current.play()
        })
        expect(
          post.mock.calls
            .filter((call) => call[1].action)
            .map((call) => call[1].action)
        ).toEqual(['pause', 'resume'])
        player.setTime(19.25)
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        expect(player.video.paused).toBe(false)
        snapshot = { ...snapshot, status: 'running', revision: 12 }
        post.mockImplementation((path: string) =>
          Promise.resolve(
            path === '/api/stream/sign' ? { data: snapshot } : { data: {} }
          )
        )
        await act(async () => acceptResume({ data: {} }))
        expect(player.video.paused).toBe(false)
        expect(attachments[0].dispose).not.toHaveBeenCalled()
        expect(player.onError).not.toHaveBeenCalled()
        expect(player.assignTime).not.toHaveBeenCalled()
        player.unmount()
      }
    )

    it.each(['native', 'programmatic'])(
      'does not transfer an old owner pending status to an unavailable replacement owner: %s',
      async (gesture) => {
        vi.useFakeTimers()
        let replaced = false
        let rejectOld!: (error: Error) => void
        post.mockImplementation((path: string) => {
          if (path === '/api/stream/sign')
            return Promise.resolve({
              data: replaced
                ? {
                    ...playback('paused'),
                    jobIds: ['replacement-job'],
                    jobId: 'replacement-job',
                    sessionId: 'replacement-session',
                    ready: false,
                    url: null,
                    startTime: null,
                    duration: null,
                    renditionSet: ''
                  }
                : playback('running')
            })
          if (path.includes('/owned-session/'))
            return new Promise((_resolve, reject) => {
              rejectOld = reject
            })
          return Promise.resolve({ data: {} })
        })
        const player = await mount('running')
        await act(async () => player.result.current.pause())
        replaced = true
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        await act(async () => {
          if (gesture === 'native') await player.video.play()
          else player.result.current.play()
        })
        await act(async () => rejectOld(networkError('ERR_NETWORK')))
        expect(
          post.mock.calls
            .filter((call) => call[1].action)
            .map((call) => [call[0], call[1].action])
        ).toEqual([['/api/transcode/sessions/owned-session/position', 'pause']])
        expect(player.onError).not.toHaveBeenCalled()
        expect(attachments[0].dispose).not.toHaveBeenCalled()
        expect(player.assignTime).not.toHaveBeenCalled()
        player.unmount()
      }
    )

    it('keeps initial unavailable playback from submitting status commands without a pending intent', async () => {
      post.mockResolvedValue({
        data: {
          ...playback('running'),
          ready: false,
          url: null,
          startTime: null,
          duration: null,
          renditionSet: ''
        }
      })
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
      )
      await act(async () => {})
      await act(async () => {
        result.current.play()
        result.current.pause()
      })
      expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
      expect(attachments).toHaveLength(0)
      unmount()
    })

    it('retains a queued source seek after an uncertain pause without assigning a reconciliation cursor', async () => {
      vi.useFakeTimers()
      let snapshot = playback('running')
      let rejectPause!: (error: Error) => void
      post.mockImplementation(
        (path: string, payload: {
          action?: string
          position?: number
        }) => {
          if (path === '/api/stream/sign')
            return Promise.resolve({ data: { ...snapshot } })
          if (payload.action === 'pause')
            return new Promise((_resolve, reject) => {
              rejectPause = reject
            })
          snapshot = {
            ...snapshot,
            generation: 5,
            revision: 11,
            renditionSet: 'job.5',
            position: payload.position!
          }
          return Promise.resolve({ data: { data: { acceptedGeneration: 5 } } })
        }
      )
      const player = await mount('running')
      await act(async () => {
        player.result.current.pause()
        player.result.current.seekTo(60)
      })
      await act(async () => rejectPause(networkError('ERR_NETWORK')))
      expect(player.onError).not.toHaveBeenCalled()
      expect(player.result.current.pendingSeekPosition).toBe(60)
      expect(attachments.at(-1)?.position).toBe(48)
      expect(player.assignTime).not.toHaveBeenCalled()
      await act(async () =>
        player.video.dispatchEvent(new Event('loadedmetadata'))
      )
      expect(player.result.current.currentTime).toBe(60)
      expect(player.result.current.pendingSeekPosition).toBeNull()
      expect(
        post.mock.calls
          .filter((call) => call[1].action)
          .map((call) => call[1].action)
      ).toEqual(['pause', 'seek'])
      player.unmount()
    })

    it.each(['unmounted', 'owner replaced', 'terminal'])(
      'discards uncertain status work after %s',
      async (outcome) => {
        vi.useFakeTimers()
        let snapshot = playback('paused')
        let rejectStatus!: (error: Error) => void
        let resolveRead!: (value: unknown) => void
        let signs = 0
        post.mockImplementation((path: string) => {
          if (path !== '/api/stream/sign')
            return new Promise((_resolve, reject) => {
              rejectStatus = reject
            })
          if (++signs === 2)
            return new Promise((resolve) => {
              resolveRead = resolve
            })
          return Promise.resolve({ data: { ...snapshot } })
        })
        const player = await mount('paused')
        await act(async () => player.result.current.play())
        await act(async () => rejectStatus(networkError('ERR_NETWORK')))
        expect(signs).toBe(2)
        if (outcome === 'unmounted') player.unmount()
        else if (outcome === 'terminal')
          await act(async () => attachments[0].onError())
        else {
          snapshot = {
            ...snapshot,
            jobIds: ['replacement-job'],
            jobId: 'replacement-job',
            sessionId: 'replacement-session',
            renditionSet: 'replacement.4'
          }
          await act(async () => vi.advanceTimersByTimeAsync(1000))
        }
        const count = post.mock.calls.length
        await act(async () => resolveRead({ data: playback('running') }))
        if (outcome === 'owner replaced') {
          expect(attachments).toHaveLength(2)
          expect(attachments[1].dispose).not.toHaveBeenCalled()
          expect(player.video.paused).toBe(true)
          expect(player.onError).not.toHaveBeenCalled()
        } else {
          await act(async () => vi.advanceTimersByTimeAsync(1000))
          expect(post).toHaveBeenCalledTimes(count)
          expect(attachments).toHaveLength(1)
          expect(player.onError).toHaveBeenCalledTimes(
            outcome === 'terminal' ? 1 : 0
          )
        }
        if (outcome !== 'unmounted') player.unmount()
      }
    )

    it.each([
      'ERR_BAD_OPTION',
      'ERR_BAD_REQUEST',
      'canceled',
      '403',
      'unrelated'
    ])('retains status failure behavior for %s', async (kind) => {
      const failure =
        kind === '403'
          ? Object.assign(new AxiosError('Refused'), {
              response: { status: 403 }
            })
          : kind === 'canceled'
            ? new CanceledError('Canceled')
            : kind === 'unrelated'
              ? new Error('Unexpected')
              : new AxiosError('Invalid', kind)
      post.mockImplementation((path: string) =>
        path === '/api/stream/sign'
          ? Promise.resolve({ data: playback('running') })
          : Promise.reject(failure)
      )
      const player = await mount('running')
      await act(async () => player.result.current.pause())
      expect(player.onError).toHaveBeenCalledOnce()
      expect(attachments[0].dispose).toHaveBeenCalledOnce()
      player.unmount()
    })
  })

  it('keeps one heartbeat in flight and orders a later seek after it', async () => {
    vi.useFakeTimers()
    let revision = 5
    let finishProgress!: (value: { data: object }) => void
    post.mockImplementation((path: string, payload: { action?: string }) => {
      if (path === '/api/stream/sign')
        return Promise.resolve({
          data: {
            url: '/manifest',
            jobIds: ['job'],
            jobId: 'job',
            renditionSet: 'set',
            sessionId: 'owned-session',
            generation: 1,
            revision,
            ready: true,
            startTime: 0,
            duration: 100,
            position: 0,
            status: 'running'
          }
        })
      if (payload.action === 'progress')
        return new Promise((resolve) => {
          finishProgress = resolve
        })
      return Promise.resolve({ data: {} })
    })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 10
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    video.currentTime = 20
    await act(async () => vi.advanceTimersByTimeAsync(3000))
    expect(
      post.mock.calls.filter((call) => call[1].action === 'progress')
    ).toHaveLength(1)
    // Only a seek the viewer asked for reaches the session.
    await act(async () => result.current.seekTo(42))
    expect(
      post.mock.calls.filter((call) => call[1].action === 'seek')
    ).toHaveLength(0)
    revision = 6
    await act(async () => finishProgress({ data: {} }))
    expect(
      post.mock.calls.filter((call) => call[1].action === 'seek').at(-1)?.[1]
    ).toEqual({
      position: 42,
      action: 'seek',
      requestId: expect.any(String),
      generation: 1
    })
    unmount()
  })

  it('keeps a queued seek bound to the generation it was asked for in', async () => {
    vi.useFakeTimers()
    let generation = 1
    let finishProgress!: (value: { data: object }) => void
    post.mockImplementation((path: string, payload: { action?: string }) => {
      if (path === '/api/stream/sign')
        return Promise.resolve({
          data: {
            url: `/manifest?generation=${generation}`,
            jobIds: ['job'],
            jobId: 'job',
            renditionSet: `job.${generation}`,
            sessionId: 'owned-session',
            generation,
            revision: generation + 4,
            ready: true,
            startTime: 0,
            duration: 100,
            position: 0,
            status: 'running'
          }
        })
      if (payload.action === 'progress')
        return new Promise((resolve) => {
          finishProgress = resolve
        })
      return Promise.resolve({ data: {} })
    })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 10
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    // Only a seek the viewer asked for reaches the session.
    await act(async () => result.current.seekTo(42))
    generation = 2
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).toContain('generation=2')
    await act(async () => finishProgress({ data: {} }))
    expect(
      post.mock.calls.filter((call) => call[1].action === 'seek').at(-1)?.[1]
    ).toEqual({
      position: 42,
      action: 'seek',
      requestId: expect.any(String),
      generation: 1
    })
    unmount()
  })

  it.each([7, undefined])(
    'retains only the latest target through its own accepted generation %s',
    async (acceptedGeneration) => {
      vi.useFakeTimers()
      const snapshot = (generation: number) => ({
        data: {
          url: `/manifest?generation=${generation}`,
          jobIds: ['job'],
          jobId: 'job',
          renditionSet: `job.${generation}`,
          sessionId: 'owned-session',
          generation,
          revision: generation,
          ready: true,
          position: generation === 4 ? 30 : 45,
          status: 'running',
          startTime: 12,
          duration: 180
        }
      })
      let finishOldRefresh!: (value: ReturnType<typeof snapshot>) => void
      let finishPause!: (value: { data: object }) => void
      let finishSeek!: (value: {
        data: { data: { acceptedGeneration?: number } }
      }) => void
      let refreshes = 0
      post.mockImplementation(
        (path: string, payload: {
          action?: string
          position?: number
        }) => {
          if (path === '/api/stream/sign') {
            refreshes++
            if (refreshes === 2)
              return new Promise((resolve) => {
                finishOldRefresh = resolve
              })
            return Promise.resolve(snapshot(refreshes <= 3 ? 4 : 9))
          }
          if (payload.action === 'pause')
            return new Promise((resolve) => {
              finishPause = resolve
            })
          if (payload.position === 45)
            return new Promise((resolve) => {
              finishSeek = resolve
            })
          return Promise.resolve({ data: { data: {} } })
        }
      )
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => video.dispatchEvent(new Event('pause')))
      // Only seeks the viewer asked for reach the session.
      await act(async () => result.current.seekTo(45))
      await act(async () => result.current.seekTo(55))
      await act(async () => result.current.seekTo(65))
      await act(async () => finishPause({ data: {} }))
      await act(async () => finishOldRefresh(snapshot(7)))
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(video.src).toContain('generation=4')
      const seeks = () =>
        post.mock.calls
          .filter((call) => call[1].action === 'seek')
          .map((call) => call[1])
      expect(seeks()).toEqual([
        {
          action: 'seek',
          requestId: expect.any(String),
          position: 45,
          generation: 4
        }
      ])
      await act(async () =>
        finishSeek({ data: { data: { acceptedGeneration } } })
      )
      expect(seeks()).toEqual([
        {
          action: 'seek',
          requestId: expect.any(String),
          position: 45,
          generation: 4
        },
        ...(acceptedGeneration === undefined
          ? []
          : [
              {
                action: 'seek',
                requestId: expect.any(String),
                position: 65,
                generation: acceptedGeneration
              }
            ])
      ])
      expect(video.src).toContain('generation=9')
      unmount()
    }
  )

  it('orders a pause between seek targets and retains its intent until fresh reconciliation', async () => {
    let generation = 4
    let position = 30
    let status = 'running'
    const snapshot = () => ({
      data: {
        url: `/manifest?generation=${generation}`,
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: `job.${generation}`,
        sessionId: 'owned-session',
        generation,
        revision: generation,
        ready: true,
        position,
        status,
        startTime: 12,
        duration: 180
      }
    })
    let finishFirst!: (value: {
      data: { data: { acceptedGeneration: number } }
    }) => void
    let finishLast!: (value: {
      data: { data: { acceptedGeneration: number } }
    }) => void
    post.mockImplementation(
      (path: string, payload: {
        action?: string
        position?: number
      }) => {
        if (path === '/api/stream/sign') return Promise.resolve(snapshot())
        position = payload.position!
        if (payload.action === 'pause') status = 'paused'
        if (payload.action === 'seek') {
          generation++
          if (position === 45)
            return new Promise((resolve) => {
              finishFirst = resolve
            })
          return new Promise((resolve) => {
            finishLast = resolve
          })
        }
        return Promise.resolve({ data: { data: {} } })
      }
    )
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', {
      configurable: true,
      writable: true,
      value: false
    })
    vi.mocked(video.play).mockImplementation(async () => {
      Object.defineProperty(video, 'paused', { value: false })
    })
    vi.mocked(video.pause).mockImplementation(() => {
      Object.defineProperty(video, 'paused', { value: true })
    })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    // Only seeks the viewer asked for reach the session.
    await act(async () => result.current.seekTo(45))
    Object.defineProperty(video, 'paused', { value: true })
    await act(async () => video.dispatchEvent(new Event('pause')))
    await act(async () => result.current.seekTo(65))
    await act(async () =>
      finishFirst({ data: { data: { acceptedGeneration: 5 } } })
    )
    const commands = () =>
      post.mock.calls.filter((call) => call[1].action).map((call) => call[1])
    expect(commands()).toEqual([
      {
        action: 'seek',
        requestId: expect.any(String),
        position: 45,
        generation: 4
      },
      // The pause stands where the seek in flight is headed.
      { action: 'pause', position: 45 },
      {
        action: 'seek',
        requestId: expect.any(String),
        position: 65,
        generation: 5
      }
    ])
    expect(video.paused).toBe(true)
    await act(async () =>
      finishLast({ data: { data: { acceptedGeneration: 6 } } })
    )
    expect(position).toBe(65)
    expect(status).toBe('paused')
    expect(video.paused).toBe(true)
    unmount()
  })

  it('retains accepted seek authority while its fresh reconciliation is pending', async () => {
    let generation = 4
    let position = 30
    const snapshot = () => ({
      data: {
        url: `/manifest?generation=${generation}`,
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: `job.${generation}`,
        sessionId: 'owned-session',
        generation,
        revision: generation,
        ready: true,
        position,
        status: 'paused',
        startTime: 12,
        duration: 180
      }
    })
    let finishRefresh!: (value: ReturnType<typeof snapshot>) => void
    let finishLast!: (value: {
      data: { data: { acceptedGeneration: number } }
    }) => void
    let refreshes = 0
    post.mockImplementation((path: string, payload: { position?: number }) => {
      if (path === '/api/stream/sign') {
        refreshes++
        if (refreshes === 2)
          return new Promise((resolve) => {
            finishRefresh = resolve
          })
        return Promise.resolve(snapshot())
      }
      position = payload.position!
      generation++
      if (position === 65)
        return new Promise((resolve) => {
          finishLast = resolve
        })
      return Promise.resolve({
        data: { data: { acceptedGeneration: generation } }
      })
    })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    // Only seeks the viewer asked for reach the session.
    await act(async () => result.current.seekTo(45))
    expect(refreshes).toBe(2)
    expect(video.src).toContain('generation=4')
    const committedFirst = snapshot()
    await act(async () => result.current.seekTo(65))
    await act(async () => finishRefresh(committedFirst))
    expect(
      post.mock.calls
        .filter((call) => call[1].action === 'seek')
        .map((call) => call[1])
    ).toEqual([
      {
        action: 'seek',
        requestId: expect.any(String),
        position: 45,
        generation: 4
      },
      {
        action: 'seek',
        requestId: expect.any(String),
        position: 65,
        generation: 5
      }
    ])
    expect(video.src).toContain('generation=4')
    await act(async () =>
      finishLast({ data: { data: { acceptedGeneration: 6 } } })
    )
    expect(video.src).toContain('generation=6')
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(53)
    unmount()
  })

  describe('uncertain seek delivery', () => {
    const initial = (status = 'paused') => ({
      url: '/manifest?generation=4',
      jobIds: ['job'],
      jobId: 'job',
      sessionId: 'owned-session',
      generation: 4,
      revision: 10,
      renditionSet: 'job.4',
      ready: true,
      position: 30,
      startTime: 12,
      duration: 180,
      status
    })
    const outage = (code = 'ERR_NETWORK') =>
      code === '503'
        ? Object.assign(new AxiosError('Unavailable'), {
            response: { status: 503 }
          })
        : new AxiosError('Unavailable', code)
    const mount = async () => {
      const onError = vi.fn()
      const containerRef = { current: document.createElement('div') }
      const hook = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onError
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      return { ...hook, video, onError }
    }
    const cases = ['paused', 'running']
      .flatMap((status) =>
        [false, true].map((accepted) => ({
          status,
          accepted,
          code: 'ERR_NETWORK'
        }))
      )
      .concat(
        ['ECONNABORTED', 'ETIMEDOUT', '503'].map((code) => ({
          status: 'paused',
          accepted: false,
          code
        }))
      )

    it.each(cases)(
      'resends one immutable $status seek after $code (accepted=$accepted)',
      async ({ status, accepted, code }) => {
        let snapshot = initial(status)
        const attempts: Array<Record<string, unknown>> = []
        post.mockImplementation(
          (path: string, payload: Record<string, unknown>) => {
            if (path === '/api/stream/sign')
              return Promise.resolve({ data: { ...snapshot } })
            attempts.push({ ...payload })
            if (attempts.length === 1) {
              if (accepted)
                snapshot = {
                  ...snapshot,
                  generation: 5,
                  revision: 11,
                  position: 120,
                  startTime: 102,
                  renditionSet: 'job.5',
                  url: '/manifest?generation=5'
                }
              return Promise.reject(outage(code))
            }
            snapshot = {
              ...snapshot,
              generation: 5,
              revision: 11,
              position: 120,
              startTime: 102,
              renditionSet: 'job.5',
              url: '/manifest?generation=5'
            }
            return Promise.resolve({
              data: { data: accepted ? {} : { acceptedGeneration: 5 } }
            })
          }
        )
        const player = await mount()
        await act(async () => player.result.current.seekTo(120))
        expect(attempts).toHaveLength(2)
        expect(attempts[0].requestId).toMatch(/^[0-9a-f-]{36}$/)
        expect(attempts[1]).toEqual(attempts[0])
        expect(attempts[0]).toMatchObject({
          action: 'seek',
          requestId: expect.any(String),
          position: 120,
          generation: 4
        })
        expect(player.onError).not.toHaveBeenCalled()
        expect(attachments.at(-1)?.dispose).not.toHaveBeenCalled()
        await act(async () =>
          player.video.dispatchEvent(new Event('loadedmetadata'))
        )
        expect(player.result.current.currentTime).toBe(120)
        expect(player.result.current.pendingSeekPosition).toBeNull()
        if (status === 'paused')
          expect(player.video.play).not.toHaveBeenCalled()
        player.unmount()
      }
    )

    it.each([false, true])(
      'waits for a post-duplicate read before giving the latest unsent seek a fresh generation and UUID (read outage: %s)',
      async (readOutage) => {
        vi.useFakeTimers()
        let snapshot = initial()
        const attempts: Array<Record<string, unknown>> = []
        let rejectFirst!: (error: Error) => void
        let resolveOld!: (value: unknown) => void
        let resolveFresh!: (value: unknown) => void
        let signs = 0
        post.mockImplementation(
          (path: string, payload: Record<string, unknown>) => {
            if (path === '/api/stream/sign') {
              if (++signs === 2)
                return new Promise((resolve) => {
                  resolveOld = resolve
                })
              if (signs === 3 && readOutage)
                return Promise.reject(outage('503'))
              if (signs === (readOutage ? 4 : 3))
                return new Promise((resolve) => {
                  resolveFresh = resolve
                })
              return Promise.resolve({ data: { ...snapshot } })
            }
            attempts.push({ ...payload })
            if (attempts.length === 1)
              return new Promise((_resolve, reject) => {
                rejectFirst = reject
              })
            if (attempts.length === 2)
              return Promise.resolve({ data: { data: {} } })
            snapshot = {
              ...snapshot,
              generation: 6,
              revision: 12,
              position: 140,
              startTime: 122,
              renditionSet: 'job.6',
              url: '/manifest?generation=6'
            }
            return Promise.resolve({
              data: { data: { acceptedGeneration: 6 } }
            })
          }
        )
        const player = await mount()
        await act(async () => player.result.current.seekTo(120))
        const submitted = { ...attempts[0] }
        await act(async () => {
          player.result.current.seekTo(130)
          player.result.current.seekTo(140)
        })
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        snapshot = {
          ...snapshot,
          generation: 5,
          revision: 11,
          position: 120,
          startTime: 102,
          renditionSet: 'job.5',
          url: '/manifest?generation=5'
        }
        await act(async () => rejectFirst(outage()))
        expect(attempts).toHaveLength(2)
        expect(attempts[0]).toEqual(submitted)
        expect(attempts[1]).toEqual(submitted)
        await act(async () =>
          resolveOld({ data: { ...snapshot, generation: 99, revision: 99 } })
        )
        expect(attempts).toHaveLength(2)
        if (readOutage) await act(async () => vi.advanceTimersByTimeAsync(1000))
        await act(async () => resolveFresh({ data: snapshot }))
        expect(attempts).toHaveLength(3)
        expect(attempts[2]).toMatchObject({
          action: 'seek',
          requestId: expect.any(String),
          position: 140,
          generation: 5
        })
        expect(attempts[2].requestId).not.toBe(submitted.requestId)
        await act(async () =>
          player.video.dispatchEvent(new Event('loadedmetadata'))
        )
        expect(player.result.current.currentTime).toBe(140)
        expect(player.onError).not.toHaveBeenCalled()
        player.unmount()
      }
    )

    it('cancels the old tail after two transport failures and coalesces a new gesture until fresh owned state', async () => {
      vi.useFakeTimers()
      let snapshot = initial()
      const attempts: Array<Record<string, unknown>> = []
      let rejectFirst!: (error: Error) => void
      let resolveFresh!: (value: unknown) => void
      let signs = 0
      post.mockImplementation(
        (path: string, payload: Record<string, unknown>) => {
          if (path === '/api/stream/sign') {
            if (++signs === 2) return Promise.reject(outage())
            if (signs === 3)
              return new Promise((resolve) => {
                resolveFresh = resolve
              })
            return Promise.resolve({ data: { ...snapshot } })
          }
          attempts.push({ ...payload })
          if (attempts.length === 1)
            return new Promise((_resolve, reject) => {
              rejectFirst = reject
            })
          if (attempts.length === 2) return Promise.reject(outage())
          snapshot = {
            ...snapshot,
            generation: 5,
            revision: 11,
            position: 170,
            startTime: 152,
            renditionSet: 'job.5',
            url: '/manifest?generation=5'
          }
          return Promise.resolve({ data: { data: { acceptedGeneration: 5 } } })
        }
      )
      const player = await mount()
      await act(async () => {
        player.result.current.seekTo(120)
        player.result.current.seekTo(130)
        player.result.current.seekTo(140)
      })
      await act(async () => rejectFirst(outage()))
      expect(attempts).toHaveLength(2)
      expect(player.onError).not.toHaveBeenCalled()
      await act(async () => {
        player.result.current.seekTo(160)
        player.result.current.seekTo(170)
      })
      expect(attempts).toHaveLength(2)
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => resolveFresh({ data: snapshot }))
      expect(attempts).toHaveLength(3)
      expect(attempts[2]).toMatchObject({ position: 170, generation: 4 })
      expect(attempts[2].requestId).not.toBe(attempts[0].requestId)
      await act(async () =>
        player.video.dispatchEvent(new Event('loadedmetadata'))
      )
      expect(player.result.current.currentTime).toBe(170)
      expect(player.result.current.pendingSeekPosition).toBeNull()
      player.unmount()
    })

    it.each([false, true])(
      'reserves fallback seek delivery before a later pause without coalescing across it (later seek: %s)',
      async (laterSeek) => {
        let snapshot = initial('running')
        const commands: Array<Record<string, unknown>> = []
        let resolveRead!: (value: unknown) => void
        let signs = 0
        post.mockImplementation(
          (path: string, payload: Record<string, unknown>) => {
            if (path === '/api/stream/sign') {
              if (++signs === 2)
                return new Promise((resolve) => {
                  resolveRead = resolve
                })
              return Promise.resolve({ data: { ...snapshot } })
            }
            commands.push({ ...payload })
            if (commands.length <= 2) return Promise.reject(outage())
            if (payload.action === 'pause') {
              snapshot = {
                ...snapshot,
                status: 'paused',
                revision: snapshot.revision + 1
              }
              return Promise.resolve({ data: {} })
            }
            const generation = snapshot.generation + 1
            snapshot = {
              ...snapshot,
              generation,
              revision: snapshot.revision + 1,
              position: Number(payload.position),
              startTime: Number(payload.position) - 18,
              renditionSet: `job.${generation}`,
              url: `/manifest?generation=${generation}`
            }
            return Promise.resolve({
              data: { data: { acceptedGeneration: generation } }
            })
          }
        )
        const player = await mount()
        vi.mocked(player.video.play).mockClear()
        await act(async () => player.result.current.seekTo(120))
        expect(commands).toHaveLength(2)
        expect(signs).toBe(2)
        await act(async () => {
          player.result.current.seekTo(160)
          player.result.current.pause()
          if (laterSeek) player.result.current.seekTo(170)
        })
        expect(commands).toHaveLength(2)
        await act(async () => resolveRead({ data: snapshot }))
        expect(commands.map((item) => [item.action, item.position])).toEqual([
          ['seek', 120],
          ['seek', 120],
          ['seek', 160],
          ['pause', 160],
          ...(laterSeek ? [['seek', 170]] : [])
        ])
        expect(commands[2].generation).toBe(4)
        expect(commands[2].requestId).not.toBe(commands[0].requestId)
        if (laterSeek) {
          expect(commands[4].generation).toBe(5)
          expect(commands[4].requestId).not.toBe(commands[2].requestId)
        }
        await act(async () =>
          player.video.dispatchEvent(new Event('loadedmetadata'))
        )
        expect(player.result.current.currentTime).toBe(laterSeek ? 170 : 160)
        expect(player.result.current.pendingSeekPosition).toBeNull()
        expect(player.video.play).not.toHaveBeenCalled()
        expect(player.onError).not.toHaveBeenCalled()
        player.unmount()
      }
    )

    it('sends nothing for an unfinished native seek during an outage and leaves the element where it went', async () => {
      const attempts: Array<Record<string, unknown>> = []
      post.mockImplementation(
        (path: string, payload: Record<string, unknown>) => {
          if (path === '/api/stream/sign')
            return Promise.resolve({ data: initial() })
          attempts.push({ ...payload })
          return Promise.reject(outage())
        }
      )
      const player = await mount()
      let time = 48
      let seeking = true
      Object.defineProperty(player.video, 'seeking', {
        configurable: true,
        get: () => seeking
      })
      Object.defineProperty(player.video, 'currentTime', {
        configurable: true,
        get: () => time,
        set: (value) => {
          time = value
          seeking = false
          player.video.dispatchEvent(new Event('seeking'))
        }
      })
      await act(async () => player.video.dispatchEvent(new Event('seeking')))
      // A seek the element made by itself is no server seek, so there is no failed delivery to
      // roll back: the element keeps its position, which the next progress report carries.
      expect(attempts).toEqual([])
      expect(player.video.currentTime).toBe(48)
      expect(player.result.current.pendingSeekPosition).toBeNull()
      expect(player.onError).not.toHaveBeenCalled()
      expect(attachments[0].dispose).not.toHaveBeenCalled()
      player.unmount()
    })

    it('observes a late committed generation after fallback without claiming the failed request stopped or sending again', async () => {
      vi.useFakeTimers()
      let snapshot = initial()
      const attempts: Array<Record<string, unknown>> = []
      post.mockImplementation(
        (path: string, payload: Record<string, unknown>) => {
          if (path === '/api/stream/sign')
            return Promise.resolve({ data: { ...snapshot } })
          attempts.push({ ...payload })
          return Promise.reject(outage())
        }
      )
      const player = await mount()
      await act(async () => player.result.current.seekTo(120))
      expect(player.result.current.currentTime).toBe(30)
      expect(player.result.current.pendingSeekPosition).toBeNull()
      expect(attachments[0].dispose).not.toHaveBeenCalled()
      snapshot = {
        ...snapshot,
        generation: 5,
        revision: 11,
        position: 120,
        startTime: 102,
        renditionSet: 'job.5',
        url: '/manifest?generation=5'
      }
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () =>
        player.video.dispatchEvent(new Event('loadedmetadata'))
      )
      expect(player.result.current.currentTime).toBe(120)
      expect(attempts).toHaveLength(2)
      expect(attempts[1]).toEqual(attempts[0])
      expect(player.onError).not.toHaveBeenCalled()
      player.unmount()
    })

    it('does not move an unfinished native seek when restore events arrive during an outage', async () => {
      const attempts: Array<Record<string, unknown>> = []
      post.mockImplementation(
        (path: string, payload: Record<string, unknown>) => {
          if (path === '/api/stream/sign')
            return Promise.resolve({ data: initial() })
          attempts.push({ ...payload })
          return Promise.reject(outage())
        }
      )
      const player = await mount()
      let time = 48
      let seeking = true
      const assign = vi.fn((value: number) => {
        time = value
      })
      Object.defineProperty(player.video, 'seeking', {
        configurable: true,
        get: () => seeking
      })
      Object.defineProperty(player.video, 'currentTime', {
        configurable: true,
        get: () => time,
        set: assign
      })
      await act(async () => player.video.dispatchEvent(new Event('seeking')))
      await act(async () => {
        for (const event of ['progress', 'canplay', 'loadeddata'])
          player.video.dispatchEvent(new Event(event))
      })
      seeking = false
      await act(async () => player.video.dispatchEvent(new Event('seeked')))
      // A seek the element made by itself is no server seek: nothing is sent, nothing rolls back.
      expect(assign).not.toHaveBeenCalled()
      expect(time).toBe(48)
      expect(player.onError).not.toHaveBeenCalled()
      expect(attempts).toEqual([])
      player.unmount()
    })

    it.each(['unmounted', 'owner replaced', 'terminal'])(
      'fences the resend after the player is %s',
      async (outcome) => {
        vi.useFakeTimers()
        let snapshot = initial()
        const attempts: Array<Record<string, unknown>> = []
        let rejectFirst!: (error: Error) => void
        post.mockImplementation(
          (path: string, payload: Record<string, unknown>) => {
            if (path === '/api/stream/sign')
              return Promise.resolve({ data: { ...snapshot } })
            attempts.push({ ...payload })
            return new Promise((_resolve, reject) => {
              rejectFirst = reject
            })
          }
        )
        const player = await mount()
        await act(async () => player.result.current.seekTo(120))
        if (outcome === 'unmounted') player.unmount()
        else if (outcome === 'terminal') {
          post.mockRejectedValueOnce(
            Object.assign(new AxiosError('Refused'), {
              response: { status: 403 }
            })
          )
          await act(async () => vi.advanceTimersByTimeAsync(1000))
        } else {
          snapshot = {
            ...snapshot,
            jobIds: ['replacement-job'],
            jobId: 'replacement-job',
            sessionId: 'replacement-session',
            renditionSet: 'replacement.4'
          }
          await act(async () => vi.advanceTimersByTimeAsync(1000))
        }
        await act(async () => rejectFirst(outage()))
        expect(attempts).toHaveLength(1)
        if (outcome === 'owner replaced')
          expect(attachments[1].dispose).not.toHaveBeenCalled()
        if (outcome !== 'unmounted') player.unmount()
      }
    )

    it.each(
      ['first', 'retry'].flatMap((stage) =>
        [false, true].map((success) => ({ stage, success }))
      )
    )(
      'lets canonical cancellation supersede a held $stage seek (successful completion=$success)',
      async ({ stage, success }) => {
        vi.useFakeTimers()
        let cancelled = false
        const attempts: Array<Record<string, unknown>> = []
        let rejectHeld!: (error: Error) => void
        let resolveHeld!: (value: unknown) => void
        post.mockImplementation(
          (path: string, payload: Record<string, unknown>) => {
            if (path === '/api/stream/sign')
              return Promise.resolve({
                data: cancelled
                  ? {
                      ...initial(),
                      ready: false,
                      status: 'cancelled',
                      revision: 11,
                      url: null,
                      startTime: null,
                      duration: null,
                      renditionSet: ''
                    }
                  : initial()
              })
            attempts.push({ ...payload })
            if (stage === 'retry' && attempts.length === 1)
              return Promise.reject(outage())
            return new Promise((resolve, reject) => {
              resolveHeld = resolve
              rejectHeld = reject
            })
          }
        )
        const player = await mount()
        await act(async () => {
          player.result.current.seekTo(120)
          player.result.current.seekTo(140)
        })
        expect(attempts).toHaveLength(stage === 'first' ? 1 : 2)
        cancelled = true
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        expect(player.result.current.state).toBe('ended')
        expect(player.result.current.pendingSeekPosition).toBeNull()
        const count = post.mock.calls.length
        await act(async () => {
          if (success)
            resolveHeld({ data: { data: { acceptedGeneration: 5 } } })
          else rejectHeld(outage())
        })
        expect(attempts).toHaveLength(stage === 'first' ? 1 : 2)
        expect(post).toHaveBeenCalledTimes(count)
        expect(player.result.current.state).toBe('ended')
        expect(player.onError).not.toHaveBeenCalled()
        player.unmount()
      }
    )

    it.each(['403', 'ERR_BAD_OPTION', 'unrelated'])(
      'ignores a stale retry failure after replacement media has advanced: %s',
      async (kind) => {
        vi.useFakeTimers()
        let snapshot = initial()
        const attempts: Array<Record<string, unknown>> = []
        let rejectRetry!: (error: Error) => void
        post.mockImplementation(
          (path: string, payload: Record<string, unknown>) => {
            if (path === '/api/stream/sign')
              return Promise.resolve({ data: { ...snapshot } })
            attempts.push({ ...payload })
            if (attempts.length === 1) return Promise.reject(outage())
            return new Promise((_resolve, reject) => {
              rejectRetry = reject
            })
          }
        )
        const player = await mount()
        await act(async () => player.result.current.seekTo(120))
        expect(attempts).toHaveLength(2)
        snapshot = {
          ...snapshot,
          jobIds: ['replacement-job'],
          jobId: 'replacement-job',
          sessionId: 'replacement-session',
          renditionSet: 'replacement.4',
          url: '/replacement-manifest'
        }
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        await act(async () =>
          player.video.dispatchEvent(new Event('loadedmetadata'))
        )
        player.video.currentTime = 25
        await act(async () =>
          player.video.dispatchEvent(new Event('timeupdate'))
        )
        expect(player.result.current.currentTime).toBe(37)
        const failure =
          kind === '403'
            ? Object.assign(new AxiosError('Refused'), {
                response: { status: 403 }
              })
            : kind === 'unrelated'
              ? new Error('Old operation failed')
              : new AxiosError('Invalid', kind)
        await act(async () => rejectRetry(failure))
        expect(player.video.currentTime).toBe(25)
        expect(player.result.current.currentTime).toBe(37)
        expect(attachments[1].dispose).not.toHaveBeenCalled()
        expect(player.onError).not.toHaveBeenCalled()
        expect(attempts).toHaveLength(2)
        player.unmount()
      }
    )

    it.each(
      ['rebase', 'fallback'].flatMap((mode) =>
        ['unmounted', 'owner replaced', 'terminal'].map((outcome) => ({
          mode,
          outcome
        }))
      )
    )(
      'releases the waiting $mode barrier after $outcome without sending its queued target',
      async ({ mode, outcome }) => {
        vi.useFakeTimers()
        let snapshot = initial()
        const attempts: Array<Record<string, unknown>> = []
        let resolveRead!: (value: unknown) => void
        let signs = 0
        post.mockImplementation(
          (path: string, payload: Record<string, unknown>) => {
            if (path === '/api/stream/sign') {
              if (++signs === 2)
                return new Promise((resolve) => {
                  resolveRead = resolve
                })
              return Promise.resolve({ data: { ...snapshot } })
            }
            attempts.push({ ...payload })
            if (attempts.length === 1 || mode === 'fallback')
              return Promise.reject(outage())
            return Promise.resolve({ data: { data: {} } })
          }
        )
        const player = await mount()
        await act(async () => player.result.current.seekTo(120))
        expect(signs).toBe(2)
        expect(attempts).toHaveLength(2)
        await act(async () => player.result.current.seekTo(140))
        if (outcome === 'unmounted') player.unmount()
        else if (outcome === 'terminal') {
          post.mockRejectedValueOnce(
            Object.assign(new AxiosError('Refused'), {
              response: { status: 403 }
            })
          )
          await act(async () => vi.advanceTimersByTimeAsync(1000))
        } else {
          snapshot = {
            ...snapshot,
            jobIds: ['replacement-job'],
            jobId: 'replacement-job',
            sessionId: 'replacement-session',
            renditionSet: 'replacement.4'
          }
          await act(async () => vi.advanceTimersByTimeAsync(1000))
          await act(async () =>
            player.video.dispatchEvent(new Event('loadedmetadata'))
          )
        }
        const count = post.mock.calls.length
        await act(async () =>
          resolveRead({
            data: { ...initial(), generation: 5, revision: 11, position: 120 }
          })
        )
        expect(attempts).toHaveLength(2)
        if (outcome === 'owner replaced') {
          expect(attachments).toHaveLength(2)
          expect(attachments[1].dispose).not.toHaveBeenCalled()
          expect(player.onError).not.toHaveBeenCalled()
        } else {
          await act(async () => vi.advanceTimersByTimeAsync(1000))
          expect(post).toHaveBeenCalledTimes(count)
          expect(player.onError).toHaveBeenCalledTimes(
            outcome === 'terminal' ? 1 : 0
          )
        }
        if (outcome !== 'unmounted') player.unmount()
      }
    )

    it('does not submit a queued first target after its owner has been replaced', async () => {
      vi.useFakeTimers()
      let snapshot = initial('running')
      const attempts: Array<Record<string, unknown>> = []
      let finishProgress!: (value: unknown) => void
      post.mockImplementation(
        (path: string, payload: Record<string, unknown>) => {
          if (path === '/api/stream/sign')
            return Promise.resolve({ data: { ...snapshot } })
          if (payload.action === 'progress')
            return new Promise((resolve) => {
              finishProgress = resolve
            })
          attempts.push({ ...payload })
          return Promise.resolve({ data: { data: { acceptedGeneration: 5 } } })
        }
      )
      const player = await mount()
      Object.defineProperty(player.video, 'paused', {
        configurable: true,
        value: false
      })
      player.video.currentTime = 20
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => player.result.current.seekTo(120))
      snapshot = {
        ...snapshot,
        jobIds: ['replacement-job'],
        jobId: 'replacement-job',
        sessionId: 'replacement-session',
        renditionSet: 'replacement.4',
        status: 'paused'
      }
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => finishProgress({ data: {} }))
      expect(attempts).toHaveLength(0)
      expect(attachments[1].dispose).not.toHaveBeenCalled()
      expect(player.onError).not.toHaveBeenCalled()
      player.unmount()
    })

    it('keeps a status command between seek groups while the predecessor duplicate is reconciled', async () => {
      let snapshot = initial('running')
      const commands: Array<Record<string, unknown>> = []
      let rejectFirst!: (error: Error) => void
      let seeks = 0
      post.mockImplementation(
        (path: string, payload: Record<string, unknown>) => {
          if (path === '/api/stream/sign')
            return Promise.resolve({ data: { ...snapshot } })
          commands.push({ ...payload })
          if (payload.action === 'pause') {
            snapshot = {
              ...snapshot,
              status: 'paused',
              revision: snapshot.revision + 1
            }
            return Promise.resolve({ data: {} })
          }
          if (++seeks === 1)
            return new Promise((_resolve, reject) => {
              rejectFirst = reject
            })
          if (seeks === 2) return Promise.resolve({ data: { data: {} } })
          const generation = snapshot.generation + 1
          snapshot = {
            ...snapshot,
            generation,
            revision: snapshot.revision + 1,
            position: Number(payload.position),
            startTime: Number(payload.position) - 18,
            renditionSet: `job.${generation}`,
            url: `/manifest?generation=${generation}`
          }
          return Promise.resolve({
            data: { data: { acceptedGeneration: generation } }
          })
        }
      )
      const player = await mount()
      vi.mocked(player.video.play).mockClear()
      await act(async () => {
        player.result.current.seekTo(120)
        player.result.current.seekTo(130)
        player.result.current.pause()
        player.result.current.seekTo(140)
      })
      snapshot = {
        ...snapshot,
        generation: 5,
        revision: 11,
        position: 120,
        startTime: 102,
        renditionSet: 'job.5',
        url: '/manifest?generation=5'
      }
      await act(async () => rejectFirst(outage()))
      expect(commands.map((item) => [item.action, item.position])).toEqual([
        ['seek', 120],
        ['seek', 120],
        ['seek', 130],
        ['pause', 130],
        ['seek', 140]
      ])
      expect(commands[0]).toEqual(commands[1])
      expect(commands[2].generation).toBe(5)
      expect(commands[4].generation).toBe(6)
      await act(async () =>
        player.video.dispatchEvent(new Event('loadedmetadata'))
      )
      expect(player.result.current.currentTime).toBe(140)
      expect(player.video.play).not.toHaveBeenCalled()
      expect(player.onError).not.toHaveBeenCalled()
      player.unmount()
    })

    it.each(['ERR_BAD_OPTION', 'ERR_BAD_REQUEST', 'canceled', '403'])(
      'does not resend a seek after %s',
      async (kind) => {
        const attempts: Array<Record<string, unknown>> = []
        const failure =
          kind === '403'
            ? Object.assign(new AxiosError('Refused'), {
                response: { status: 403 }
              })
            : kind === 'canceled'
              ? new CanceledError('Canceled')
              : new AxiosError('Invalid', kind)
        post.mockImplementation(
          (path: string, payload: Record<string, unknown>) => {
            if (path === '/api/stream/sign')
              return Promise.resolve({ data: initial() })
            attempts.push({ ...payload })
            return Promise.reject(failure)
          }
        )
        const player = await mount()
        await act(async () => player.result.current.seekTo(120))
        expect(attempts).toHaveLength(1)
        expect(player.onError).toHaveBeenCalledOnce()
        player.unmount()
      }
    )
  })

  it('fences explicit source seek intent with the attached generation', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'job.4',
        sessionId: 'owned-session',
        generation: 4,
        revision: 8,
        ready: true,
        position: 0,
        status: 'paused',
        startTime: 0,
        duration: 180
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => result.current.seekTo(60))
    expect(post).toHaveBeenCalledWith(
      '/api/transcode/sessions/owned-session/position',
      {
        position: 60,
        action: 'seek',
        requestId: expect.any(String),
        generation: 4
      },
      { signal: expect.any(AbortSignal), timeout: 5000 }
    )
    unmount()
  })

  it('restores a global seek on the generation local timeline and reports global progress', async () => {
    vi.useFakeTimers()
    post.mockImplementation(async (path: string) =>
      path === '/api/stream/sign'
        ? {
            data: {
              url: '/manifest?generation=3',
              jobIds: ['job'],
              jobId: 'job',
              renditionSet: 'set',
              sessionId: 'owned-session',
              generation: 3,
              revision: 5,
              ready: true,
              position: 180,
              status: 'running',
              startTime: 162,
              duration: 600
            }
          }
        : { data: {} }
    )
    const timeUpdate = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({
        videoId: 'video',
        containerRef,
        autoPlay: true,
        onTimeUpdate: timeUpdate
      })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(18)
    video.currentTime = 30
    await act(async () => video.dispatchEvent(new Event('timeupdate')))
    expect(result.current.currentTime).toBe(192)
    expect(result.current.duration).toBe(600)
    expect(timeUpdate).toHaveBeenLastCalledWith(192, 600)
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(
      post.mock.calls.find((call) => call[1].action === 'progress')?.[1]
        .position
    ).toBe(192)
    unmount()
  })

  it.each([0, 180])(
    'keeps paused restoration authoritative when the native duration is %s and its seek clamps',
    async (initialDuration) => {
      post.mockResolvedValue({
        data: {
          url: '/manifest',
          jobIds: ['job'],
          jobId: 'job',
          renditionSet: 'set',
          sessionId: 'owned-session',
          generation: 4,
          revision: 8,
          ready: true,
          position: 30,
          status: 'paused',
          startTime: 12,
          duration: 180
        }
      })
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      let nativeTime = 0
      let availableDuration = initialDuration
      let mediaAvailable = false
      const setTime = vi.fn((value: number) => {
        nativeTime = mediaAvailable ? value : 0
      })
      Object.defineProperty(video, 'currentTime', {
        configurable: true,
        get: () => nativeTime,
        set: setTime
      })
      Object.defineProperty(video, 'duration', {
        configurable: true,
        get: () => availableDuration
      })
      Object.defineProperty(video, 'seekable', {
        configurable: true,
        get: () => ({
          length: availableDuration > 0 ? 1 : 0,
          start: () => 0,
          end: () => availableDuration
        })
      })
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      await act(async () => video.dispatchEvent(new Event('seeked')))
      expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
      expect(setTime).toHaveBeenCalledTimes(initialDuration === 0 ? 0 : 1)
      expect(nativeTime).toBe(0)
      availableDuration = 180
      mediaAvailable = true
      await act(async () => video.dispatchEvent(new Event('durationchange')))
      expect(nativeTime).toBe(18)
      expect(video.pause).toHaveBeenCalled()
      await act(async () => video.dispatchEvent(new Event('seeked')))
      expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
      // A seek the element makes by itself after the restore sends nothing; one the viewer asks for does.
      nativeTime = 20
      await act(async () => {
        video.dispatchEvent(new Event('seeking'))
        video.dispatchEvent(new Event('seeked'))
      })
      expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
      await act(async () => result.current.seekTo(32))
      expect(post).toHaveBeenCalledWith(
        '/api/transcode/sessions/owned-session/position',
        {
          position: 32,
          action: 'seek',
          requestId: expect.any(String),
          generation: 4
        },
        { signal: expect.any(AbortSignal), timeout: 5000 }
      )
      unmount()
    }
  )

  it('ignores old media seek completion while the committed generation is preparing', async () => {
    vi.useFakeTimers()
    const initial = {
      url: '/manifest',
      jobIds: ['job'],
      jobId: 'job',
      renditionSet: 'set',
      sessionId: 'owned-session',
      generation: 1,
      revision: 1,
      ready: true,
      position: 0,
      status: 'running',
      startTime: 0,
      duration: 180
    }
    post
      .mockResolvedValueOnce({ data: initial })
      .mockResolvedValue({
        data: {
          ...initial,
          generation: 2,
          revision: 3,
          ready: false,
          position: 30,
          status: 'paused',
          startTime: null,
          duration: null,
          url: null,
          renditionSet: ''
        }
      })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    await act(async () => video.dispatchEvent(new Event('seeked')))
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    unmount()
  })

  it('commits an explicit user seek while native restoration is waiting for media', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 4,
        revision: 8,
        ready: true,
        position: 30,
        status: 'paused',
        startTime: 12,
        duration: 180
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'duration', { configurable: true, value: 0 })
    Object.defineProperty(video, 'seekable', {
      configurable: true,
      value: { length: 0, start: () => 0, end: () => 0 }
    })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => result.current.seekTo(60))
    expect(post).toHaveBeenCalledWith(
      '/api/transcode/sessions/owned-session/position',
      {
        position: 60,
        action: 'seek',
        requestId: expect.any(String),
        generation: 4
      },
      { signal: expect.any(AbortSignal), timeout: 5000 }
    )
    unmount()
  })

  it('waits for metadata and a known native timeline before restoring a nonzero cursor', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation: 4,
        revision: 8,
        ready: true,
        position: 30,
        status: 'paused',
        startTime: 12,
        duration: 180
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    let duration = Number.NaN
    let ready = HTMLMediaElement.HAVE_NOTHING
    let nativeTime = 0
    const setTime = vi.fn((value: number) => {
      nativeTime = value
    })
    Object.defineProperty(video, 'currentTime', {
      configurable: true,
      get: () => nativeTime,
      set: setTime
    })
    Object.defineProperty(video, 'duration', {
      configurable: true,
      get: () => duration
    })
    Object.defineProperty(video, 'seekable', {
      configurable: true,
      get: () => ({
        length: Number.isFinite(duration) ? 1 : 0,
        start: () => 0,
        end: () => duration
      })
    })
    Object.defineProperty(video, 'readyState', {
      configurable: true,
      get: () => ready
    })
    await act(async () => video.dispatchEvent(new Event('progress')))
    expect(setTime).not.toHaveBeenCalled()
    ready = HTMLMediaElement.HAVE_METADATA
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(setTime).not.toHaveBeenCalled()
    duration = 180
    await act(async () => video.dispatchEvent(new Event('durationchange')))
    expect(setTime).toHaveBeenCalledExactlyOnceWith(18)
    unmount()
  })

  it('keeps a backward seek authoritative through pending and claimed generations', async () => {
    vi.useFakeTimers()
    const snapshot = (generation: number, position: number, ready = true) => ({
      data: {
        url: `/manifest?generation=${generation}`,
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'set',
        sessionId: 'owned-session',
        generation,
        revision: generation,
        ready,
        position,
        status: 'paused',
        startTime: ready ? (generation === 1 ? 0 : 42) : null,
        duration: ready ? 1200 : null
      }
    })
    post
      .mockResolvedValueOnce(snapshot(1, 600))
      .mockResolvedValueOnce(snapshot(2, 60, false))
      .mockResolvedValueOnce(snapshot(3, 60))
      .mockResolvedValueOnce(snapshot(4, 60, false))
      .mockResolvedValueOnce(snapshot(5, 60))
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(600)
    await act(async () => vi.advanceTimersByTimeAsync(4000))
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(18)
    unmount()
  })

  it('keeps an unchanged committed paused cursor authoritative over an advanced old media clock', async () => {
    vi.useFakeTimers()
    const initial = {
      url: '/manifest',
      jobIds: ['job'],
      jobId: 'job',
      renditionSet: 'first',
      sessionId: 'owned-session',
      generation: 1,
      revision: 1,
      ready: true,
      position: 30,
      status: 'running',
      startTime: 0,
      duration: 180
    }
    let committed: Omit<typeof initial, 'url' | 'startTime' | 'duration'> & {
      url: string | null
      startTime: number | null
      duration: number | null
    } = initial
    post.mockImplementation(async (path: string) => ({
      data: path === '/api/stream/sign' ? { ...committed } : {}
    }))
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => video.dispatchEvent(new Event('seeked')))
    video.currentTime = 33.246624
    vi.mocked(video.pause).mockClear()
    committed = {
      ...committed,
      generation: 2,
      revision: 3,
      status: 'paused',
      ready: false,
      renditionSet: '',
      url: null,
      startTime: null,
      duration: null
    }
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.pause).toHaveBeenCalled()
    committed = {
      ...committed,
      generation: 3,
      ready: true,
      renditionSet: 'recovered',
      url: '/recovered',
      startTime: 12,
      duration: 180
    }
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(18)
    await act(async () => {
      video.dispatchEvent(new Event('seeked'))
      video.dispatchEvent(new Event('seeked'))
    })
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    unmount()
  })

  it('keeps a rapid resume queued while the preceding pause is committing', async () => {
    const snapshot = {
      url: '/manifest',
      jobIds: ['job'],
      jobId: 'job',
      renditionSet: 'set',
      sessionId: 'owned-session',
      generation: 1,
      revision: 1,
      ready: true,
      position: 0,
      status: 'running',
      startTime: 0,
      duration: 100
    }
    let commitPause!: () => void
    post.mockImplementation((path: string, payload: { action?: string }) => {
      if (path === '/api/stream/sign')
        return Promise.resolve({ data: { ...snapshot } })
      if (payload.action === 'pause')
        return new Promise((resolve) => {
          commitPause = () => {
            snapshot.status = 'paused'
            snapshot.revision++
            resolve({ data: {} })
          }
        })
      if (payload.action === 'resume') {
        snapshot.status = 'running'
        snapshot.revision++
      }
      return Promise.resolve({ data: {} })
    })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    Object.defineProperty(video, 'paused', { configurable: true, value: true })
    await act(async () => video.dispatchEvent(new Event('pause')))
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    await act(async () => video.dispatchEvent(new Event('play')))
    await act(async () => commitPause())
    expect(
      post.mock.calls
        .filter((call) => call[1].action)
        .map((call) => call[1].action)
    ).toEqual(['pause', 'resume'])
    unmount()
  })

  it.each([
    ['running', 'paused'],
    ['paused', 'running']
  ])(
    'applies the latest %s to %s control when metadata arrives',
    async (initial, latest) => {
      vi.useFakeTimers()
      const snapshot = (status: string, revision: number) => ({
        data: {
          url: '/manifest',
          jobIds: ['job'],
          jobId: 'job',
          renditionSet: 'set',
          sessionId: 'owned-session',
          generation: 1,
          revision,
          ready: true,
          position: 0,
          status,
          startTime: 0,
          duration: 100
        }
      })
      post
        .mockResolvedValueOnce(snapshot(initial, 1))
        .mockResolvedValue(snapshot(latest, 2))
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      Object.defineProperty(video, 'paused', {
        configurable: true,
        writable: true,
        value: initial === 'paused'
      })
      vi.mocked(video.play).mockImplementation(async () => {
        Object.defineProperty(video, 'paused', { value: false })
      })
      vi.mocked(video.pause).mockImplementation(() => {
        Object.defineProperty(video, 'paused', { value: true })
      })
      await act(async () =>
        video.dispatchEvent(new Event(initial === 'paused' ? 'pause' : 'play'))
      )
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(video.paused).toBe(latest === 'paused')
      await act(async () =>
        video.dispatchEvent(new Event(latest === 'running' ? 'pause' : 'play'))
      )
      expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
      unmount()
    }
  )

  it('does not restore playback after a control response arrives past destroy', async () => {
    let finishPause!: (value: { data: object }) => void
    post.mockImplementation((path: string) =>
      path === '/api/stream/sign'
        ? Promise.resolve({
            data: {
              url: '/manifest',
              jobIds: ['job'],
              jobId: 'job',
              renditionSet: 'set',
              sessionId: 'owned-session',
              generation: 1,
              revision: 1,
              ready: true,
              position: 0,
              status: 'running',
              startTime: 0,
              duration: 100
            }
          })
        : new Promise((resolve) => {
            finishPause = resolve
          })
    )
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('pause')))
    act(() => result.current.destroy())
    vi.mocked(video.play).mockClear()
    await act(async () => finishPause({ data: {} }))
    expect(video.play).not.toHaveBeenCalled()
    unmount()
  })

  it('does not treat an in-flight programmatic restoration as native seek intent', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        sessionId: 'owned-session',
        generation: 4,
        revision: 11,
        ready: true,
        position: 33,
        status: 'paused',
        startTime: 12,
        duration: 180,
        renditionSet: 'job.4'
      }
    })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    let nativeTime = 0
    let seeking = false
    Object.defineProperty(video, 'currentTime', {
      configurable: true,
      get: () => nativeTime,
      set: (value: number) => {
        nativeTime = value
        seeking = true
      }
    })
    Object.defineProperty(video, 'seeking', {
      configurable: true,
      get: () => seeking
    })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(nativeTime).toBe(21)
    expect(seeking).toBe(true)
    await act(async () => video.dispatchEvent(new Event('seeking')))
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    seeking = false
    await act(async () => video.dispatchEvent(new Event('seeked')))
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    unmount()
  })

  it('sends no seek for a paused native seek, before or after decoding completes, and submits a paused user seek once', async () => {
    const snapshot = {
      url: '/manifest',
      jobIds: ['job'],
      jobId: 'job',
      sessionId: 'owned-session',
      generation: 4,
      revision: 11,
      ready: true,
      position: 33,
      status: 'paused',
      startTime: 12,
      duration: 180,
      renditionSet: 'job.4'
    }
    post.mockImplementation((path: string) =>
      path === '/api/stream/sign'
        ? Promise.resolve({ data: snapshot })
        : new Promise(() => {})
    )
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => video.dispatchEvent(new Event('seeking')))
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    // A seek the element makes by itself would restart the encoders as a server seek; the session
    // hears of its cursor through later reports instead, neither while it decodes nor once it is done.
    video.currentTime = 23
    Object.defineProperty(video, 'seeking', {
      configurable: true,
      writable: true,
      value: true
    })
    await act(async () => video.dispatchEvent(new Event('seeking')))
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    Object.defineProperty(video, 'seeking', { value: false })
    await act(async () => video.dispatchEvent(new Event('seeked')))
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    // A seek the viewer asks for goes out at once, without waiting for the element.
    await act(async () => result.current.seekTo(35))
    expect(post).toHaveBeenCalledWith(
      '/api/transcode/sessions/owned-session/position',
      {
        position: 35,
        action: 'seek',
        requestId: expect.any(String),
        generation: 4
      },
      { signal: expect.any(AbortSignal), timeout: 5000 }
    )
    expect(
      post.mock.calls.filter((call) => call[1].action === 'seek')
    ).toHaveLength(1)
    unmount()
  })

  it('keeps a native seek out of the session when sibling renditions arrive before seeked', async () => {
    vi.useFakeTimers()
    const snapshot = (renditionSet: string) => ({
      data: {
        url: `/manifest?set=${renditionSet}`,
        jobId: 'job',
        sessionId: 'owned-session',
        generation: 4,
        revision: 11,
        ready: true,
        position: 33,
        status: 'paused',
        startTime: 12,
        duration: 180,
        renditionSet
      }
    })
    post
      .mockResolvedValueOnce(snapshot('job.4'))
      .mockResolvedValue(snapshot('job.4,sibling.3'))
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    Object.defineProperty(video, 'seeking', {
      configurable: true,
      writable: true,
      value: true
    })
    video.currentTime = 23
    await act(async () => video.dispatchEvent(new Event('seeking')))
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).not.toContain('sibling.3')
    Object.defineProperty(video, 'seeking', { value: false })
    await act(async () => video.dispatchEvent(new Event('seeked')))
    // A seek the element made by itself is no server seek: the session hears of its cursor through
    // the next progress report.
    expect(post.mock.calls.filter((call) => call[1].action === 'seek')).toEqual(
      []
    )
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).toContain('sibling.3')
    unmount()
  })

  it.each([
    { generation: 5, revision: 11, status: 'paused' },
    { generation: 4, revision: 12, status: 'running' }
  ])(
    'applies committed generation $generation revision $revision while native seeking',
    async (committed) => {
      vi.useFakeTimers()
      const initial = {
        url: '/manifest?set=job.4',
        jobIds: ['job'],
        jobId: 'job',
        sessionId: 'owned-session',
        generation: 4,
        revision: 11,
        ready: true,
        position: 33,
        status: 'paused',
        startTime: 12,
        duration: 180,
        renditionSet: 'job.4'
      }
      post.mockResolvedValueOnce({ data: initial }).mockResolvedValue({
        data: {
          ...initial,
          ...committed,
          position: 42,
          renditionSet: `job.${committed.generation},sibling.3`,
          url: `/manifest?set=job.${committed.generation},sibling.3`
        }
      })
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      Object.defineProperty(video, 'seeking', {
        configurable: true,
        writable: true,
        value: true
      })
      video.currentTime = 23
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(video.src).toContain('sibling.3')
      Object.defineProperty(video, 'seeking', { value: false })
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(video.currentTime).toBe(30)
      await act(async () => {
        video.dispatchEvent(new Event('seeking'))
        video.dispatchEvent(new Event('seeked'))
      })
      expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
      unmount()
    }
  )

  it('attaches a prepared replacement while the retired native source is still seeking', async () => {
    vi.useFakeTimers()
    const initial = {
      url: '/manifest?generation=4',
      jobIds: ['job'],
      jobId: 'job',
      sessionId: 'owned-session',
      generation: 4,
      revision: 11,
      ready: true,
      position: 33,
      status: 'paused',
      startTime: 12,
      duration: 180,
      renditionSet: 'job.4'
    }
    post
      .mockResolvedValueOnce({ data: initial })
      .mockResolvedValueOnce({
        data: {
          ...initial,
          generation: 5,
          revision: 12,
          position: 42,
          ready: false,
          url: null,
          startTime: null,
          duration: null,
          renditionSet: ''
        }
      })
      .mockResolvedValue({
        data: {
          ...initial,
          generation: 5,
          revision: 12,
          position: 42,
          url: '/manifest?generation=5',
          startTime: 24,
          renditionSet: 'job.5,sibling.3'
        }
      })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    Object.defineProperty(video, 'seeking', {
      configurable: true,
      writable: true,
      value: true
    })
    video.currentTime = 30
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).toContain('generation=4')
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).toContain('generation=5')
    Object.defineProperty(video, 'seeking', { value: false })
    video.currentTime = 0
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(18)
    await act(async () => {
      video.dispatchEvent(new Event('seeking'))
      video.dispatchEvent(new Event('seeked'))
    })
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    unmount()
  })

  it('reloads a changed rendition set while preserving the attached cursor and pause state', async () => {
    vi.useFakeTimers()
    const snapshot = (renditionSet: string) => ({
      data: {
        url: `/manifest?set=${renditionSet}`,
        jobId: 'job',
        sessionId: 'owned-session',
        generation: 1,
        revision: 5,
        ready: true,
        position: 60,
        status: 'paused',
        startTime: 42,
        duration: 600,
        renditionSet
      }
    })
    post
      .mockResolvedValueOnce(snapshot('primary.1'))
      .mockResolvedValueOnce(snapshot('primary.1,sibling.4'))
      .mockResolvedValue(snapshot('primary.1,sibling.4,third.7'))
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    // A replaced source has no metadata until its element loads it again. The player also restores
    // on its one-second tick once the element has metadata, so the element's state is modelled.
    let metadata = true
    Object.defineProperty(video, 'readyState', {
      configurable: true,
      get: () =>
        metadata
          ? HTMLMediaElement.HAVE_METADATA
          : HTMLMediaElement.HAVE_NOTHING
    })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    video.currentTime = 30
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).toContain('sibling.4')
    metadata = false
    video.currentTime = 0
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).not.toContain('third.7')
    metadata = true
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(30)
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    expect(video.src).toContain('third.7')
    expect(video.play).not.toHaveBeenCalled()
    unmount()
  })

  it.each([
    ['running', 'pause'],
    ['paused', 'resume']
  ])(
    'reconciles rejected %s to %s intent with a committed generation',
    async (committed, action) => {
      vi.useFakeTimers()
      let generation = 1
      post.mockImplementation((path: string) =>
        path === '/api/stream/sign'
          ? Promise.resolve({
              data: {
                url: `/manifest?generation=${generation}`,
                jobIds: ['job'],
                jobId: 'job',
                renditionSet: `job.${generation}`,
                sessionId: 'owned-session',
                generation,
                revision: generation,
                ready: true,
                position: 0,
                status: committed,
                startTime: 0,
                duration: 100
              }
            })
          : Promise.reject(new Error('Control rejected'))
      )
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      Object.defineProperty(video, 'paused', {
        configurable: true,
        writable: true,
        value: committed === 'paused'
      })
      vi.mocked(video.play).mockImplementation(async () => {
        Object.defineProperty(video, 'paused', { value: false })
      })
      vi.mocked(video.pause).mockImplementation(() => {
        Object.defineProperty(video, 'paused', { value: true })
      })
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      Object.defineProperty(video, 'paused', { value: action === 'pause' })
      await act(async () =>
        video.dispatchEvent(new Event(action === 'pause' ? 'pause' : 'play'))
      )
      generation = 2
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(video.paused).toBe(committed === 'paused')
      unmount()
    }
  )

  it('does not discard a newer pause when an older resume is rejected', async () => {
    vi.useFakeTimers()
    let generation = 1
    let rejectResume!: (error: Error) => void
    post.mockImplementation((path: string, payload: { action?: string }) => {
      if (path === '/api/stream/sign')
        return Promise.resolve({
          data: {
            url: `/manifest?generation=${generation}`,
            jobIds: ['job'],
            jobId: 'job',
            renditionSet: `job.${generation}`,
            sessionId: 'owned-session',
            generation,
            revision: generation,
            ready: true,
            position: 0,
            status: generation === 1 ? 'paused' : 'running',
            startTime: 0,
            duration: 100
          }
        })
      if (payload.action === 'resume')
        return new Promise((_resolve, reject) => {
          rejectResume = reject
        })
      return new Promise(() => {})
    })
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    Object.defineProperty(video, 'paused', {
      configurable: true,
      writable: true,
      value: true
    })
    vi.mocked(video.play).mockImplementation(async () => {
      Object.defineProperty(video, 'paused', { value: false })
    })
    vi.mocked(video.pause).mockImplementation(() => {
      Object.defineProperty(video, 'paused', { value: true })
    })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    Object.defineProperty(video, 'paused', { value: false })
    await act(async () => video.dispatchEvent(new Event('play')))
    Object.defineProperty(video, 'paused', { value: true })
    await act(async () => video.dispatchEvent(new Event('pause')))
    await act(async () => rejectResume(new Error('Old resume rejected')))
    generation = 2
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.paused).toBe(true)
    expect(
      post.mock.calls
        .filter((call) => call[1].action)
        .map((call) => call[1].action)
    ).toEqual(['resume', 'pause'])
    unmount()
  })

  it('destroy aborts requests and stops polling before unmount', async () => {
    vi.useFakeTimers()
    post.mockReturnValue(new Promise(() => {}))
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    const signal = post.mock.calls[0][2].signal as AbortSignal
    act(() => result.current.destroy())
    await act(async () => vi.advanceTimersByTimeAsync(3000))
    expect(signal.aborted).toBe(true)
    expect(post).toHaveBeenCalledTimes(1)
    expect(containerRef.current.querySelector('video')).toBeNull()
    unmount()
  })

  it('aborts signing and ignores late responses after cleanup', async () => {
    let resolve!: (value: {
      data: {
        url: string
        ready?: boolean
        generation?: number
        revision?: number
        jobId?: string
        sessionId?: string | null
        position?: number
        status?: string
        startTime?: number
        duration?: number
        renditionSet?: string
      }
    }) => void
    post.mockReturnValue(
      new Promise((done) => {
        resolve = done
      })
    )
    const containerRef = { current: document.createElement('div') }
    const { unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    const video = containerRef.current.querySelector('video')!
    await act(async () => {})
    const signal = post.mock.calls[0][2].signal as AbortSignal
    unmount()
    await act(async () => resolve({ data: { url: '/signed' } }))
    expect(signal.aborted).toBe(true)
    expect(video.getAttribute('src')).toBe('')
    expect(video.play).not.toHaveBeenCalled()
  })

  it('seeks beyond a growing EVENT window without reporting clamped native feedback', async () => {
    vi.useFakeTimers()
    const initial = {
      url: '/manifest?generation=4',
      jobIds: ['job'],
      jobId: 'job',
      renditionSet: 'job.4',
      sessionId: 'owned-session',
      generation: 4,
      revision: 4,
      ready: true,
      position: 0,
      status: 'paused',
      startTime: 0,
      duration: 180
    }
    let snapshot: { data: Partial<typeof initial> } = { data: initial }
    let accept!: (value: {
      data: { data: { acceptedGeneration: number } }
    }) => void
    post.mockImplementation((path: string) =>
      path === '/api/stream/sign'
        ? Promise.resolve(snapshot)
        : new Promise((resolve) => {
            accept = resolve
          })
    )
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, autoPlay: true })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    let publishedEnd = 6
    Object.defineProperty(video, 'duration', {
      configurable: true,
      value: Infinity
    })
    Object.defineProperty(video, 'seekable', {
      configurable: true,
      get: () => ({ length: 1, start: () => 0, end: () => publishedEnd })
    })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => result.current.seekTo(120))
    expect(video.currentTime).toBe(0)
    expect(result.current.pendingSeekPosition).toBe(120)
    video.currentTime = 3
    await act(async () => {
      video.dispatchEvent(new Event('seeking'))
      video.dispatchEvent(new Event('timeupdate'))
      video.dispatchEvent(new Event('loadedmetadata'))
      await vi.advanceTimersByTimeAsync(1000)
    })
    expect(result.current.pendingSeekPosition).toBe(120)
    expect(
      post.mock.calls.filter((call) => call[1].action).map((call) => call[1])
    ).toEqual([
      {
        action: 'seek',
        requestId: expect.any(String),
        position: 120,
        generation: 4
      }
    ])
    snapshot = {
      data: {
        ...initial,
        url: undefined,
        generation: 5,
        revision: 5,
        ready: false,
        position: 120
      }
    }
    await act(async () => accept({ data: { data: { acceptedGeneration: 5 } } }))
    snapshot = {
      data: {
        ...initial,
        url: '/manifest?generation=5',
        renditionSet: 'job.5',
        generation: 5,
        revision: 5,
        position: 120,
        startTime: 102
      }
    }
    await act(async () => vi.advanceTimersByTimeAsync(1000))
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    expect(video.currentTime).toBe(3)
    expect(result.current.duration).toBe(180)
    expect(result.current.pendingSeekPosition).toBe(120)
    publishedEnd = 24
    await act(async () => video.dispatchEvent(new Event('progress')))
    expect(video.currentTime).toBe(18)
    expect(result.current.currentTime).toBe(120)
    expect(result.current.pendingSeekPosition).toBeNull()
    expect(video.pause).toHaveBeenCalled()
    await act(async () => {
      video.dispatchEvent(new Event('seeking'))
      video.dispatchEvent(new Event('seeked'))
      video.dispatchEvent(new Event('durationchange'))
    })
    expect(result.current.duration).toBe(180)
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(1)
    unmount()
  })

  it.each([false, true])(
    'coalesces explicit source seeks through predecessor acceptance when its attachment fails: %s',
    async (attachmentFails) => {
      const initial = {
        url: '/manifest?generation=4',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'job.4',
        sessionId: 'owned-session',
        generation: 4,
        revision: 4,
        ready: true,
        position: 0,
        status: 'paused',
        startTime: 0,
        duration: 180
      }
      let snapshot = initial
      let accept!: (value: {
        data: { data: { acceptedGeneration: number } }
      }) => void
      let seeks = 0
      post.mockImplementation((path: string) => {
        if (path === '/api/stream/sign')
          return Promise.resolve({ data: snapshot })
        if (++seeks === 1)
          return new Promise((resolve) => {
            accept = resolve
          })
        return Promise.resolve({ data: { data: { acceptedGeneration: 6 } } })
      })
      const containerRef = { current: document.createElement('div') }
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      await act(async () => {
        result.current.seekTo(120)
        result.current.seekTo(130)
        result.current.seekTo(140)
      })
      expect(result.current.pendingSeekPosition).toBe(140)
      if (attachmentFails) {
        await act(async () => attachments[0].onError())
        expect(attachments[0].dispose).toHaveBeenCalledOnce()
        expect(result.current.pendingSeekPosition).toBe(140)
        expect(result.current.state).toBe('preparing')
      }
      snapshot = {
        ...initial,
        url: '/manifest?generation=6',
        renditionSet: 'job.6',
        generation: 6,
        revision: 6,
        position: 140,
        startTime: 122
      }
      await act(async () =>
        accept({ data: { data: { acceptedGeneration: 5 } } })
      )
      expect(
        post.mock.calls
          .filter((call) => call[1].action === 'seek')
          .map((call) => call[1])
      ).toEqual([
        {
          action: 'seek',
          requestId: expect.any(String),
          position: 120,
          generation: 4
        },
        {
          action: 'seek',
          requestId: expect.any(String),
          position: 140,
          generation: 5
        }
      ])
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      expect(video.currentTime).toBe(18)
      expect(result.current.currentTime).toBe(140)
      expect(result.current.pendingSeekPosition).toBeNull()
      expect(video.paused).toBe(true)
      expect(video.play).not.toHaveBeenCalled()
      expect(attachments).toHaveLength(2)
      unmount()
    }
  )

  it.each(['rejected', 'unmounted', 'replaced', 'replaced-rejected'] as const)(
    'abandons queued source seeks when the predecessor is %s after attachment failure',
    async (outcome) => {
      vi.useFakeTimers()
      const initial = {
        url: '/manifest?generation=4',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'job.4',
        sessionId: 'owned-session',
        generation: 4,
        revision: 4,
        ready: true,
        position: 0,
        status: 'paused',
        startTime: 0,
        duration: 180
      }
      let snapshot = initial
      let accept!: (value: {
        data: { data: { acceptedGeneration: number } }
      }) => void
      let reject!: (error: Error) => void
      post.mockImplementation((path: string) => {
        if (path === '/api/stream/sign')
          return Promise.resolve({ data: snapshot })
        return new Promise((resolve, rejectRequest) => {
          accept = resolve
          reject = rejectRequest
        })
      })
      const containerRef = { current: document.createElement('div') }
      const onError = vi.fn()
      const { result, unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef, onError })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      await act(async () => {
        result.current.seekTo(120)
        result.current.seekTo(130)
        result.current.seekTo(140)
      })
      await act(async () => attachments[0].onError())
      if (outcome === 'unmounted') unmount()
      if (outcome === 'replaced' || outcome === 'replaced-rejected') {
        snapshot = {
          ...initial,
          sessionId: 'replacement-session',
          jobIds: ['replacement-job'],
          jobId: 'replacement-job',
          renditionSet: 'replacement-job.4',
          url: '/replacement-manifest',
          position: 30
        }
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
        expect(video.currentTime).toBe(30)
      }
      if (outcome === 'rejected' || outcome === 'replaced-rejected')
        await act(async () => reject(new Error('Seek refused')))
      else
        await act(async () =>
          accept({ data: { data: { acceptedGeneration: 5 } } })
        )
      expect(
        post.mock.calls
          .filter((call) => call[1].action === 'seek')
          .map((call) => [call[0], call[1]])
      ).toEqual([
        [
          '/api/transcode/sessions/owned-session/position',
          {
            action: 'seek',
            requestId: expect.any(String),
            position: 120,
            generation: 4
          }
        ]
      ])
      expect(video.play).not.toHaveBeenCalled()
      if (outcome === 'rejected') {
        expect(result.current.state).toBe('error')
        expect(result.current.pendingSeekPosition).toBeNull()
        expect(onError).toHaveBeenCalledOnce()
        expect(attachments).toHaveLength(1)
      } else if (outcome === 'unmounted') {
        expect(containerRef.current.querySelector('video')).toBeNull()
        expect(attachments).toHaveLength(1)
      } else {
        expect(result.current.state).not.toBe('error')
        expect(onError).not.toHaveBeenCalled()
        expect(attachments[1].dispose).not.toHaveBeenCalled()
        expect(video.src).toContain('/replacement-manifest')
        expect(video.currentTime).toBe(30)
        expect(attachments).toHaveLength(2)
      }
      if (outcome !== 'unmounted') unmount()
    }
  )

  it('keeps a current attachment failure terminal without a replacement seek', async () => {
    vi.useFakeTimers()
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'job.4',
        sessionId: 'owned-session',
        generation: 4,
        revision: 4,
        ready: true,
        position: 0,
        status: 'paused',
        startTime: 0,
        duration: 180
      }
    })
    const containerRef = { current: document.createElement('div') }
    const onError = vi.fn()
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, onError })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    await act(async () => attachments[0].onError())
    await act(async () => vi.advanceTimersByTimeAsync(2000))
    expect(result.current.state).toBe('error')
    expect(onError).toHaveBeenCalledOnce()
    expect(attachments[0].dispose).toHaveBeenCalledOnce()
    expect(attachments).toHaveLength(1)
    expect(video.play).not.toHaveBeenCalled()
    expect(
      post.mock.calls.filter((call) => call[1].action === 'seek')
    ).toHaveLength(0)
    unmount()
  })

  it('releases explicit source seek intent when its request fails', async () => {
    post.mockImplementation((path: string) =>
      path === '/api/stream/sign'
        ? Promise.resolve({
            data: {
              url: '/manifest',
              jobIds: ['job'],
              jobId: 'job',
              renditionSet: 'job.4',
              sessionId: 'owned-session',
              generation: 4,
              revision: 4,
              ready: true,
              position: 0,
              status: 'paused',
              startTime: 0,
              duration: 180
            }
          })
        : Promise.reject(new Error('Unavailable'))
    )
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    await act(async () => result.current.seekTo(120))
    expect(result.current.state).toBe('error')
    expect(result.current.pendingSeekPosition).toBeNull()
    unmount()
  })

  it('destroys a pending source seek without attaching its late accepted generation', async () => {
    let accept!: (value: {
      data: { data: { acceptedGeneration: number } }
    }) => void
    post.mockImplementation((path: string) =>
      path === '/api/stream/sign'
        ? Promise.resolve({
            data: {
              url: '/manifest',
              jobIds: ['job'],
              jobId: 'job',
              renditionSet: 'job.4',
              sessionId: 'owned-session',
              generation: 4,
              revision: 4,
              ready: true,
              position: 0,
              status: 'paused',
              startTime: 0,
              duration: 180
            }
          })
        : new Promise((resolve) => {
            accept = resolve
          })
    )
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef })
    )
    await act(async () => {})
    await act(async () => result.current.seekTo(120))
    act(() => result.current.destroy())
    expect(result.current.pendingSeekPosition).toBeNull()
    await act(async () => accept({ data: { data: { acceptedGeneration: 5 } } }))
    expect(containerRef.current.querySelector('video')).toBeNull()
    expect(
      post.mock.calls.filter((call) => call[0] === '/api/stream/sign')
    ).toHaveLength(1)
    unmount()
  })

  it('restores exact source EOF to a nearby finite seekable end without changing the global cursor', async () => {
    post.mockResolvedValue({
      data: {
        url: '/manifest',
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'job.5',
        sessionId: 'owned-session',
        generation: 5,
        revision: 5,
        ready: true,
        position: 180,
        status: 'paused',
        startTime: 162,
        duration: 180
      }
    })
    const onTimeUpdate = vi.fn()
    const containerRef = { current: document.createElement('div') }
    const { result, unmount } = renderHook(() =>
      useBaanderPlayer({ videoId: 'video', containerRef, onTimeUpdate })
    )
    await act(async () => {})
    const video = containerRef.current.querySelector('video')!
    let nativeTime = 0
    let seeking = false
    Object.defineProperty(video, 'currentTime', {
      configurable: true,
      get: () => nativeTime,
      set: (time: number) => {
        nativeTime = time
        seeking = true
      }
    })
    Object.defineProperty(video, 'seeking', {
      configurable: true,
      get: () => seeking
    })
    Object.defineProperty(video, 'duration', {
      configurable: true,
      value: 17.92
    })
    Object.defineProperty(video, 'seekable', {
      configurable: true,
      value: { length: 1, start: () => 0, end: () => 17.92 }
    })
    Object.defineProperty(video, 'readyState', {
      configurable: true,
      value: HTMLMediaElement.HAVE_CURRENT_DATA
    })
    await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
    // A restore into the last second first lands where that second starts, and goes on to the
    // end only once the element has stood on a decoded frame there.
    expect(nativeTime).toBe(17)
    seeking = false
    // The dwell on the landing is measured with the clock and a timer, so the test moves both.
    vi.useFakeTimers()
    await act(async () => video.dispatchEvent(new Event('seeked')))
    await act(async () => vi.advanceTimersByTime(249))
    expect(nativeTime).toBe(17)
    await act(async () => vi.advanceTimersByTime(1))
    expect(nativeTime).toBe(17.92)
    await act(async () => video.dispatchEvent(new Event('seeking')))
    seeking = false
    await act(async () => {
      video.dispatchEvent(new Event('seeked'))
      video.dispatchEvent(new Event('timeupdate'))
      video.dispatchEvent(new Event('pause'))
    })
    expect(result.current.currentTime).toBe(180)
    expect(result.current.duration).toBe(180)
    expect(onTimeUpdate).toHaveBeenLastCalledWith(180, 180)
    await act(async () => {
      video.dispatchEvent(new Event('seeking'))
      video.dispatchEvent(new Event('seeked'))
    })
    expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
    await act(async () => result.current.seekTo(180))
    expect(result.current.pendingSeekPosition).toBeNull()
    expect(result.current.currentTime).toBe(180)
    expect(
      post.mock.calls.filter((call) => call[1].action).map((call) => call[1])
    ).toEqual([
      {
        action: 'seek',
        requestId: expect.any(String),
        position: 180,
        generation: 5
      }
    ])
    unmount()
  })

  it.each([
    { position: 180, nativeEnd: 17.8, nativeDuration: 17.8 },
    { position: 180, nativeEnd: 17.92, nativeDuration: Infinity },
    { position: 179.95, nativeEnd: 17.92, nativeDuration: 17.92 }
  ])(
    'waits for unavailable source position $position when the native end is $nativeEnd and duration is $nativeDuration',
    async ({ position, nativeEnd, nativeDuration }) => {
      vi.useFakeTimers()
      post.mockResolvedValue({
        data: {
          url: '/manifest',
          jobIds: ['job'],
          jobId: 'job',
          renditionSet: 'job.5',
          sessionId: 'owned-session',
          generation: 5,
          revision: 5,
          ready: true,
          position,
          status: 'paused',
          startTime: 162,
          duration: 180
        }
      })
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      const setTime = vi.fn()
      Object.defineProperty(video, 'currentTime', {
        configurable: true,
        get: () => 0,
        set: setTime
      })
      Object.defineProperty(video, 'duration', {
        configurable: true,
        value: nativeDuration
      })
      Object.defineProperty(video, 'seekable', {
        configurable: true,
        value: { length: 1, start: () => 0, end: () => nativeEnd }
      })
      await act(async () => {
        video.dispatchEvent(new Event('loadedmetadata'))
        video.dispatchEvent(new Event('progress'))
      })
      // The target lies in the last second, so the restore lands where that second starts; the
      // landing itself is seekable. Past the landing's grace the restore still waits for its target.
      await act(async () => {
        await vi.advanceTimersByTimeAsync(2000)
      })
      await act(async () => video.dispatchEvent(new Event('progress')))
      expect(setTime).toHaveBeenCalled()
      expect(setTime.mock.calls.every(([time]) => time === 17)).toBe(true)
      expect(post.mock.calls.filter((call) => call[1].action)).toHaveLength(0)
      unmount()
    }
  )

  describe('movie completion and replay', () => {
    const setupCompletion = async ({
      status = 'running',
      position = 162,
      nativeEnd = 17.92,
      lostPause = false
    } = {}) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-24T10:00:00Z'))
      let signed = {
        url: `/manifest?exp=${Math.floor(Date.now() / 1000) + 3}`,
        jobIds: ['job'],
        jobId: 'job',
        renditionSet: 'job.5',
        sessionId: 'owned-session',
        generation: 5,
        revision: 5,
        ready: true,
        position,
        status,
        startTime: 162,
        duration: 180
      }
      post.mockImplementation(
        (_path: string, payload: {
          action?: string
          position: number
        }) => {
          if (!payload.action)
            return Promise.resolve({
              data: {
                ...signed,
                url: `/manifest?exp=${Math.floor(Date.now() / 1000) + 3}`
              }
            })
          if (payload.action === 'pause' && lostPause)
            return Promise.reject(new AxiosError('offline', 'ERR_NETWORK'))
          signed = {
            ...signed,
            position: payload.position,
            revision: signed.revision + 1,
            ...(payload.action === 'seek'
              ? {
                  generation: signed.generation + 1,
                  startTime: payload.position,
                  renditionSet: `job.${signed.generation + 1}`
                }
              : {}),
            ...(payload.action === 'pause'
              ? { status: 'paused' }
              : payload.action === 'resume'
                ? { status: 'running' }
                : {})
          }
          return Promise.resolve({
            data: { data: { acceptedGeneration: signed.generation } }
          })
        }
      )
      const containerRef = { current: document.createElement('div') }
      const onStateChange = vi.fn()
      const hook = renderHook(() =>
        useBaanderPlayer({
          videoId: 'video',
          containerRef,
          autoPlay: true,
          onStateChange
        })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      let paused = status === 'paused'
      let ended = false
      Object.defineProperty(video, 'paused', {
        configurable: true,
        get: () => paused
      })
      Object.defineProperty(video, 'ended', {
        configurable: true,
        get: () => ended
      })
      Object.defineProperty(video, 'duration', {
        configurable: true,
        value: nativeEnd
      })
      Object.defineProperty(video, 'seekable', {
        configurable: true,
        value: { length: 1, start: () => 0, end: () => nativeEnd }
      })
      vi.mocked(video.play).mockImplementation(async () => {
        paused = false
      })
      vi.mocked(video.pause).mockImplementation(() => {
        paused = true
      })
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      const finish = async () => {
        video.currentTime = nativeEnd
        paused = true
        ended = true
        await act(async () => {
          video.dispatchEvent(new Event('timeupdate'))
          video.dispatchEvent(new Event('pause'))
          video.dispatchEvent(new Event('ended'))
        })
      }
      const replay = async (events: string[]) => {
        video.currentTime = 0
        paused = false
        ended = false
        await act(async () =>
          events.forEach((event) => video.dispatchEvent(new Event(event)))
        )
      }
      return {
        ...hook,
        video,
        finish,
        replay,
        onStateChange,
        controls: () =>
          post.mock.calls
            .filter((call) => call[1].action)
            .map((call) => ({ ...call[1] })),
        update: (data: Partial<typeof signed>) => {
          signed = { ...signed, ...data }
        }
      }
    }

    it('settles rounded natural EOF once with an exact ending pause', async () => {
      const player = await setupCompletion()
      await player.finish()
      expect(player.result.current.currentTime).toBe(180)
      expect(player.result.current.state).toBe('ended')
      expect(player.controls()).toEqual([{ action: 'pause', position: 180 }])
      await act(async () => player.video.dispatchEvent(new Event('ended')))
      expect(player.controls()).toHaveLength(1)
      player.unmount()
    })

    it('keeps a completed frame through lost ending pause, publication changes and capability expiry', async () => {
      const player = await setupCompletion({ lostPause: true })
      await player.finish()
      vi.mocked(player.video.play).mockClear()
      player.update({ renditionSet: 'expanded', revision: 6, position: 170 })
      await act(async () => vi.advanceTimersByTimeAsync(10000))
      expect(player.video.play).not.toHaveBeenCalled()
      expect(attachments).toHaveLength(1)
      expect(player.result.current.currentTime).toBe(180)
      expect(player.result.current.state).toBe('ended')
      expect(
        player.onStateChange.mock.calls.filter(([state]) => state === 'ended')
      ).toHaveLength(1)
      expect(player.controls()).toEqual([{ action: 'pause', position: 180 }])
      player.unmount()
    })

    it.each([
      ['seeking', 'play'],
      ['play', 'seeking']
    ])(
      'replays from source zero when native events arrive as %s then %s',
      async (first, second) => {
        const player = await setupCompletion()
        await player.finish()
        await player.replay([first, second])
        expect(player.controls()).toEqual([
          { action: 'pause', position: 180 },
          {
            action: 'seek',
            position: 0,
            generation: 5,
            requestId: expect.any(String)
          },
          { action: 'resume', position: 0 }
        ])
        expect(attachments.at(-1)?.position).toBe(0)
        player.unmount()
      }
    )

    it('replays a restored canonical paused EOF through the hook play method', async () => {
      const player = await setupCompletion({ status: 'paused', position: 180 })
      await act(async () => player.result.current.play())
      expect(player.controls()).toEqual([
        {
          action: 'seek',
          position: 0,
          generation: 5,
          requestId: expect.any(String)
        },
        { action: 'resume', position: 0 }
      ])
      player.unmount()
    })

    it('does not send an unnecessary resume after an uncertain ending pause reconciles running', async () => {
      const player = await setupCompletion({ lostPause: true })
      await player.finish()
      await player.replay(['play', 'seeking'])
      expect(player.controls()).toEqual([
        { action: 'pause', position: 180 },
        {
          action: 'seek',
          position: 0,
          generation: 5,
          requestId: expect.any(String)
        }
      ])
      player.unmount()
    })

    it('treats a paused seek after completion as a new explicit source target', async () => {
      const player = await setupCompletion()
      await player.finish()
      // The element seeking by itself is no target; the viewer's seek is.
      player.video.currentTime = 5
      await act(async () => player.video.dispatchEvent(new Event('seeking')))
      expect(
        player.controls().filter((control) => control.action === 'seek')
      ).toEqual([])
      await act(async () => player.result.current.seekTo(167))
      expect(
        player.controls().filter((control) => control.action === 'seek')
      ).toEqual([
        {
          action: 'seek',
          position: 167,
          generation: 5,
          requestId: expect.any(String)
        }
      ])
      player.unmount()
    })

    it.each(['generation', 'owner'])(
      'allows an authoritative %s change to supersede completion',
      async (change) => {
        const player = await setupCompletion()
        await player.finish()
        player.update({
          generation: 6,
          renditionSet: 'job.6',
          revision: 7,
          position: 30,
          startTime: 30,
          status: 'running',
          ...(change === 'owner'
            ? { sessionId: 'replacement-session', jobId: 'replacement-job' }
            : {})
        })
        vi.mocked(player.video.play).mockClear()
        await act(async () => vi.advanceTimersByTimeAsync(1000))
        expect(attachments).toHaveLength(2)
        expect(player.video.play).not.toHaveBeenCalled()
        await act(async () =>
          player.video.dispatchEvent(new Event('loadedmetadata'))
        )
        expect(player.video.play).toHaveBeenCalled()
        expect(player.result.current.currentTime).toBe(30)
        player.unmount()
      }
    )

    it('honors canonical cancellation of the completed execution', async () => {
      const player = await setupCompletion()
      await player.finish()
      player.update({ status: 'cancelled', ready: false, revision: 7 })
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(player.video.getAttribute('src')).toBe('')
      expect(player.result.current.state).toBe('ended')
      player.unmount()
    })

    it('keeps the tail stopped when replay is queued behind an unresolved ending pause', async () => {
      const player = await setupCompletion()
      const implementation = post.getMockImplementation()!
      let settlePause!: () => void
      let acceptSeek!: () => void
      post.mockImplementation(
        (path: string, payload: {
          action?: string
          position: number
        }) => {
          if (payload.action === 'pause')
            return new Promise((resolve) => {
              settlePause = () => resolve(implementation(path, payload))
            })
          if (payload.action === 'seek')
            return new Promise((resolve) => {
              acceptSeek = () => resolve(implementation(path, payload))
            })
          return implementation(path, payload)
        }
      )
      await player.finish()
      await player.replay(['play', 'seeking'])
      await act(async () => player.video.dispatchEvent(new Event('pause')))
      vi.mocked(player.video.play).mockClear()
      await act(async () => settlePause())
      expect(player.video.play).not.toHaveBeenCalled()
      expect(player.video.paused).toBe(true)
      expect(player.controls().map((control) => control.action)).toEqual([
        'pause',
        'seek'
      ])
      await act(async () => acceptSeek())
      expect(player.controls().map((control) => control.action)).toEqual([
        'pause',
        'seek',
        'resume'
      ])
      player.unmount()
    })

    it.each(['hook', 'native'])(
      'preserves newer pause and %s play intent without restarting a retiring replay attachment',
      async (gesture) => {
        const player = await setupCompletion()
        await player.finish()
        const implementation = post.getMockImplementation()!
        let accept!: () => void
        post.mockImplementation(
          (path: string, payload: {
            action?: string
            position: number
          }) => {
            if (payload.action === 'seek')
              return new Promise((resolve) => {
                accept = () => resolve(implementation(path, payload))
              })
            return implementation(path, payload)
          }
        )
        await player.replay(['play', 'seeking'])
        await act(async () => player.video.dispatchEvent(new Event('pause')))
        await act(async () => player.result.current.pause())
        vi.mocked(player.video.play).mockClear()
        if (gesture === 'hook')
          await act(async () => player.result.current.play())
        else await player.replay(['play'])
        expect(player.video.paused).toBe(true)
        expect(player.video.play).not.toHaveBeenCalled()
        if (gesture === 'native')
          await act(async () => player.video.dispatchEvent(new Event('pause')))
        await act(async () => accept())
        expect(
          player.controls().map((control) => [control.action, control.position])
        ).toEqual([
          ['pause', 180],
          ['seek', 0],
          ['resume', 0],
          ['pause', 0],
          ['resume', 0]
        ])
        expect(player.video.paused).toBe(false)
        player.unmount()
      }
    )

    it('stops the retiring tail while native replay acceptance is pending without echoing pause', async () => {
      const player = await setupCompletion()
      await player.finish()
      const implementation = post.getMockImplementation()!
      let accept!: () => void
      post.mockImplementation(
        (path: string, payload: {
          action?: string
          position: number
        }) => {
          if (payload.action === 'seek')
            return new Promise((resolve) => {
              accept = () => resolve(implementation(path, payload))
            })
          return implementation(path, payload)
        }
      )
      await player.replay(['play', 'seeking'])
      expect(player.video.paused).toBe(true)
      await act(async () => player.video.dispatchEvent(new Event('pause')))
      expect(player.controls().map((control) => control.action)).toEqual([
        'pause',
        'seek'
      ])
      await act(async () => accept())
      expect(player.controls().map((control) => control.action)).toEqual([
        'pause',
        'seek',
        'resume'
      ])
      player.unmount()
    })

    it('preserves newer seek and pause intent while replay acceptance is pending', async () => {
      const player = await setupCompletion()
      await player.finish()
      const implementation = post.getMockImplementation()!
      let accept!: () => void
      post.mockImplementation(
        (path: string, payload: {
          action?: string
          position: number
        }) => {
          if (payload.action === 'seek' && payload.position === 0)
            return new Promise((resolve) => {
              accept = () => resolve(implementation(path, payload))
            })
          return implementation(path, payload)
        }
      )
      await player.replay(['seeking', 'play'])
      await act(async () => {
        player.result.current.seekTo(60)
        player.result.current.pause()
      })
      expect(player.result.current.pendingSeekPosition).toBe(60)
      await act(async () => accept())
      expect(
        player.controls().map((control) => [control.action, control.position])
      ).toEqual([
        ['pause', 180],
        ['seek', 0],
        ['resume', 0],
        ['seek', 60],
        ['pause', 60]
      ])
      await act(async () =>
        player.video.dispatchEvent(new Event('loadedmetadata'))
      )
      expect(player.result.current.currentTime).toBe(60)
      expect(player.video.paused).toBe(true)
      player.unmount()
    })

    it.each(['refusal', 'media error'])(
      'does not let a late ended event overwrite %s handling',
      async (failure) => {
        const player = await setupCompletion()
        if (failure === 'refusal') {
          const implementation = post.getMockImplementation()!
          post.mockImplementation(
            (path: string, payload: {
              action?: string
              position: number
            }) => {
              if (payload.action === 'pause')
                return Promise.reject(
                  new AxiosError('refused', 'ERR_BAD_REQUEST')
                )
              return implementation(path, payload)
            }
          )
          await player.finish()
        } else {
          Object.defineProperty(player.video, 'error', {
            configurable: true,
            value: { code: 3 }
          })
          await act(async () => player.video.dispatchEvent(new Event('error')))
        }
        await act(async () => player.video.dispatchEvent(new Event('ended')))
        expect(player.result.current.state).toBe('error')
        player.unmount()
      }
    )

    it('does not recognize a short presentation as source completion', async () => {
      const player = await setupCompletion({ nativeEnd: 10 })
      await player.finish()
      expect(player.result.current.currentTime).toBe(172)
      expect(player.controls()).toEqual([{ action: 'pause', position: 172 }])
      player.unmount()
    })

    it('lets a newer source seek supersede completion and ignores its retiring ended event', async () => {
      const player = await setupCompletion()
      await player.finish()
      await act(async () => player.result.current.seekTo(60))
      await act(async () => player.video.dispatchEvent(new Event('ended')))
      await act(async () =>
        player.video.dispatchEvent(new Event('loadedmetadata'))
      )
      expect(player.result.current.currentTime).toBe(60)
      expect(
        player.controls().filter((control) => control.action === 'seek')
      ).toEqual([
        {
          action: 'seek',
          position: 60,
          generation: 5,
          requestId: expect.any(String)
        }
      ])
      player.unmount()
    })
  })

  it.each(['s3', 'off'] as const)(
    'retains %s through same-owner replacement and renewal but rejects retired callbacks',
    async (preference) => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2026-10-24T10:00:00Z'))
      let generation = 1
      post.mockImplementation(() =>
        Promise.resolve({
          data: {
            url: `/manifest?exp=${Math.floor(Date.now() / 1000) + 20}`,
            jobIds: ['job'],
            jobId: 'job',
            sessionId: 'owned-session',
            generation,
            revision: generation,
            renditionSet: `job.${generation}`,
            ready: true,
            position: 0,
            startTime: 0,
            duration: 180,
            status: 'paused'
          }
        })
      )
      const containerRef = { current: document.createElement('div') }
      const { unmount } = renderHook(() =>
        useBaanderPlayer({ videoId: 'video', containerRef })
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      // Disposal snapshots a gesture whose queued native change event has not run.
      attachments[0].dispose.mockImplementation(() =>
        attachments[0].onSubtitlePreferenceChange(preference)
      )
      generation = 2
      await act(async () => vi.advanceTimersByTimeAsync(1000))
      expect(attachments).toHaveLength(2)
      expect(attachments[1].getSubtitlePreference()).toBe(preference)
      attachments[0].onSubtitlePreferenceChange('s2')
      expect(attachments[1].getSubtitlePreference()).toBe(preference)
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      await act(async () => vi.advanceTimersByTimeAsync(16000))
      expect(attachments.length).toBeGreaterThanOrEqual(3)
      expect(attachments.at(-1)!.getSubtitlePreference()).toBe(preference)
      unmount()
    }
  )

  it.each([
    { owner: 'movie', expectedPreference: undefined, expectedOffset: 0 },
    { owner: 'session', expectedPreference: 's3', expectedOffset: 600 },
    { owner: 'job', expectedPreference: 's3', expectedOffset: 600 }
  ] as const)(
    'scopes caption preference to the movie when the $owner owner changes',
    async ({ owner, expectedPreference, expectedOffset }) => {
      vi.useFakeTimers()
      let sessionId = 'owned-session'
      let jobId = 'job'
      post.mockImplementation(() =>
        Promise.resolve({
          data: {
            url: '/manifest',
            jobId,
            sessionId,
            generation: 1,
            revision: 1,
            renditionSet: `${jobId}.1`,
            ready: true,
            position: 0,
            startTime: 0,
            duration: 180,
            status: 'paused'
          }
        })
      )
      const containerRef = { current: document.createElement('div') }
      const { result, rerender, unmount } = renderHook(
        ({ videoId }) => useBaanderPlayer({ videoId, containerRef }),
        {
          initialProps: { videoId: 'first-video' }
        }
      )
      await act(async () => {})
      const video = containerRef.current.querySelector('video')!
      await act(async () => video.dispatchEvent(new Event('loadedmetadata')))
      act(() => result.current.presentationCommands.setSubtitleOffset(600))
      attachments[0].onSubtitlePreferenceChange('s3')
      attachments[0].dispose.mockImplementation(() =>
        attachments[0].onSubtitlePreferenceChange('off')
      )
      if (owner === 'movie') rerender({ videoId: 'second-video' })
      else {
        if (owner === 'session') sessionId = 'replacement-session'
        else jobId = 'replacement-job'
        await act(async () => vi.advanceTimersByTimeAsync(1000))
      }
      await act(async () => {})
      expect(attachments).toHaveLength(2)
      expect(attachments[1].getSubtitlePreference()).toBe(expectedPreference)
      expect(result.current.settings.subtitleOffsetMs).toBe(expectedOffset)
      attachments[0].onSubtitlePreferenceChange('s2')
      expect(attachments[1].getSubtitlePreference()).toBe(expectedPreference)
      unmount()
    }
  )
})
