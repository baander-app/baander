import { AxiosError, type AxiosResponse } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { ListeningReporter } from '../listening-reporter'
import type { ListeningPlace, ListeningPositions, ListeningReport } from '../listening-positions'

const { departures, prepare, send } = vi.hoisted(() => ({
  departures: new Set<() => void>(),
  prepare: vi.fn(),
  send: vi.fn(),
}))

vi.mock('@/shared/api-client/keepalive-request', () => ({
  prepareKeepaliveRequest: prepare,
  sendKeepaliveRequest: send,
  onPageDeparture: (depart: () => void) => {
    departures.add(depart)
    return () => { departures.delete(depart) }
  },
  onAccessTokenChange: () => () => undefined,
}))

const at = (seconds: number): ListeningPlace => ({ file: 'part1', offsetMs: seconds * 1000 })
const request = { method: 'PUT', url: 'https://baander.app/position', headers: {} }

let report: ReturnType<typeof vi.fn<(itemId: string, report: ListeningReport) => Promise<unknown>>>
let reporter: ListeningReporter

/** Plays for so many seconds, with four updates of the time in each. */
async function play(from: number, seconds: number): Promise<void> {
  for (let quarter = 0; quarter <= seconds * 4; quarter++) {
    reporter.play(at(from + quarter / 4))
    await vi.advanceTimersByTimeAsync(250)
  }
}

const reported = () => report.mock.calls.map(([, { offsetMs }]) => offsetMs / 1000)

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-30T08:00:00Z') })
  departures.clear()
  prepare.mockReset().mockResolvedValue(request)
  send.mockReset()
  report = vi.fn<(itemId: string, report: ListeningReport) => Promise<unknown>>().mockResolvedValue(undefined)
  const positions = { report, reportPath: () => '/position' } as Partial<ListeningPositions> as ListeningPositions
  reporter = new ListeningReporter('book', positions)
})

afterEach(() => {
  reporter.close()
  vi.useRealTimers()
})

describe('the reports of a listening position', () => {
  it('go out every 30 seconds of play', async () => {
    await play(100, 65)

    expect(reported()).toEqual([130, 160])
    expect(report.mock.calls[0]).toEqual(['book', { file: 'part1', offsetMs: 130_000, observedAt: '2026-12-30T08:00:30.000Z' }])
  })

  it('say at once where play stopped, and where a seek went', async () => {
    await play(100, 5)
    reporter.stand(at(105))
    await vi.advanceTimersByTimeAsync(0)
    reporter.stand(at(400))
    await vi.advanceTimersByTimeAsync(0)

    expect(reported()).toEqual([105, 400])
  })

  it('are dated one after another, also within one millisecond', async () => {
    reporter.stand(at(1))
    reporter.stand(at(2))
    reporter.stand(at(3))
    await vi.advanceTimersByTimeAsync(0)

    const times = report.mock.calls.map(([, { observedAt }]) => Date.parse(observedAt))
    expect(times).toEqual([...times].sort((first, second) => first - second))
    expect(new Set(times).size).toBe(times.length)
    expect(reported().at(-1)).toBe(3)
  })

  it('are sent later when the server was out of reach, the newest one alone', async () => {
    report.mockRejectedValueOnce(new Error('offline')).mockRejectedValueOnce(new Error('offline'))
    reporter.stand(at(10))
    await vi.advanceTimersByTimeAsync(0)
    reporter.stand(at(20))
    await vi.advanceTimersByTimeAsync(0)
    expect(reported()).toEqual([10, 20])

    window.dispatchEvent(new Event('online'))
    await vi.advanceTimersByTimeAsync(0)
    expect(reported()).toEqual([10, 20, 20])

    await vi.advanceTimersByTimeAsync(120_000)
    expect(report).toHaveBeenCalledTimes(3)
  })

  it('are tried again by themselves, also after the book was closed', async () => {
    report.mockRejectedValueOnce(new Error('offline'))
    reporter.stand(at(10))
    reporter.close()
    await vi.advanceTimersByTimeAsync(0)
    expect(report).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(30_000)
    expect(reported()).toEqual([10, 10])
  })

  it('end when the server refuses one, as for a book that has gone', async () => {
    report.mockRejectedValue(new AxiosError('Not found', undefined, undefined, undefined, { status: 404 } as AxiosResponse))
    reporter.stand(at(10))
    await vi.advanceTimersByTimeAsync(120_000)

    expect(report).toHaveBeenCalledTimes(1)
  })

  it('stay with the account that listened', async () => {
    report.mockRejectedValueOnce(new Error('offline'))
    reporter.stand(at(10))
    await vi.advanceTimersByTimeAsync(0)
    synchronizeOwnership('another-account')
    window.dispatchEvent(new Event('online'))
    await vi.advanceTimersByTimeAsync(60_000)
    departures.forEach(depart => depart())
    synchronizeOwnership(null)

    expect(report).toHaveBeenCalledTimes(1)
    expect(send).not.toHaveBeenCalled()
  })

  it('leave with the page from a request that was signed ahead', async () => {
    await play(100, 12)
    departures.forEach(depart => depart())

    expect(prepare).toHaveBeenCalledWith('PUT', '/position')
    expect(send).toHaveBeenCalledExactlyOnceWith(request, {
      file: 'part1',
      offsetMs: 112_000,
      observedAt: expect.stringMatching(/^2026-12-30T08:00:12/),
    })
  })

  it('sign that request again before the server would refuse its age', async () => {
    await play(0, 50)

    expect(prepare.mock.calls.length).toBeGreaterThanOrEqual(3)
  })

  it('say nothing on leaving once the last one has arrived', async () => {
    await play(100, 12)
    reporter.stand(at(112))
    await vi.advanceTimersByTimeAsync(0)
    departures.forEach(depart => depart())

    expect(send).not.toHaveBeenCalled()
  })
})
