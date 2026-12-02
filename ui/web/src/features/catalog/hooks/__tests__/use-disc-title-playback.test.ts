import { act, cleanup, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { DiscMenuTitle } from '../../api/disc-menu-api'
import { useVideoPresentation } from '../../stores/video-presentation-store'
import { initialVideoSettings, type VideoPresentationCommands } from '../video-presentation'
import { useDiscTitlePlayback } from '../use-disc-title-playback'

const information = vi.hoisted(() => ({
  data: undefined as unknown
}))

vi.mock('../use-video-playback-information', () => ({
  useVideoPlaybackInformation: () => ({ data: information.data })
}))

const TITLE: DiscMenuTitle = {
  videoPublicId: 'feature-video',
  number: 1,
  sequence: 1,
  chapter: 17,
  startSeconds: 3819.673333,
  audioStream: 1,
  audioLanguage: 'es',
  subtitleStream: 1,
  subtitleLanguage: 'es'
}

const TRACKS = {
  qualityChoices: [],
  audioTracks: [
    { index: 1, language: 'eng', title: null, codec: 'ac3', channels: 6, isDefault: true },
    { index: 2, language: 'spa', title: null, codec: 'ac3', channels: 6, isDefault: false }
  ],
  subtitleTracks: [
    { key: 's3', index: 3, sourceKind: 'embedded', fontKeys: [], isSdh: false, language: 'eng', title: null, codec: 'dvd_subtitle', isDefault: false, isForced: false, isText: false },
    { key: 's4', index: 4, sourceKind: 'embedded', fontKeys: [], isSdh: false, language: 'spa', title: null, codec: 'dvd_subtitle', isDefault: false, isForced: false, isText: false }
  ],
  chapters: [],
  preview: { state: 'unavailable', url: null, interval: 0, width: 0, height: 0, columns: 0, count: 0 }
}

let commands: VideoPresentationCommands

beforeEach(() => {
  information.data = TRACKS
  commands = {
    setQuality: vi.fn().mockResolvedValue(undefined),
    setSubtitle: vi.fn(),
    setSubtitleOffset: vi.fn(),
    setAudio: vi.fn().mockResolvedValue(undefined)
  }
  useVideoPresentation.getState().publish({
    ...initialVideoSettings(),
    videoId: 'feature-video',
    state: 'playing',
    commands,
    controlsAvailable: true,
    audioOffsetMs: 40,
    subtitles: [{ id: 's3', label: 'English' }, { id: 's4', label: 'Spanish' }]
  })
})

afterEach(() => {
  cleanup()
  useVideoPresentation.getState().publish({ videoId: '', state: null, commands: null, controlsAvailable: false })
})

describe('useDiscTitlePlayback', () => {
  it('selects the audio and subtitle the disc menu chose once per started title', () => {
    const { rerender } = renderHook(({ title }) => useDiscTitlePlayback(title, vi.fn()), {
      initialProps: { title: TITLE }
    })

    expect(commands.setAudio).toHaveBeenCalledExactlyOnceWith(2, 40)
    expect(commands.setSubtitle).toHaveBeenCalledExactlyOnceWith('s4')

    act(() => useVideoPresentation.getState().publish({ subtitle: 's4', subtitles: [{ id: 's4', label: 'Spanish' }] }))
    rerender({ title: { ...TITLE } })

    expect(commands.setAudio).toHaveBeenCalledTimes(1)

    rerender({ title: { ...TITLE, sequence: 2, audioStream: 0, audioLanguage: 'en', subtitleStream: null, subtitleLanguage: null } })

    expect(commands.setAudio).toHaveBeenLastCalledWith(1, 40)
    expect(commands.setSubtitle).toHaveBeenLastCalledWith('off')
  })

  it('waits until the local player presents the title and leaves a subtitle it cannot select', () => {
    act(() => useVideoPresentation.getState().publish({ videoId: 'trailer-video', subtitles: [] }))
    renderHook(() => useDiscTitlePlayback(TITLE, vi.fn()))

    expect(commands.setAudio).not.toHaveBeenCalled()

    act(() => useVideoPresentation.getState().publish({ videoId: 'feature-video' }))

    expect(commands.setAudio).toHaveBeenCalledExactlyOnceWith(2, 40)
    expect(commands.setSubtitle).not.toHaveBeenCalled()
  })

  it('reports the end of the title only while the player presents it', () => {
    const onEnded = vi.fn()
    renderHook(() => useDiscTitlePlayback(TITLE, onEnded))

    act(() => useVideoPresentation.getState().publish({ videoId: 'trailer-video', state: 'ended' }))

    expect(onEnded).not.toHaveBeenCalled()

    act(() => useVideoPresentation.getState().publish({ videoId: 'feature-video', state: 'ended' }))

    expect(onEnded).toHaveBeenCalledTimes(1)
  })

  it('waits for a new title on the same video to start before reporting its end or choosing its tracks', () => {
    const onEnded = vi.fn()
    const { rerender } = renderHook(({ title }) => useDiscTitlePlayback(title, onEnded), {
      initialProps: { title: TITLE }
    })
    act(() => useVideoPresentation.getState().publish({ subtitle: 's4' }))
    act(() => useVideoPresentation.getState().publish({ state: 'ended' }))

    expect(onEnded).toHaveBeenCalledTimes(1)

    vi.mocked(commands.setAudio).mockClear()
    vi.mocked(commands.setSubtitle).mockClear()
    const next = { ...TITLE, sequence: 2, audioStream: 0, audioLanguage: 'en', subtitleStream: null, subtitleLanguage: null }
    rerender({ title: next })

    expect(onEnded).toHaveBeenCalledTimes(1)
    expect(commands.setAudio).not.toHaveBeenCalled()
    expect(commands.setSubtitle).not.toHaveBeenCalled()

    act(() => useVideoPresentation.getState().publish({ state: 'preparing' }))

    expect(commands.setAudio).toHaveBeenCalledExactlyOnceWith(1, 40)
    expect(commands.setSubtitle).toHaveBeenCalledExactlyOnceWith('off')
    expect(onEnded).toHaveBeenCalledTimes(1)

    act(() => useVideoPresentation.getState().publish({ state: 'ended' }))

    expect(onEnded).toHaveBeenCalledTimes(2)
  })

  it('reports no end for a title whose video still shows the end of an earlier playback', () => {
    const onEnded = vi.fn()
    act(() => useVideoPresentation.getState().publish({ videoId: 'trailer-video', state: 'ended' }))
    renderHook(() => useDiscTitlePlayback(TITLE, onEnded))

    act(() => useVideoPresentation.getState().publish({ videoId: 'feature-video' }))

    expect(onEnded).not.toHaveBeenCalled()
    expect(commands.setAudio).not.toHaveBeenCalled()

    act(() => useVideoPresentation.getState().publish({ state: 'playing' }))
    act(() => useVideoPresentation.getState().publish({ state: 'ended' }))

    expect(commands.setAudio).toHaveBeenCalledExactlyOnceWith(2, 40)
    expect(onEnded).toHaveBeenCalledTimes(1)
  })

  it('treats the first title of a new menu session as a new start on a video that still shows the end of the last one', () => {
    const onEnded = vi.fn()
    const { rerender } = renderHook(({ title }: { title: DiscMenuTitle | null }) => useDiscTitlePlayback(title, onEnded), {
      initialProps: { title: TITLE as DiscMenuTitle | null }
    })
    act(() => useVideoPresentation.getState().publish({ audioStreamIndex: 2, subtitle: 's4' }))
    act(() => useVideoPresentation.getState().publish({ state: 'ended' }))

    expect(onEnded).toHaveBeenCalledTimes(1)

    rerender({ title: null })
    act(() => useVideoPresentation.getState().publish({ audioStreamIndex: 1, subtitle: 'off' }))
    vi.mocked(commands.setAudio).mockClear()
    vi.mocked(commands.setSubtitle).mockClear()
    rerender({ title: { ...TITLE } })

    expect(onEnded).toHaveBeenCalledTimes(1)
    expect(commands.setAudio).not.toHaveBeenCalled()

    act(() => useVideoPresentation.getState().publish({ state: 'preparing' }))

    expect(commands.setAudio).toHaveBeenCalledExactlyOnceWith(2, 40)
    expect(commands.setSubtitle).toHaveBeenCalledExactlyOnceWith('s4')

    act(() => useVideoPresentation.getState().publish({ state: 'ended' }))

    expect(onEnded).toHaveBeenCalledTimes(2)
  })

  it('does nothing without a disc title', () => {
    const onEnded = vi.fn()
    renderHook(() => useDiscTitlePlayback(null, onEnded))

    act(() => useVideoPresentation.getState().publish({ state: 'ended' }))

    expect(commands.setAudio).not.toHaveBeenCalled()
    expect(onEnded).not.toHaveBeenCalled()
  })
})
