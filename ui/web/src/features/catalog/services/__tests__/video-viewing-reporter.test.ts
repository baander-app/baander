import { afterEach, describe, expect, it, vi } from 'vitest'
import type { RecordVideoProgressRequest } from '@/shared/api-client/gen/endpoints'
import { PlaybackClock } from '@/features/session/services/playback-clock'
import { VideoViewingReporter, VIEWING_FLUSH_TIMEOUT_MS } from '../video-viewing-reporter'

const epoch = Date.parse('2026-11-28T13:00:00Z')

function fixture(skew = 0) {
  let elapsed = 0
  const clock = new PlaybackClock(() => epoch + skew + elapsed, () => elapsed)
  let current = true
  const report = vi.fn<
    (videoId: string, body: RecordVideoProgressRequest, signal: AbortSignal) => Promise<void>
  >(async () => {})
  const reporter = new VideoViewingReporter('selectedVideo00000001', {
    titleKind: 'episode',
    titleId: 'selectedEpisode000001'
  }, {
    current: () => current,
    clock,
    report
  })
  return {
    reporter,
    report,
    clock,
    advance: (milliseconds: number) => { elapsed += milliseconds },
    replace: () => { current = false }
  }
}

afterEach(() => vi.useRealTimers())

describe('video viewing reports', () => {
  it('reports every thirty seconds of playback without counting paused time', async () => {
    const value = fixture()
    value.reporter.tick(10, true)
    value.advance(29_000)
    value.reporter.tick(39, true)
    await value.reporter.settled()
    expect(value.report).not.toHaveBeenCalled()
    value.advance(1_000)
    value.reporter.tick(40, true)
    await value.reporter.settled()
    expect(value.report).toHaveBeenCalledTimes(1)
    expect(value.report).toHaveBeenLastCalledWith('selectedVideo00000001', expect.objectContaining({ action: 'progress', positionSeconds: 40 }), expect.any(AbortSignal))
    value.reporter.tick(40, false)
    value.advance(90_000)
    value.reporter.tick(40, false)
    value.reporter.tick(40, true)
    value.advance(30_000)
    value.reporter.tick(70, true)
    await value.reporter.settled()
    expect(value.report).toHaveBeenCalledTimes(2)
  })

  it('serializes pause, seek and end with the observed source cursor and increasing timestamps', async () => {
    const value = fixture()
    let finishFirst!: () => void
    value.report.mockImplementationOnce(() => new Promise(resolve => { finishFirst = resolve }))
    value.reporter.action('pause', 123)
    value.reporter.action('seek', 170)
    value.reporter.action('end', 200)
    await Promise.resolve()
    expect(value.report).toHaveBeenCalledTimes(1)
    finishFirst()
    await value.reporter.settled()
    expect(value.report.mock.calls.map(call => call[1])).toEqual([
      {
        titleKind: 'episode',
        titleId: 'selectedEpisode000001',
        action: 'pause',
        positionSeconds: 123,
        reportedAt: '2026-11-28T13:00:00.000Z'
      },
      {
        titleKind: 'episode',
        titleId: 'selectedEpisode000001',
        action: 'seek',
        positionSeconds: 170,
        reportedAt: '2026-11-28T13:00:00.001Z'
      },
      {
        titleKind: 'episode',
        titleId: 'selectedEpisode000001',
        action: 'end',
        positionSeconds: 200,
        reportedAt: '2026-11-28T13:00:00.002Z'
      }
    ])
  })

  it('keeps a queued observation unchanged when registration corrects the current reporter backwards', async () => {
    const value = fixture(20_000)
    let finishFirst!: () => void
    value.report.mockImplementationOnce(() => new Promise(resolve => { finishFirst = resolve }))
    value.reporter.action('seek', 40)
    await Promise.resolve()
    expect(value.report).toHaveBeenCalledTimes(1)

    value.advance(1_000)
    value.clock.observe(new Date(epoch + 1_000).toUTCString(), value.clock.elapsed())
    value.reporter.action('pause', 41)
    finishFirst()
    await value.reporter.settled()

    expect(value.report.mock.calls.map(call => [call[1].positionSeconds, call[1].reportedAt])).toEqual([
      [40, '2026-11-28T13:00:20.000Z'],
      [41, '2026-11-28T13:00:01.000Z']
    ])
  })

  it('dates a completion queued behind a pending report before a manual mark and a behind-clock handoff pause after it', async () => {
    const source = fixture(20_000)
    const receiver = fixture(-20_000)
    source.advance(50)
    source.clock.observe(new Date(epoch).toUTCString(), 0)
    let finishPause!: () => void
    source.report.mockImplementationOnce(() => new Promise(resolve => { finishPause = resolve }))
    source.reporter.action('pause', 170)
    await Promise.resolve()
    source.advance(100)
    source.reporter.action('end', 180)
    await Promise.resolve()
    expect(source.report).toHaveBeenCalledTimes(1)

    const manualMark = epoch + 200
    receiver.advance(3_000)
    receiver.clock.observe(new Date(epoch + 3_000).toUTCString(), receiver.clock.elapsed())
    receiver.advance(2_000)
    receiver.reporter.action('pause', 45)
    await receiver.reporter.settled()
    expect(receiver.report).toHaveBeenCalledExactlyOnceWith('selectedVideo00000001',
      expect.objectContaining({ action: 'pause', positionSeconds: 45, reportedAt: '2026-11-28T13:00:05.000Z' }),
      expect.any(AbortSignal))
    expect(Date.parse(receiver.report.mock.calls[0][1].reportedAt)).toBeGreaterThan(manualMark)

    source.advance(6_000)
    finishPause()
    await source.reporter.settled()
    expect(source.report).toHaveBeenCalledTimes(2)
    expect(source.report).toHaveBeenLastCalledWith('selectedVideo00000001',
      expect.objectContaining({ action: 'end', positionSeconds: 180, reportedAt: '2026-11-28T13:00:00.100Z' }),
      expect.any(AbortSignal))
    expect(Date.parse(source.report.mock.calls[1][1].reportedAt)).toBeLessThan(manualMark)
  })

  it('drops an action queued behind a pending report once its media is replaced', async () => {
    const value = fixture()
    let finish!: () => void
    value.report.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
    value.reporter.action('pause', 50)
    value.reporter.action('seek', 80)
    await Promise.resolve()
    value.replace()
    finish()
    await value.reporter.settled()
    expect(value.report).toHaveBeenCalledExactlyOnceWith('selectedVideo00000001',
      expect.objectContaining({ action: 'pause', positionSeconds: 50 }),
      expect.any(AbortSignal))
  })

  it('aborts pending work and ignores queued actions on disposal', async () => {
    const value = fixture()
    value.reporter.action('pause', 50)
    await value.reporter.settled()
    const signal = value.report.mock.calls[0][2]
    value.reporter.dispose()
    value.reporter.action('end', 200)
    await value.reporter.settled()
    expect(signal.aborted).toBe(true)
    expect(value.report).toHaveBeenCalledTimes(1)
  })

  it('keeps reporting after a report fails', async () => {
    const value = fixture()
    value.report.mockRejectedValueOnce(new Error('No response'))
    value.reporter.action('pause', 30)
    await value.reporter.settled()
    value.reporter.action('pause', 40)
    await value.reporter.settled()
    expect(value.report.mock.calls.map(call => call[1].positionSeconds)).toEqual([30, 40])
  })
})


describe('bounded final viewing reports', () => {
  it('releases media transport when the report never settles', async () => {
    vi.useFakeTimers()
    const value = fixture()
    value.report.mockImplementationOnce(() => new Promise(() => {}))
    value.reporter.action('pause', 30)
    await vi.advanceTimersByTimeAsync(0)
    const blockedSignal = value.report.mock.calls[0][2]
    let released = false
    const flushing = value.reporter.flush().then(() => { released = true })
    await vi.advanceTimersByTimeAsync(VIEWING_FLUSH_TIMEOUT_MS - 1)
    expect(released).toBe(false)
    await vi.advanceTimersByTimeAsync(1)
    await flushing
    await value.reporter.settled()
    expect(released).toBe(true)
    expect(blockedSignal.aborted).toBe(true)
    expect(vi.getTimerCount()).toBe(0)
    value.reporter.action('seek', 50)
    await value.reporter.settled()
    expect(value.report).toHaveBeenLastCalledWith(
      'selectedVideo00000001',
      expect.objectContaining({
        action: 'seek',
        positionSeconds: 50,
        reportedAt: '2026-11-28T13:00:00.001Z'
      }),
      expect.any(AbortSignal)
    )
  })

  it('releases an aborted media switch immediately and keeps future observations usable', async () => {
    vi.useFakeTimers()
    const value = fixture()
    value.report.mockImplementationOnce(() => new Promise(() => {}))
    value.reporter.action('pause', 30)
    await vi.advanceTimersByTimeAsync(0)
    const switchRequest = new AbortController()
    const flushing = value.reporter.flush(switchRequest.signal)
    switchRequest.abort()
    await flushing
    await value.reporter.settled()
    expect(vi.getTimerCount()).toBe(0)
    expect(value.report.mock.calls[0][2].aborted).toBe(true)
    value.reporter.action('pause', 40)
    await value.reporter.settled()
    expect(value.report.mock.calls.map(call => call[1].positionSeconds)).toEqual([30, 40])
  })

  it('cancels its flush deadline and pending work on disposal', async () => {
    vi.useFakeTimers()
    const value = fixture()
    value.report.mockImplementationOnce(() => new Promise(() => {}))
    value.reporter.action('pause', 30)
    value.reporter.action('seek', 60)
    await vi.advanceTimersByTimeAsync(0)
    const flushing = value.reporter.flush()
    expect(vi.getTimerCount()).toBe(1)
    value.reporter.dispose()
    await flushing
    await value.reporter.settled()
    expect(value.report.mock.calls[0][2].aborted).toBe(true)
    expect(value.report).toHaveBeenCalledTimes(1)
    expect(vi.getTimerCount()).toBe(0)
  })
})
