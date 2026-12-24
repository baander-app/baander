import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createSubtitleRenderer, type SubtitleTrack } from '../subtitle-renderer'

const { sign } = vi.hoisted(() => ({ sign: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { post: sign },
  apiOrigin: () => 'https://baander.app'
}))

const track: SubtitleTrack = {
  key: 's2',
  index: 2,
  sourceKind: 'embedded',
  fontKeys: [],
  language: 'en',
  title: 'English',
  codec: 'subrip',
  isDefault: false,
  isForced: false,
  isSdh: false,
  isText: true
}

const refusal = (details: Record<string, string>) =>
  new Response(JSON.stringify({ error: { message: 'Subtitle preparation.', code: 503, details } }), { status: 503 })
const pending = () => refusal({ reason: 'subtitle_preparation_pending' })
const vtt = () => new Response('WEBVTT\n')

describe('a subtitle that the server is still preparing', () => {
  const file = vi.fn<() => Promise<Response>>()
  const onError = vi.fn()
  const onPreparing = vi.fn()
  let video: HTMLVideoElement
  let renderer: ReturnType<typeof createSubtitleRenderer>

  beforeEach(() => {
    vi.useFakeTimers()
    file.mockReset().mockImplementation(async () => pending())
    onError.mockReset()
    onPreparing.mockReset()
    sign.mockReset().mockResolvedValue({ data: { url: '/asset?sig=valid', revision: 'listed', sourceRevision: 'source' } })
    vi.stubGlobal('fetch', file)
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: vi.fn(() => 'blob:subtitle') })
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: vi.fn() })
    const tracks = new WeakMap<HTMLTrackElement, TextTrack>()
    Object.defineProperty(HTMLTrackElement.prototype, 'track', {
      configurable: true,
      get(this: HTMLTrackElement) {
        const native = tracks.get(this) ?? Object.assign(new EventTarget(), { mode: 'disabled', cues: [] }) as unknown as TextTrack
        tracks.set(this, native)
        return native
      }
    })
    video = document.createElement('video')
    renderer = createSubtitleRenderer(video, onError, undefined, undefined, onPreparing)
  })

  afterEach(() => {
    renderer.dispose()
    vi.unstubAllGlobals()
    vi.useRealTimers()
  })

  const shownKeys = () => Array.from(video.querySelectorAll('track'))
    .filter((element) => element.src)
    .map((element) => element.dataset.subtitleKey)

  it('holds nothing up, and appears when it is ready', async () => {
    const selected = vi.fn()
    renderer.select('video-1', track).then(selected, selected)
    await vi.advanceTimersByTimeAsync(1500)
    expect(selected).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(1000)
    expect(selected).toHaveBeenCalledWith(undefined)
    expect(onPreparing.mock.calls).toEqual([[true]])

    await vi.advanceTimersByTimeAsync(10 * 60 * 1000)
    expect(shownKeys()).toEqual([])
    expect(onError).not.toHaveBeenCalled()

    file.mockImplementation(async () => vtt())
    await vi.advanceTimersByTimeAsync(5000)
    expect(shownKeys()).toEqual(['s2'])
    expect(onPreparing.mock.calls).toEqual([[true], [false]])
  })

  it('is asked for every second at first and every five seconds later', async () => {
    const selecting = renderer.select('video-1', track)
    await vi.advanceTimersByTimeAsync(29_500)
    await selecting
    expect(file).toHaveBeenCalledTimes(30)
    await vi.advanceTimersByTimeAsync(60_000)
    expect(file).toHaveBeenCalledTimes(42)
  })

  it('is not asked for any more once subtitles are off', async () => {
    const selecting = renderer.select('video-1', track)
    await vi.advanceTimersByTimeAsync(5000)
    await selecting
    await renderer.select('video-1', null)
    expect(onPreparing.mock.calls).toEqual([[true], [false]])
    const asked = file.mock.calls.length
    await vi.advanceTimersByTimeAsync(60_000)
    expect(file).toHaveBeenCalledTimes(asked)
    expect(onError).not.toHaveBeenCalled()
  })

  it('goes on loading after the command that chose it is over', async () => {
    const command = new AbortController()
    const selecting = renderer.select('video-1', track, [], undefined, true, command.signal, 'listed')
    await vi.advanceTimersByTimeAsync(5000)
    await selecting
    command.abort()
    file.mockImplementation(async () => vtt())
    await vi.advanceTimersByTimeAsync(1000)
    expect(shownKeys()).toEqual(['s2'])
  })

  it('leaves the present track in place until the wait turns out to be slow', async () => {
    file.mockImplementation(async () => vtt())
    await renderer.select('video-1', track)
    file.mockImplementation(async () => pending())
    const other = { ...track, key: 's3' }
    const selecting = renderer.select('video-1', other, [], undefined, true, undefined, 'listed')
    await vi.advanceTimersByTimeAsync(1500)
    expect(shownKeys()).toEqual(['s2'])
    await vi.advanceTimersByTimeAsync(1000)
    await selecting
    expect(shownKeys()).toEqual([])
    file.mockImplementation(async () => vtt())
    await vi.advanceTimersByTimeAsync(1000)
    expect(shownKeys()).toEqual(['s3'])
  })

  it('fails after thirty answers that say nothing about a preparation', async () => {
    file.mockImplementation(async () => refusal({}))
    const selecting = renderer.select('video-1', track)
    await vi.advanceTimersByTimeAsync(30_000)
    await selecting
    expect(file).toHaveBeenCalledTimes(30)
    expect(onError).toHaveBeenCalledWith(new Error('Subtitle preparation timed out. Select the track to retry.'))
    expect(onPreparing).not.toHaveBeenCalled()
  })
})
