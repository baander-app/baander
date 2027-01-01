import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { PodcastEpisodeFileResource } from '@/shared/api-client/gen/endpoints'
import '@/shared/i18n'
import { refusedWith } from '../../../../../tests/pages'
import { awaitEpisodeFile } from '../episode-files'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get, post } }))

const ADDRESS = '/api/podcasts/episodes/old-pier/file'

type FileState = Partial<PodcastEpisodeFileResource>

const answer = (file: FileState) => ({ data: { data: { state: 'fetching', percent: null, failure: null, ...file } } })
const unreachable = () => new AxiosError('Network Error', AxiosError.ERR_NETWORK, { headers: new AxiosHeaders() })

let progress: (number | null)[]
let waiting: AbortController

/** Waits for the episode, and tells how that ended once it has. */
function begin() {
  const outcome = { ended: null as string | null }
  awaitEpisodeFile('old-pier', waiting.signal, percent => progress.push(percent)).then(
    () => { outcome.ended = 'here' },
    (error: Error) => { outcome.ended = error.message },
  )

  return outcome
}

const pass = (milliseconds: number) => vi.advanceTimersByTimeAsync(milliseconds)

beforeEach(() => {
  vi.useFakeTimers()
  progress = []
  waiting = new AbortController()
  post.mockReset().mockResolvedValue(answer({ state: 'asked' }))
  get.mockReset().mockResolvedValue(answer({ percent: 10 }))
})

afterEach(() => vi.useRealTimers())

describe('the file of an episode', () => {
  it('needs no wait when it is here', async () => {
    post.mockResolvedValue(answer({ state: 'kept' }))
    const outcome = begin()
    await pass(0)

    expect(outcome.ended).toBe('here')
    expect(progress).toEqual([])
    expect(get).not.toHaveBeenCalled()
  })

  it('is asked for once, and looked after once a second until it is here', async () => {
    get
      .mockResolvedValueOnce(answer({ percent: 20 }))
      .mockResolvedValueOnce(answer({ percent: 70 }))
      .mockResolvedValueOnce(answer({ state: 'kept' }))
    const outcome = begin()
    await pass(2_999)
    expect(outcome.ended).toBeNull()
    await pass(1)

    expect(outcome.ended).toBe('here')
    expect(progress).toEqual([null, 20, 70])
    expect(post).toHaveBeenCalledExactlyOnceWith(ADDRESS, undefined, expect.anything())
    expect(get.mock.calls.map(([url]) => url)).toEqual([ADDRESS, ADDRESS, ADDRESS])
  })

  it('is asked for again when the server has forgotten that', async () => {
    get.mockResolvedValueOnce(answer({ state: 'none' }))
    post.mockResolvedValueOnce(answer({ state: 'asked' })).mockResolvedValueOnce(answer({ state: 'kept' }))
    const outcome = begin()
    await pass(2_000)

    expect(outcome.ended).toBe('here')
    expect(post).toHaveBeenCalledTimes(2)
  })

  it.each([
    ['no_answer', "The publisher's server did not answer."],
    ['refused', "The publisher's server refused to send this episode."],
    ['not_found', 'The publisher no longer has this episode.'],
    ['not_public', 'The address of this episode leads to no public server.'],
    ['too_slow', "The publisher's server is too slow."],
    ['too_large', 'This episode is too large for this server.'],
    ['not_audio', 'What the publisher sent is no audio that Bånder plays.'],
    ['storage_full', 'There is no room for this episode. An administrator can raise the limit for podcasts.'],
  ] as const)('says why it does not come: %s', async (failure, sentence) => {
    get.mockResolvedValue(answer({ state: 'failed', failure }))
    const outcome = begin()
    await pass(1_000)

    expect(outcome.ended).toBe(sentence)
  })

  it('survives a server that restarts, and gives up on one that stays away', async () => {
    get.mockRejectedValueOnce(refusedWith(503, 'Unavailable')).mockRejectedValueOnce(unreachable())
    const outcome = begin()
    await pass(3_000)
    expect(outcome.ended).toBeNull()
    expect(progress).toEqual([null, null, null, 10])

    get.mockRejectedValue(unreachable())
    await pass(90_000)
    expect(outcome.ended).toBe('Bånder does not answer.')
  })

  it.each([
    ['an episode that is gone', refusedWith(404, 'Not found'), 'This episode is no longer in your libraries.'],
    ['too many fetches, in the words of the server', refusedWith(429, 'You asked for many episodes in the last hour.'), 'You asked for many episodes in the last hour.'],
    ['a server that fails', refusedWith(500, 'SQLSTATE[08006]'), 'Bånder does not answer.'],
  ])('explains %s', async (_, refusal, sentence) => {
    post.mockRejectedValue(refusal)
    const outcome = begin()
    await pass(0)

    expect(outcome.ended).toBe(sentence)
  })

  it('is no longer looked after once the wait has ended', async () => {
    begin()
    await pass(1_500)
    waiting.abort()
    await pass(10_000)

    expect(get).toHaveBeenCalledOnce()
    expect(progress).toEqual([null, 10])
  })
})
