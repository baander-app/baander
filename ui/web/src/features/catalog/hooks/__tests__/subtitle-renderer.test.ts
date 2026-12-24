import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createSubtitleRenderer, type SubtitleTrack } from '../subtitle-renderer'
import { observeSubtitleOffset } from '../subtitle-offset'

const { sign, assInstances } = vi.hoisted(() => ({
  sign: vi.fn(),
  assInstances: [] as Array<{ options: Record<string, unknown>; destroy: ReturnType<typeof vi.fn>; render: ReturnType<typeof vi.fn>; instance: EventTarget }>
}))
vi.mock('jassub', () => ({
  default: class extends EventTarget {
    constructor(options: Record<string, unknown>) {
      super()
      assInstances.push({ options, destroy: this.destroy, render: this.setCurrentTime, instance: this })
      queueMicrotask(() => this.dispatchEvent(new Event('ready')))
    }
    destroy = vi.fn()
    setCurrentTime = vi.fn()
  }
}))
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

describe('subtitle renderer ownership', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    sign.mockReset()
    assInstances.length = 0
    sign.mockResolvedValue({ data: { url: '/asset?sig=valid', revision: 'track-revision', sourceRevision: 'source-revision' } })
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: vi.fn(() => 'blob:subtitle') })
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: vi.fn() })
    const nativeTracks = new WeakMap<HTMLTrackElement, TextTrack>()
    Object.defineProperty(HTMLTrackElement.prototype, 'track', {
      configurable: true,
      get(this: HTMLTrackElement) {
        let native = nativeTracks.get(this)
        if (!native) {
          native = Object.assign(new EventTarget(), { mode: 'disabled', cues: [] }) as unknown as TextTrack
          nativeTracks.set(this, native)
        }
        return native
      }
    })
  })

  it('discards bytes arriving after Off', async () => {
    let resolve!: (response: Response) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>((done) => { resolve = done })))
    const video = document.createElement('video')
    const onError = vi.fn()
    const renderer = createSubtitleRenderer(video, onError)
    const preparing = renderer.select('video-1', track)
    await vi.waitFor(() => expect(fetch).toHaveBeenCalled())
    renderer.clear()
    resolve(new Response('WEBVTT\n'))
    await preparing
    expect(video.querySelectorAll('track')).toHaveLength(0)
    expect(URL.createObjectURL).not.toHaveBeenCalled()
    expect(onError).not.toHaveBeenCalled()
    vi.unstubAllGlobals()
  })

  it('releases the selected native asset on replacement and disposal', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('WEBVTT\n')))
    const video = document.createElement('video')
    const renderer = createSubtitleRenderer(video, vi.fn())
    await renderer.select('video-1', track)
    expect(video.querySelector('track')?.label).toBe('English · en')
    renderer.clear()
    renderer.clear()
    expect(video.querySelectorAll('track')).toHaveLength(0)
    expect(URL.revokeObjectURL).toHaveBeenCalledExactlyOnceWith('blob:subtitle')
    vi.unstubAllGlobals()
  })

  it('rejects a signed asset outside the API origin', async () => {
    sign.mockResolvedValue({ data: { url: 'https://external.baander.app/asset' } })
    const fetcher = vi.fn()
    vi.stubGlobal('fetch', fetcher)
    const onError = vi.fn()
    const renderer = createSubtitleRenderer(document.createElement('video'), onError)
    await renderer.select('video-1', track)
    expect(fetcher).not.toHaveBeenCalled()
    expect(onError).toHaveBeenCalledWith(expect.objectContaining({ message: 'Invalid subtitle asset origin.' }))
    vi.unstubAllGlobals()
  })
  it('keeps one ASS renderer, uses source time and disposes it on Off', async () => {
    vi.stubGlobal('fetch', vi.fn().mockImplementation(async () => new Response('[Script Info]')))
    const video = document.createElement('video')
    const renderer = createSubtitleRenderer(video, vi.fn())
    renderer.setClock(12, 500)
    await renderer.select('video-1', { ...track, codec: 'ass' })
    expect(assInstances).toHaveLength(1)
    expect(assInstances[0].options.timeOffset).toBe(11.5)
    expect(assInstances[0].options.useLocalFonts).toBe(false)
    expect(assInstances[0].options.offscreenRender).toBe(false)
    expect(assInstances[0].render).toHaveBeenLastCalledWith(true, 11.5, 1)
    renderer.setClock(12, 1200)
    expect(assInstances[0].render).toHaveBeenLastCalledWith(true, 10.8, 1)
    video.currentTime = 4
    video.dispatchEvent(new Event('seeked'))
    expect(assInstances[0].render).toHaveBeenLastCalledWith(true, 14.8, 1)
    await renderer.select('video-1', null)
    expect(assInstances[0].destroy).toHaveBeenCalledOnce()
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it('keeps all inventory choices in the native menu before cue bytes arrive', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('WEBVTT\n')))
    const video = document.createElement('video')
    const renderer = createSubtitleRenderer(video, vi.fn())
    const preparing = renderer.select('video-1', track, [], [track, { ...track, key: 's3', title: 'Danish' }])
    expect(Array.from(video.querySelectorAll('track'), (element) => element.label))
      .toEqual(['English · en', 'Danish · en'])
    await preparing
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it('owns native source-time conversion before the legacy offset observer can snapshot cues', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('WEBVTT\n')))
    const video = document.createElement('video')
    const renderer = createSubtitleRenderer(video, vi.fn())
    renderer.setClock(10, 0)
    await renderer.select('video-1', track)
    const element = video.querySelector('track')!
    const cue = { startTime: 20, endTime: 22 }
    Object.defineProperty(element.track, 'cues', { value: [cue] })
    Object.defineProperty(video, 'textTracks', { value: [element.track] })
    const legacy = observeSubtitleOffset(video, 700)
    element.dispatchEvent(new Event('load'))
    renderer.setClock(10, 700)
    legacy.refresh()
    expect(cue).toEqual({ startTime: 10.7, endTime: 12.7 })
    renderer.setClock(12, 700)
    expect(cue).toEqual({ startTime: 8.7, endTime: 10.7 })
    legacy.dispose()
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it('exposes a selected bitmap identity in the native menu and accepts native Off', async () => {
    const video = document.createElement('video')
    const list = Object.assign(new EventTarget(), {
      [Symbol.iterator]: () => Array.from(video.querySelectorAll('track'), (element) => element.track)[Symbol.iterator]()
    })
    Object.defineProperty(video, 'textTracks', { value: list })
    const onChoice = vi.fn()
    const fetcher = vi.fn()
    vi.stubGlobal('fetch', fetcher)
    const renderer = createSubtitleRenderer(video, vi.fn(), onChoice)
    await renderer.select('video-1', { ...track, isText: false, isForced: true, isSdh: true })
    const element = video.querySelector('track')!
    expect(element.label).toBe('English · en · Forced · SDH')
    expect(element.track.mode).toBe('showing')
    expect(fetcher).not.toHaveBeenCalled()
    element.track.mode = 'disabled'
    list.dispatchEvent(new Event('change'))
    expect(onChoice).toHaveBeenCalledExactlyOnceWith('off')
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it.each(['grant revision', 'asset revision'])(
    'preserves the current rendered track when a stale command fails %s validation',
    async (mismatch) => {
      const fetcher = vi.fn().mockResolvedValue(new Response('WEBVTT\n'))
      vi.stubGlobal('fetch', fetcher)
      const video = document.createElement('video')
      const onError = vi.fn()
      const renderer = createSubtitleRenderer(video, onError)
      await renderer.select('video-1', track)
      const current = video.querySelector('track')
      sign.mockResolvedValue({ data: { url: '/asset?sig=stale', revision: mismatch === 'grant revision' ? 'new' : 'expected' } })
      if (mismatch === 'asset revision') fetcher.mockResolvedValue(new Response('', { status: 404 }))
      await expect(renderer.select('video-1', { ...track, key: 's3' }, [], undefined, true, undefined, 'expected'))
        .rejects.toMatchObject({ name: 'SubtitleRevisionError' })
      expect(video.querySelector('track')).toBe(current)
      expect(current?.dataset.subtitleKey).toBe('s2')
      expect(onError).not.toHaveBeenCalled()
      renderer.dispose()
      vi.unstubAllGlobals()
    }
  )

  it('does not apply delayed revision-checked bytes after Off replaces the command', async () => {
    const fetcher = vi.fn().mockResolvedValue(new Response('WEBVTT\n'))
    vi.stubGlobal('fetch', fetcher)
    const video = document.createElement('video')
    const renderer = createSubtitleRenderer(video, vi.fn())
    await renderer.select('video-1', track)
    const current = video.querySelector('track')
    sign.mockResolvedValue({ data: { url: '/asset?sig=expected', revision: 'expected' } })
    let finish!: (response: Response) => void
    fetcher.mockImplementationOnce(() => new Promise<Response>((resolve) => { finish = resolve }))
    const pending = renderer.select('video-1', { ...track, key: 's3' }, [], undefined, true, undefined, 'expected')
      .catch((error: unknown) => error)
    await vi.waitFor(() => expect(finish).toBeDefined())
    expect(video.querySelector('track')).toBe(current)
    await renderer.select('video-1', null)
    finish(new Response('WEBVTT\n'))
    expect(await pending).toMatchObject({ name: 'AbortError' })
    expect(video.querySelectorAll('track')).toHaveLength(0)
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it('shows a choice whose file arrives after its stream was replaced', async () => {
    let finish!: (response: Response) => void
    vi.stubGlobal('fetch', vi.fn()
      .mockResolvedValueOnce(new Response('WEBVTT\n'))
      .mockImplementationOnce(() => new Promise<Response>((resolve) => { finish = resolve })))
    const video = document.createElement('video')
    const onError = vi.fn()
    const renderer = createSubtitleRenderer(video, onError)
    await renderer.select('video-1', track)
    expect(renderer.isChoosing()).toBe(false)
    const next = { ...track, key: 's3' }
    const choice = renderer.select('video-1', next, [], [track, next], true, undefined, 'track-revision')
    await vi.waitFor(() => expect(finish).toBeDefined())
    renderer.detach()
    expect(video.querySelectorAll('track')).toHaveLength(0)
    expect(renderer.isChoosing()).toBe(true)
    finish(new Response('WEBVTT\n'))
    await choice
    expect(renderer.isChoosing()).toBe(false)
    expect([...video.querySelectorAll('track')].map((element) => [element.dataset.subtitleKey, element.track.mode]))
      .toEqual([['s2', 'disabled'], ['s3', 'showing']])
    expect(onError).not.toHaveBeenCalled()
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it('disables native cue paint before detaching a track during media replacement', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('WEBVTT\n')))
    const video = document.createElement('video')
    const onChoice = vi.fn()
    const renderer = createSubtitleRenderer(video, vi.fn(), onChoice)
    await renderer.select('video-1', track)
    const element = video.querySelector('track')!
    const modeAtRemoval: TextTrackMode[] = []
    const remove = element.remove.bind(element)
    vi.spyOn(element, 'remove').mockImplementation(() => {
      modeAtRemoval.push(element.track.mode)
      remove()
    })
    renderer.clear()
    expect(modeAtRemoval).toEqual(['disabled'])
    expect(onChoice).not.toHaveBeenCalled()
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it('loads sidecar ASS fonts by their own grant revision and matching source association', async () => {
    const sidecar = { ...track, key: `x${'a'.repeat(32)}`, codec: 'ass', sourceKind: 'sidecar', fontKeys: ['f5'] }
    sign.mockImplementation(async (path: string) => ({ data: path.includes('/f5/')
      ? { url: '/font?revision=font-revision', revision: 'font-revision', sourceRevision: 'source-revision' }
      : { url: '/ass?revision=sidecar-revision', revision: 'sidecar-revision', sourceRevision: 'source-revision' }
    }))
    const fetcher = vi.fn().mockImplementation(async (url: URL) => new Response(
      url.pathname === '/font' ? new Uint8Array([1, 2, 3]) : '[Script Info]'
    ))
    vi.stubGlobal('fetch', fetcher)
    const onError = vi.fn()
    const renderer = createSubtitleRenderer(document.createElement('video'), onError)
    await renderer.select('video-1', sidecar, [], [sidecar], true, undefined, 'sidecar-revision')
    expect(assInstances).toHaveLength(1)
    expect(assInstances[0].options.fonts).toEqual([new Uint8Array([1, 2, 3])])
    expect(fetcher.mock.calls.map(([url]) => (url as URL).searchParams.get('revision')))
      .toEqual(['sidecar-revision', 'font-revision'])
    expect(onError).not.toHaveBeenCalled()
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it('rejects a font grant for a changed source without replacing the current track', async () => {
    vi.stubGlobal('fetch', vi.fn().mockImplementation(async () => new Response('WEBVTT\n')))
    const video = document.createElement('video')
    const renderer = createSubtitleRenderer(video, vi.fn())
    await renderer.select('video-1', track)
    const current = video.querySelector('track')
    sign.mockImplementation(async (path: string) => ({ data: path.includes('/f5/')
      ? { url: '/font', revision: 'font-revision', sourceRevision: 'changed-source' }
      : { url: '/ass', revision: 'sidecar-revision', sourceRevision: 'source-revision' }
    }))
    const sidecar = { ...track, codec: 'ass', fontKeys: ['f5'] }
    await expect(renderer.select('video-1', sidecar, [], [sidecar], true, undefined, 'sidecar-revision'))
      .rejects.toMatchObject({ name: 'SubtitleRevisionError' })
    expect(video.querySelector('track')).toBe(current)
    renderer.dispose()
    vi.unstubAllGlobals()
  })

  it('rejects automatic placeholder restoration without hiding a genuine native-menu choice', async () => {
    let finish!: (response: Response) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>((resolve) => { finish = resolve })))
    const video = document.createElement('video')
    const list = Object.assign(new EventTarget(), {
      [Symbol.iterator]: () => Array.from(video.querySelectorAll('track'), (element) => element.track)[Symbol.iterator]()
    })
    Object.defineProperty(video, 'textTracks', { value: list })
    const onChoice = vi.fn()
    const renderer = createSubtitleRenderer(video, vi.fn(), onChoice)
    const selectedTrack = { ...track, key: 's5', title: 'Forced WebVTT', codec: 'webvtt', isForced: true }
    const preparing = renderer.select('video-1', selectedTrack, [], [track, selectedTrack])
    await vi.waitFor(() => expect(finish).toBeDefined())
    const [placeholder, selected] = Array.from(video.querySelectorAll('track'))
    placeholder.track.mode = 'showing'
    list.dispatchEvent(new Event('change'))
    finish(new Response('WEBVTT\n'))
    await preparing
    expect(placeholder.track.mode).toBe('disabled')
    expect(selected.track.mode).toBe('showing')
    expect(onChoice).not.toHaveBeenCalled()
    selected.track.mode = 'disabled'
    placeholder.track.mode = 'showing'
    list.dispatchEvent(new Event('change'))
    list.dispatchEvent(new Event('change'))
    expect(onChoice).toHaveBeenCalledExactlyOnceWith('s2')
    renderer.dispose()
    vi.unstubAllGlobals()
  })

})
