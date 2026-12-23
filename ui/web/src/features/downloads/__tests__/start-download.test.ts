import { beforeEach, expect, it, vi } from 'vitest'
import type { DownloadDeviceCapabilities } from '@/shared/api-client/gen/endpoints'
import { startDownload } from '../services/start-download'
import { DEVICE_ID, VIDEO_ID, serverRow } from './download-fixtures'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
  customInstance: request,
  blobInstance: vi.fn(),
}))

const start = (level = 3) => startDownload({
  video: VIDEO_ID,
  deviceId: DEVICE_ID,
  device: {} as DownloadDeviceCapabilities,
  selection: { rateMode: 'quality', rateValue: level },
})

function requestIds(): string[] {
  return request.mock.calls.map(([, options]) => (JSON.parse(options.body) as { requestId: string }).requestId)
}

beforeEach(() => {
  request.mockReset()
  request.mockResolvedValue({ data: serverRow() })
})

it.each([['was lost', {}], ['was a 503', { response: { status: 503 } }]])(
  'repeats the request ID of a start whose answer %s, until the server answers',
  async (_name, failure) => {
    request.mockRejectedValueOnce(Object.assign(new Error('failed'), failure))
    await expect(start()).rejects.toThrow()
    await start()
    await start()

    const [first, second, third] = requestIds()
    expect(second).toBe(first)
    expect(third).not.toBe(first)
  },
)

it('takes a new request ID after a refusal, and for another choice', async () => {
  request.mockRejectedValueOnce(Object.assign(new Error('refused'), { response: { status: 409 } }))
  request.mockRejectedValueOnce(new Error('lost'))
  await expect(start()).rejects.toThrow()
  await expect(start()).rejects.toThrow()
  await start(4)

  expect(new Set(requestIds()).size).toBe(3)
})
