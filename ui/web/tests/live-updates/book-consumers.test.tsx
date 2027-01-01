import { act, renderHook } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { FakeServer } from '@/features/books/__tests__/fake-server'
import { aBook, aBookmark, begun, detailsOf, pageOf, READ } from '@/features/books/__tests__/fixtures'
import { useBook, useBookAuthors, useBookReviews, useBooks, useContinueBooks } from '@/features/books/api/hooks'
import { useAllBookMarks, useBookMarks } from '@/features/books/api/marks'
import type { BookMark } from '@/features/books/api/types'
import { bookKeys } from '@/features/books/query-keys'
import type { LiveFamily } from '@/shared/live/protocol'
import { familiesOf, startLiveClient } from './live-client'

const FIRST_PAGE = { page: 1, limit: 50 }
const releases: (() => void)[] = []
let server: FakeServer

const settle = () => act(async () => { await vi.advanceTimersByTimeAsync(1_000) })

beforeEach(() => {
  vi.useFakeTimers({ now: 100_000 })
  server = new FakeServer()
})

afterEach(() => {
  releases.splice(0).reverse().forEach(release => release())
  vi.useRealTimers()
  server.close()
})

describe('live updates of books', () => {
  it('assigns every read to one family', () => {
    for (const key of [
      bookKeys.books({ page: 2, q: 'fyr' }),
      bookKeys.book('lighthouse'),
      bookKeys.passages({ q: 'harbour', ...FIRST_PAGE }),
      bookKeys.continueReading(FIRST_PAGE),
    ]) expect(familiesOf(key), JSON.stringify(key)).toEqual(['activity'])
    for (const key of [bookKeys.marks('lighthouse'), bookKeys.allMarks({ page: 1, q: 'harbour' })]) expect(familiesOf(key)).toEqual(['marks'])
    for (const key of [
      bookKeys.authors(FIRST_PAGE),
      bookKeys.series({ q: 'kysten' }),
      bookKeys.administered('lighthouse'),
      bookKeys.review(FIRST_PAGE),
    ]) expect(familiesOf(key), JSON.stringify(key)).toEqual(['catalog'])
  })

  it.each<[string, LiveFamily, boolean]>([
    ['a place or read mark from another device', 'activity', false],
    ['an import or a correction', 'catalog', true],
  ])('shows %s without a reload', async (_, family, refreshesCatalog) => {
    const { client, coordinator, release } = startLiveClient(['catalog', 'activity'])
    releases.push(release)
    let book = aBook('lighthouse', { reading: begun(0.4) })
    server.on('GET', /./, () => pageOf([book]))
    server.on('GET', '/api/books/lighthouse', () => ({ data: detailsOf(book) }))
    const reads = renderHook(() => ({
      book: useBook('lighthouse'),
      books: useBooks(FIRST_PAGE),
      unfinished: useContinueBooks(FIRST_PAGE),
      authors: useBookAuthors(FIRST_PAGE),
      review: useBookReviews(FIRST_PAGE),
    }), {
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
    })
    releases.push(() => reads.unmount())
    await settle()
    expect(reads.result.current.book.data?.data.reading).toMatchObject(begun(0.4))
    server.asked.splice(0)

    book = { ...book, reading: READ }
    act(() => coordinator.hint([family]))
    await settle()

    const { result } = reads
    expect(result.current.book.data?.data.reading).toMatchObject(READ)
    expect(result.current.books.data?.data[0].reading).toEqual(READ)
    expect(result.current.unfinished.data?.data[0].reading).toEqual(READ)
    for (const path of ['/api/admin/books/review', '/api/books/authors']) {
      expect(server.requests('GET', path).length > 0, path).toBe(refreshesCatalog)
    }
  })

  it('shows a bookmark from another device in the open book and in the list of all books, and reads none for a place', async () => {
    const { client, coordinator, release } = startLiveClient(['catalog', 'activity', 'marks'])
    releases.push(release)
    let stored: BookMark[] = []
    server.on('GET', '/api/books/lighthouse/marks', () => ({ data: stored }))
    server.on('GET', '/api/user/book-marks', () => pageOf(stored.map(mark => ({ ...mark, book: aBook('lighthouse') }))))
    const reads = renderHook(() => ({ marks: useBookMarks('lighthouse').marks, all: useAllBookMarks(FIRST_PAGE).marks }), {
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
    })
    releases.push(() => reads.unmount())
    await settle()
    expect(reads.result.current.marks).toEqual([])

    stored = [aBookmark(3, 40)]
    server.asked.splice(0)
    act(() => coordinator.hint(['activity']))
    await settle()
    expect(server.asked).toEqual([])

    act(() => coordinator.hint(['marks']))
    await settle()
    expect(reads.result.current.marks).toMatchObject([{ section: 3, start: 40 }])
    expect(reads.result.current.all).toMatchObject([{ section: 3, start: 40 }])
  })
})
