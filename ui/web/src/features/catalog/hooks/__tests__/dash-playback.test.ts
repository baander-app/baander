import { beforeEach, describe, expect, it, vi } from 'vitest'
import { attachDashPlayback } from '../dash-playback'

const mock = vi.hoisted(() => ({
  initialize: vi.fn(),
  enableText: vi.fn(),
  destroy: vi.fn(),
  callbacks: new Map<string, (event?: unknown) => void>(),
  getRepresentationsByType: vi.fn(() => [{ id: 'v1', height: 720, bandwidth: 1250000 }]),
  getCurrentRepresentationForType: vi.fn(() => ({ id: 'v1', height: 720 })),
  setRepresentationForTypeById: vi.fn(),
  updateSettings: vi.fn()
}))

vi.mock('dashjs', () => ({
  MediaPlayer: Object.assign(() => ({ create: () => ({
    ...mock,
    on: (name: string, callback: (event?: unknown) => void) => mock.callbacks.set(name, callback)
  }) }), { events: { STREAM_INITIALIZED: 'ready', QUALITY_CHANGE_RENDERED: 'quality', ERROR: 'error' },
    errors: { MANIFEST_LOADER_LOADING_FAILURE_ERROR_CODE: 11, FRAGMENT_LOADER_LOADING_FAILURE_ERROR_CODE: 17 } })
}))

describe('DASH playback attachment', () => {
  beforeEach(() => { vi.clearAllMocks(); mock.callbacks.clear() })

  it('attaches the negotiated MPD and waits for the stream before restoring playback', async () => {
    const video = document.createElement('video')
    const ready = vi.fn()
    const quality = vi.fn()
    const url = 'https://baander.app/manifest.mpd?exp=1234'
    const stop = attachDashPlayback({ video, url, position: 6, onReady: ready, onError: vi.fn(), onQualityChoices: quality })
    await vi.waitFor(() => expect(mock.initialize).toHaveBeenCalledWith(video, url, false, 6))
    expect(ready).not.toHaveBeenCalled()
    mock.callbacks.get('ready')?.()
    expect(ready).toHaveBeenCalledOnce()
    expect(quality).toHaveBeenCalledWith([{ id: 'v1', label: '720p' }], '720p')
    stop()
    mock.callbacks.get('ready')?.()
    expect(ready).toHaveBeenCalledOnce()
    expect(mock.destroy).toHaveBeenCalledOnce()
  })

  it('reports a failed MPD load once and releases the attachment', async () => {
    const onError = vi.fn()
    const stop = attachDashPlayback({ video: document.createElement('video'), url: '/manifest.mpd',
      position: 0, onReady: vi.fn(), onError })
    await vi.waitFor(() => expect(mock.initialize).toHaveBeenCalled())
    mock.callbacks.get('error')?.({ error: { code: 11 } })
    mock.callbacks.get('error')?.({ error: { code: 11 } })
    stop()
    expect(onError).toHaveBeenCalledExactlyOnceWith('network')
    expect(mock.destroy).toHaveBeenCalledOnce()
  })
  it('releases legacy caption selection once when catalogue ownership takes over', async () => {
    const video = document.createElement('video')
    const events = new EventTarget()
    const tracks = Object.assign([], {
      addEventListener: events.addEventListener.bind(events),
      removeEventListener: vi.fn(events.removeEventListener.bind(events))
    })
    Object.defineProperty(video, 'textTracks', { value: tracks })
    let release: (() => void) | undefined
    const stop = attachDashPlayback({
      video, url: '/manifest.mpd', position: 0, onReady: vi.fn(), onError: vi.fn(),
      getSubtitlePreference: () => 'off', onSubtitlePreferenceChange: vi.fn(),
      onPresentationControls: (controls) => { release = controls.releaseSubtitles }
    })
    await vi.waitFor(() => expect(mock.initialize).toHaveBeenCalled())
    mock.callbacks.get('ready')?.()
    release?.()
    release?.()
    expect(mock.enableText).toHaveBeenCalledExactlyOnceWith(false)
    expect(tracks.removeEventListener).toHaveBeenCalledWith('change', expect.any(Function))
    stop()
  })

})
