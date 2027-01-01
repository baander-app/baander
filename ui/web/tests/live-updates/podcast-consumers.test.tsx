import { act, renderHook } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { anEpisode, aShow, episodeDetails, FINISHED, showDetails, stoppedAt, subscriptionsOf } from '@/features/podcasts/__tests__/fixtures'
import {
  useContinueListening,
  useEpisode,
  useEpisodeReviews,
  useEpisodes,
  useEpisodesOf,
  useShow,
  useShows,
  useSubscriptions,
} from '@/features/podcasts/api/hooks'
import { podcastKeys } from '@/features/podcasts/query-keys'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { LiveFamily } from '@/shared/live/protocol'
import { pageOf } from '../pages'
import { familiesOf, startLiveClient } from './live-client'

vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get: vi.fn() } }))

const get = vi.mocked(AXIOS_INSTANCE.get)
const FIRST_PAGE = { page: 1, limit: 50 }
const releases: (() => void)[] = []

const settle = () => act(async () => { await vi.advanceTimersByTimeAsync(1_000) })

beforeEach(() => vi.useFakeTimers({ now: 100_000 }))

afterEach(() => {
  releases.splice(0).reverse().forEach(release => release())
  vi.useRealTimers()
  get.mockReset()
})

describe('live updates of the podcasts', () => {
  it('assigns every read to one family', () => {
    for (const key of [
      podcastKeys.show('harbour-talk'),
      podcastKeys.episodesOf('harbour-talk', { page: 2, q: 'pier' }),
      podcastKeys.episodes(FIRST_PAGE),
      podcastKeys.episode('old-pier'),
      podcastKeys.continueListening(FIRST_PAGE),
    ]) expect(familiesOf(key), JSON.stringify(key)).toEqual(['activity'])
    for (const key of [
      podcastKeys.shows({ q: 'harbour', sort: 'latest_desc' }),
      podcastKeys.subscriptions(),
      podcastKeys.administeredShow('harbour-talk'),
      podcastKeys.administeredEpisode('old-pier'),
      podcastKeys.review(FIRST_PAGE),
    ]) expect(familiesOf(key), JSON.stringify(key)).toEqual(['catalog'])
  })

  it.each<[string, LiveFamily, boolean]>([
    ['a place, a finished mark or an order from another device', 'activity', false],
    ['an import or a correction', 'catalog', true],
  ])('shows %s without a reload', async (_, family, changesTheCatalog) => {
    const { client, coordinator, release } = startLiveClient(['catalog', 'activity'])
    releases.push(release)
    let episode = anEpisode({ listening: stoppedAt(60_000) })
    let choice = { oldestFirst: false, speed: null }
    let waiting = 3
    get.mockImplementation(async (url) => {
      if (url === '/api/podcasts/shows/harbour-talk') return { data: { data: showDetails({ choice }) } }
      if (url === '/api/podcasts/subscriptions') return { data: { data: subscriptionsOf({ list: { waiting, refused: [] } }) } }
      if (url === '/api/podcasts/episodes/old-pier') return { data: { data: episodeDetails(episode) } }
      return { data: pageOf<unknown>(url === '/api/podcasts/shows' ? [aShow()] : [episode]) }
    })
    const reads = renderHook(() => ({
      show: useShow('harbour-talk'),
      ofShow: useEpisodesOf('harbour-talk', FIRST_PAGE),
      episodes: useEpisodes(FIRST_PAGE),
      episode: useEpisode('old-pier'),
      started: useContinueListening(FIRST_PAGE),
      shows: useShows(FIRST_PAGE),
      subscriptions: useSubscriptions(),
      review: useEpisodeReviews(FIRST_PAGE),
    }), {
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
    })
    releases.push(() => reads.unmount())
    await settle()
    expect(reads.result.current.episode.data?.data.listening).toEqual(stoppedAt(60_000))
    get.mockClear()

    episode = { ...episode, listening: FINISHED }
    choice = { oldestFirst: true, speed: null }
    waiting = 2
    act(() => coordinator.hint([family]))
    await settle()

    const { result } = reads
    expect(result.current.show.data?.data.choice.oldestFirst).toBe(true)
    expect(result.current.episode.data?.data.listening).toEqual(FINISHED)
    for (const list of [result.current.ofShow, result.current.episodes, result.current.started]) {
      expect(list.data?.data[0].listening).toEqual(FINISHED)
    }
    expect(result.current.subscriptions.data?.data.list.waiting).toBe(changesTheCatalog ? 2 : 3)
    const wasRead = (path: string) => get.mock.calls.some(([url]) => url === path)
    expect(wasRead('/api/podcasts/shows')).toBe(changesTheCatalog)
    expect(wasRead('/api/podcasts/subscriptions')).toBe(changesTheCatalog)
    expect(wasRead('/api/admin/podcasts/review')).toBe(changesTheCatalog)
  })
})
