import { act, renderHook } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { PlaybackIntentRefused } from '@/features/session/services/playback-execution'
import { useAutoSkipIntro } from '../use-auto-skip-intro'
import { activeIntroSegment } from '../use-video-intro-segments'

const { request, reportError } = vi.hoisted(() => ({
  request: vi.fn(),
  reportError: vi.fn()
}))
vi.mock('@/features/session/services/playback-execution', async importOriginal => ({
  ...await importOriginal<typeof import('@/features/session/services/playback-execution')>(),
  requestPlayback: request
}))
vi.mock('../../stores/video-presentation-store', () => ({
  useVideoPresentation: { getState: () => ({ reportError }) }
}))
const segments = [
  { episodePublicId: 'first', type: 'intro' as const, start: 490, end: 580 },
  { episodePublicId: 'second', type: 'intro' as const, start: 1490, end: 1580 }
]
const initial = {
  source: 'file:first',
  target: {
    videoId: 'file',
    viewing: { titleKind: 'episode' as const, titleId: 'first' },
    destinationId: 'destination',
    incarnationId: 'local'
  },
  segments,
  position: 490,
  duration: 1800,
  pendingSeekPosition: null as number | null,
  enabled: true,
  playing: true,
  ownsPresentation: true
}
beforeEach(() => {
  request.mockReset().mockResolvedValue(undefined)
  reportError.mockReset()
})

describe('intro interval membership', () => {
  it('uses inclusive starts and exclusive ends, including a later episode in a shared file', () => {
    expect(activeIntroSegment(segments, 489, 1800)).toBeUndefined()
    expect(activeIntroSegment(segments, 490, 1800)).toBe(segments[0])
    expect(activeIntroSegment(segments, 580, 1800)).toBeUndefined()
    expect(activeIntroSegment(segments, 1490, 1800)).toBe(segments[1])
    expect(activeIntroSegment(segments, 500, 550)).toBeUndefined()
    expect(activeIntroSegment([], 500, 1800)).toBeUndefined()
    expect(activeIntroSegment(segments, 500, Infinity)).toBeUndefined()
    expect(activeIntroSegment([{ ...segments[0], start: -1 }], 500, 1800)).toBeUndefined()
  })
})

describe('automatic intro skip', () => {
  it('skips a resume inside the intro once and allows deliberate reentry', async () => {
    const hook = renderHook(useAutoSkipIntro, { initialProps: initial })
    await act(async () => {})
    expect(request).toHaveBeenCalledWith({ action: 'seek-intro', position: 580, expected: initial.target })
    hook.rerender({ ...initial, position: 510 })
    expect(request).toHaveBeenCalledTimes(1)
    hook.rerender({ ...initial, position: 580 })
    hook.rerender({ ...initial, position: 500 })
    expect(request).toHaveBeenCalledTimes(2)
  })

  it.each(['enabled', 'playing', 'ownsPresentation'] as const)('waits until %s is true', key => {
    const hook = renderHook(useAutoSkipIntro, { initialProps: { ...initial, [key]: false } })
    expect(request).not.toHaveBeenCalled()
    hook.rerender(initial)
    expect(request).toHaveBeenCalledOnce()
  })

  it('does not replace an outstanding seek', () => {
    const hook = renderHook(useAutoSkipIntro, {
      initialProps: { ...initial, pendingSeekPosition: 510 as number | null }
    })
    expect(request).not.toHaveBeenCalled()
    hook.rerender(initial)
    expect(request).toHaveBeenCalledOnce()
  })

  it('keeps one seek in flight while the clock and metadata refresh', async () => {
    let finish: (() => void) | undefined
    request.mockImplementation(() => new Promise<void>(resolve => { finish = resolve }))
    const hook = renderHook(useAutoSkipIntro, { initialProps: initial })
    hook.rerender({ ...initial, position: 510, segments: [...segments] })
    hook.rerender({ ...initial, position: 520, pendingSeekPosition: 580 })
    expect(request).toHaveBeenCalledOnce()
    await act(async () => { finish?.() })
    hook.rerender({ ...initial, position: 530 })
    expect(request).toHaveBeenCalledOnce()
  })

  it('reports a rejection without retrying each clock tick', async () => {
    const error = new Error('Seek rejected')
    request.mockRejectedValue(error)
    const hook = renderHook(useAutoSkipIntro, { initialProps: initial })
    await act(async () => {})
    hook.rerender({ ...initial, position: 501 })
    expect(reportError).toHaveBeenCalledWith(error)
    expect(request).toHaveBeenCalledOnce()
  })

  it('reports nothing for a skip the session refused because its source or destination changed', async () => {
    request.mockRejectedValue(new PlaybackIntentRefused('The intro source or destination has changed.'))
    renderHook(useAutoSkipIntro, { initialProps: initial })
    await act(async () => {})
    expect(request).toHaveBeenCalledOnce()
    expect(reportError).not.toHaveBeenCalled()
  })

  it('scopes eligibility to source, viewing context and corrected boundaries', async () => {
    const hook = renderHook(useAutoSkipIntro, { initialProps: initial })
    await act(async () => {})
    hook.rerender({ ...initial, source: 'file:second' })
    await act(async () => {})
    hook.rerender({ ...initial, source: 'alternate:second' })
    await act(async () => {})
    hook.rerender({ ...initial, segments: [{ ...segments[0], end: 590 }] })
    expect(request).toHaveBeenCalledTimes(4)
    expect(request).toHaveBeenLastCalledWith({ action: 'seek-intro', position: 590, expected: initial.target })
  })
})
