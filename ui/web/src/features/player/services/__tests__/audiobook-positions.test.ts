import { beforeEach, expect, it, vi } from 'vitest'
import { audiobookPositions } from '../audiobook-positions'
import type { ListeningState } from '../listening-positions'

const { get, put, settings } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), settings: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get, put }, customInstance: settings }))

const book = 'audiobook000000000001'

beforeEach(() => {
  get.mockReset()
  put.mockReset().mockResolvedValue({ data: {} })
  settings.mockReset()
})

it('reads where the member is in the book', async () => {
  const listening: ListeningState = {
    position: { file: 'part2', offsetMs: 100_000, timeMs: 700_000 },
    finishedAt: null,
    speed: 1.5,
    updatedAt: '2026-12-30T08:00:00+00:00',
  }
  get.mockResolvedValue({ data: { data: { publicId: book, listening } } })

  await expect(audiobookPositions.state(book)).resolves.toEqual(listening)
  expect(get).toHaveBeenCalledExactlyOnceWith(`/api/audiobooks/${book}`)
})

it('sends a report to the address that a leaving page uses too', async () => {
  const report = { file: 'part2', offsetMs: 100_000, observedAt: '2026-12-30T08:00:00.000Z' }
  await audiobookPositions.report(book, report)

  expect(put).toHaveBeenCalledExactlyOnceWith(audiobookPositions.reportPath(book), report)
  expect(audiobookPositions.reportPath(book)).toBe(`/api/audiobooks/${book}/position`)
})

it('keeps the speed of the book', async () => {
  await audiobookPositions.saveSpeed(book, 1.25)

  expect(put).toHaveBeenCalledExactlyOnceWith(`/api/audiobooks/${book}/speed`, { speed: 1.25 })
})

it('reads the default speed from the settings, and plays at 1 without it', async () => {
  settings.mockResolvedValueOnce({ data: [{ key: 'spoken_audio.speed_percent', value: 175 }] }).mockResolvedValueOnce({ data: [] })

  await expect(audiobookPositions.defaultSpeed()).resolves.toBe(1.75)
  await expect(audiobookPositions.defaultSpeed()).resolves.toBe(1)
})
