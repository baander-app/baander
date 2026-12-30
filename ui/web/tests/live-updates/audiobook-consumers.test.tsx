import { act, renderHook } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { aBook, aGroup, bookDetails, FINISHED, stoppedAt } from '@/features/audiobooks/__tests__/fixtures'
import { useAudiobook, useAudiobookReviews, useAudiobooks, useAuthors, useContinueListening } from '@/features/audiobooks/api/hooks'
import { audiobookKeys } from '@/features/audiobooks/query-keys'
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

describe('live updates of the audiobooks', () => {
  it('assigns every read to one family', () => {
    for (const key of [
      audiobookKeys.books({ page: 2, q: 'salt', sort: 'added_desc' }),
      audiobookKeys.book('salt-road'),
      audiobookKeys.continueListening(FIRST_PAGE),
    ]) expect(familiesOf(key), JSON.stringify(key)).toEqual(['activity'])
    for (const key of [
      audiobookKeys.authors({ page: 1 }),
      audiobookKeys.series({ q: 'tides' }),
      audiobookKeys.administered('salt-road'),
      audiobookKeys.review(FIRST_PAGE),
    ]) expect(familiesOf(key), JSON.stringify(key)).toEqual(['catalog'])
  })

  it.each<[string, LiveFamily, boolean]>([
    ['a place or finished mark from another device', 'activity', false],
    ['an import or a correction', 'catalog', true],
  ])('shows %s without a reload', async (_, family, changesTheCatalog) => {
    const { client, coordinator, release } = startLiveClient(['catalog', 'activity'])
    releases.push(release)
    let book = aBook({ listening: stoppedAt(60_000) })
    get.mockImplementation(async (url) => {
      if (url === '/api/audiobooks/salt-road') return { data: { data: bookDetails(book) } }
      return { data: pageOf<unknown>(url === '/api/audiobooks/authors' ? [aGroup('Bodil Kjer')] : [book]) }
    })
    const reads = renderHook(() => ({
      book: useAudiobook('salt-road'),
      books: useAudiobooks(FIRST_PAGE),
      started: useContinueListening(FIRST_PAGE),
      authors: useAuthors(FIRST_PAGE),
      review: useAudiobookReviews(FIRST_PAGE),
    }), {
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
    })
    releases.push(() => reads.unmount())
    await settle()
    expect(reads.result.current.book.data?.data.listening).toEqual(stoppedAt(60_000))
    get.mockClear()

    book = { ...book, listening: FINISHED }
    act(() => coordinator.hint([family]))
    await settle()

    const { result } = reads
    expect(result.current.book.data?.data.listening).toEqual(FINISHED)
    expect(result.current.books.data?.data[0].listening).toEqual(FINISHED)
    expect(result.current.started.data?.data[0].listening).toEqual(FINISHED)
    const wasRead = (path: string) => get.mock.calls.some(([url]) => url === path)
    expect(wasRead('/api/audiobooks/authors')).toBe(changesTheCatalog)
    expect(wasRead('/api/admin/audiobooks/review')).toBe(changesTheCatalog)
  })
})
