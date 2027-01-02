import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import MockAdapter from 'axios-mock-adapter'

const keepalive = vi.hoisted(() => ({
  departures: new Set<() => void>(),
  tokenChanges: new Set<() => void>(),
}))
vi.mock('@/shared/api-client/keepalive-request', () => ({
  prepareKeepaliveRequest: vi.fn(),
  sendKeepaliveRequest: vi.fn(),
  onPageDeparture: (depart: () => void) => {
    keepalive.departures.add(depart)
    return () => { keepalive.departures.delete(depart) }
  },
  onAccessTokenChange: (listener: () => void) => {
    keepalive.tokenChanges.add(listener)
    return () => { keepalive.tokenChanges.delete(listener) }
  },
}))

import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { prepareKeepaliveRequest, sendKeepaliveRequest } from '@/shared/api-client/keepalive-request'
import { PositionReporter } from '../position-reporter'

const POSITION = '/api/reading/issues/issue-1/position'
const NOON = '2026-12-29T12:00:00.000Z'

let api: MockAdapter
let reporter: PositionReporter<{ page: number }, unknown>
const onReported = vi.fn()
const reports = () => api.history.put.map(({ data }) => JSON.parse(data as string) as { page: number; observedAt: string })
const leaveBrowser = () => { for (const depart of keepalive.departures) depart() }

beforeEach(() => {
  vi.useFakeTimers({ now: new Date(NOON) })
  api = new MockAdapter(AXIOS_INSTANCE)
  api.onPut(POSITION).reply(200, { data: { page: 12, readAt: null, updatedAt: NOON } })
  let signed = 0
  vi.mocked(sendKeepaliveRequest).mockReset()
  vi.mocked(prepareKeepaliveRequest).mockReset().mockImplementation(async (method, path) => (
    { method, url: path, headers: { DPoP: `proof-${++signed}` } }
  ))
  onReported.mockReset()
  reporter = new PositionReporter(POSITION, onReported)
})

afterEach(() => {
  reporter.close()
  api.restore()
  vi.useRealTimers()
})

describe('position reports', () => {
  it('sends one report for ten quick turns, a second after the last one', async () => {
    for (let page = 3; page <= 12; page++) {
      reporter.stand({ page })
      await vi.advanceTimersByTimeAsync(100)
    }
    expect(reports()).toEqual([])
    await vi.advanceTimersByTimeAsync(1000)

    expect(reports()).toEqual([{ page: 12, observedAt: '2026-12-29T12:00:00.900Z' }])
    expect(onReported).toHaveBeenCalledExactlyOnceWith({ page: 12, readAt: null, updatedAt: NOON })
  })

  it('tells once that three reports in a row have failed, and once that one came through again', async () => {
    const onLost = vi.fn()
    vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    reporter.close()
    reporter = new PositionReporter(POSITION, onReported, undefined, onLost)
    const turnTo = async (page: number) => {
      reporter.stand({ page })
      await vi.advanceTimersByTimeAsync(1000)
    }
    api.onPut(POSITION).networkError()
    await turnTo(2)
    await turnTo(3)
    expect(onLost).not.toHaveBeenCalled()
    await turnTo(4)
    await turnTo(5)
    expect(onLost).toHaveBeenCalledExactlyOnceWith(true)

    api.onPut(POSITION).reply(200, { data: {} })
    await turnTo(6)
    await turnTo(7)
    expect(onLost.mock.calls).toEqual([[true], [false]])
  })

  it('reports at once when the reader closes, and only what was not reported', async () => {
    reporter.stand({ page: 12 })
    reporter.close()
    await vi.advanceTimersByTimeAsync(0)
    expect(reports()).toEqual([{ page: 12, observedAt: NOON }])

    reporter = new PositionReporter(POSITION, onReported)
    reporter.stand({ page: 13 })
    await vi.advanceTimersByTimeAsync(1000)
    reporter.close()
    await vi.advanceTimersByTimeAsync(5000)
    expect(reports()).toHaveLength(2)
  })

  it('sends the report signed ahead when the browser leaves before it was confirmed', async () => {
    reporter.stand({ page: 12 })
    await vi.advanceTimersByTimeAsync(200)
    leaveBrowser()
    await vi.advanceTimersByTimeAsync(2000)

    expect(sendKeepaliveRequest).toHaveBeenCalledExactlyOnceWith(
      { method: 'PUT', url: POSITION, headers: { DPoP: 'proof-1' } },
      { page: 12, observedAt: NOON },
    )
    expect(reports()).toEqual([])
  })

  it('sends nothing on leaving when the server knows the page', async () => {
    reporter.stand({ page: 12 })
    await vi.advanceTimersByTimeAsync(1000)
    leaveBrowser()
    expect(sendKeepaliveRequest).not.toHaveBeenCalled()
  })

  it('drops a report that the server refuses for good, and says why while it is open', async () => {
    const onRefused = vi.fn()
    api.reset()
    api.onPut(POSITION).reply(409, { error: { details: { reason: 'book_changed' } } })
    reporter.close()
    reporter = new PositionReporter(POSITION, onReported, onRefused)
    reporter.stand({ page: 12 })
    await vi.advanceTimersByTimeAsync(1000)
    expect(onRefused).toHaveBeenCalledOnce()
    leaveBrowser()
    expect(sendKeepaliveRequest).not.toHaveBeenCalled()

    reporter.stand({ page: 13 })
    reporter.close()
    await vi.advanceTimersByTimeAsync(0)
    expect(onRefused).toHaveBeenCalledOnce()
  })

  it('keeps a report that failed for the way out', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    api.reset()
    api.onPut(POSITION).networkError()
    reporter.stand({ page: 12 })
    await vi.advanceTimersByTimeAsync(1000)
    expect(onReported).not.toHaveBeenCalled()
    leaveBrowser()
    expect(sendKeepaliveRequest).toHaveBeenCalledOnce()
  })

  it('signs again when the proof has aged or the access token changed', async () => {
    reporter.stand({ page: 12 })
    await vi.advanceTimersByTimeAsync(10_000)
    reporter.stand({ page: 13 })
    expect(prepareKeepaliveRequest).toHaveBeenCalledOnce()
    await vi.advanceTimersByTimeAsync(15_000)
    reporter.stand({ page: 14 })
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(2)
    for (const changed of keepalive.tokenChanges) changed()
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(3)
    await vi.advanceTimersByTimeAsync(0)
    leaveBrowser()
    expect(vi.mocked(sendKeepaliveRequest).mock.calls[0][0].headers).toEqual({ DPoP: 'proof-3' })
  })
})
