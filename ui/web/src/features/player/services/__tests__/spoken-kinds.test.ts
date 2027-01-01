import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { spokenItem } from '@/features/session/__tests__/spoken-item-fixture'
import { registerPlaybackIntentHandler, type PlaybackIntent } from '@/features/session/services/playback-execution'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { useSpokenStore } from '../../stores/spoken-store'
import { playSpokenItem, spokenControls } from '../spoken-controls'

const { get, post, put, settings } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), settings: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get, post, put }, customInstance: settings }))

const listening = { position: null, finishedAt: null, speed: 1.5, updatedAt: null }
const book = spokenItem([600, 600])
const episode: SpokenItemResource = {
  ...book,
  publicId: 'old-pier',
  files: [{ publicId: 'old-pier', start: 0, duration: 600 }],
}
let intents: PlaybackIntent[]
let stop: () => void

beforeEach(() => {
  intents = []
  stop = registerPlaybackIntentHandler(async (intent) => { intents.push(intent) })
  get.mockReset().mockResolvedValue({ data: { data: { show: { publicId: 'harbour-talk' }, listening } } })
  post.mockReset().mockResolvedValue({ data: { data: { state: 'kept', percent: null, failure: null } } })
  put.mockReset().mockResolvedValue({ data: {} })
  settings.mockReset().mockResolvedValue({ data: [] })
  useSpokenStore.getState().close()
})

afterEach(() => stop())

it('asks for the file and the place of an episode among the podcasts, and for the place of a book among the audiobooks', async () => {
  await playSpokenItem('old-pier', undefined, 'episode')
  await playSpokenItem(book.publicId)

  expect(get.mock.calls.map(([url]) => url)).toEqual(['/api/podcasts/episodes/old-pier', `/api/audiobooks/${book.publicId}`])
  expect(post.mock.calls.map(([url]) => url)).toEqual(['/api/podcasts/episodes/old-pier/file'])
  expect(intents).toMatchObject([{ action: 'load', rate: 1.5 }, { action: 'load', rate: 1.5 }])
})

it.each([
  ['an episode for its show', episode, '/api/podcasts/shows/harbour-talk/speed'],
  ['a book for the book', book, `/api/audiobooks/${book.publicId}/speed`],
])('keeps the speed of %s', async (_, item, address) => {
  useSpokenStore.getState().show(item)
  spokenControls.setRate(1.25)

  await vi.waitFor(() => expect(put).toHaveBeenCalledExactlyOnceWith(address, { speed: 1.25 }))
})
