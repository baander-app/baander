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

const picture = () => fetchPagePicture('issue-1', 9, PAGE_WIDTHS.usual, new AbortController().signal)

it('asks again for a page that the server is still drawing', async () => {
  api.onGet(PAGE).replyOnce(503, undefined, { 'retry-after': '2' }).onGet(PAGE).replyOnce(200, new Blob(['page']))

  const drawn = picture()
  await vi.advanceTimersByTimeAsync(1_900)
  expect(api.history.get).toHaveLength(1)
  await vi.advanceTimersByTimeAsync(200)

  await expect(drawn).resolves.toBeInstanceOf(Blob)
})

it('gives up on a page after three answers that it is not drawn yet', async () => {
  api.onGet(PAGE).reply(503, undefined, { 'retry-after': '2' })

  const refused = expect(picture()).rejects.toMatchObject({ response: { status: 503 } })
  await vi.runAllTimersAsync()

  await refused
  expect(api.history.get).toHaveLength(3)
})
