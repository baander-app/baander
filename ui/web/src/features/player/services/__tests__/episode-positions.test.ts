import { beforeEach, expect, it, vi } from 'vitest'
import { episodePositions } from '../episode-positions'
import type { ListeningState } from '../listening-positions'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get, put }, customInstance: vi.fn() }))

const episode = 'podcastEpisode0000001'
const show = 'podcastShow0000000001'
const listening: ListeningState = {
  position: { file: episode, offsetMs: 700_000, timeMs: 700_000 },
  finishedAt: null,
  speed: 1.5,
  updatedAt: '2026-12-30T08:00:00+00:00',
}

beforeEach(() => {
  get.mockReset().mockResolvedValue({ data: { data: { publicId: episode, show: { publicId: show }, listening } } })
  put.mockReset().mockResolvedValue({ data: {} })
})

it('reads where the member is in the episode, with the speed of its show', async () => {
  await expect(episodePositions.state(episode)).resolves.toEqual(listening)
  expect(get).toHaveBeenCalledExactlyOnceWith(`/api/podcasts/episodes/${episode}`)
})

it('sends a report to the address that a leaving page uses too', async () => {
  const report = { file: episode, offsetMs: 700_000, observedAt: '2026-12-30T08:00:00.000Z' }
  await episodePositions.report(episode, report)

  expect(put).toHaveBeenCalledExactlyOnceWith(`/api/podcasts/episodes/${episode}/position`, report)
  expect(episodePositions.reportPath(episode)).toBe(`/api/podcasts/episodes/${episode}/position`)
})

it('keeps a speed for the whole show', async () => {
  await episodePositions.saveSpeed(episode, 1.25)

  expect(put).toHaveBeenCalledExactlyOnceWith(`/api/podcasts/shows/${show}/speed`, { speed: 1.25 })
})
