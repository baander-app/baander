import MockAdapter from 'axios-mock-adapter'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { fetchPagePicture, PAGE_WIDTHS } from '../reader-api'

const PAGE = '/api/reading/issues/issue-1/pages/9'
let api: MockAdapter

beforeEach(() => {
  vi.useFakeTimers()
  api = new MockAdapter(AXIOS_INSTANCE)
})

afterEach(() => {
  api.restore()
  vi.useRealTimers()
})

const picture = (signal = new AbortController().signal) => {
  const wantedSince = Date.now()
  return fetchPagePicture('issue-1', 9, PAGE_WIDTHS.usual, signal, () => wantedSince)
}

it('asks again for a page that the server is still drawing', async () => {
  api.onGet(PAGE).replyOnce(503, undefined, { 'retry-after': '2' }).onGet(PAGE).replyOnce(200, new Blob(['page']))

  const drawn = picture()
  await vi.advanceTimersByTimeAsync(1_900)
  expect(api.history.get).toHaveLength(1)
  await vi.advanceTimersByTimeAsync(200)

  await expect(drawn).resolves.toBeInstanceOf(Blob)
})

it('asks for a page that is not drawn yet for a minute', async () => {
  api.onGet(PAGE).reply(503, undefined, { 'retry-after': '10' })

  const refused = expect(picture()).rejects.toMatchObject({ response: { status: 503 } })
  await vi.runAllTimersAsync()

  await refused
  expect(api.history.get).toHaveLength(6)
})

it('counts the minute from when the page came into view', async () => {
  api.onGet(PAGE).reply(503, undefined, { 'retry-after': '10' })
  let wantedSince = Date.now()

  const refused = expect(fetchPagePicture('issue-1', 9, PAGE_WIDTHS.usual, new AbortController().signal, () => wantedSince))
    .rejects.toMatchObject({ response: { status: 503 } })
  await vi.advanceTimersByTimeAsync(45_000)
  wantedSince = Date.now()
  await vi.advanceTimersByTimeAsync(50_000)
  expect(api.history.get).toHaveLength(10)
  await vi.runAllTimersAsync()

  await refused
})

it('stops at once when the page is no longer wanted', async () => {
  api.onGet(PAGE).reply(503, undefined, { 'retry-after': '10' })
  const abort = new AbortController()

  const stopped = expect(picture(abort.signal)).rejects.toMatchObject({ name: 'AbortError' })
  await vi.advanceTimersByTimeAsync(5_000)
  abort.abort()

  await stopped
  expect(vi.getTimerCount()).toBe(0)
  expect(api.history.get).toHaveLength(1)
})
