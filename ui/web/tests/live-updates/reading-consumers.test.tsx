import { act, renderHook } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { anIssueOf, begun, details, pageOf, READ } from '@/features/reading/__tests__/fixtures'
import type { MarkInIssue } from '@/features/reading/api/types'
import { useIssueMarks, useReadingMarks } from '@/features/reading/api/marks'
import { useContinueReading, useIssue, usePublicationIssues, useReadingReviews } from '@/features/reading/api/hooks'
import { readingKeys } from '@/features/reading/query-keys'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { getReadingMarks, readingIssueMarks } from '@/shared/api-client/gen/endpoints'
import type { LiveFamily } from '@/shared/live/protocol'
import { familiesOf, startLiveClient } from './live-client'

vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get: vi.fn() } }))
vi.mock('@/shared/api-client/gen/endpoints', () => ({ readingIssueMarks: vi.fn(), getReadingMarks: vi.fn() }))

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

describe('live updates of the reading library', () => {
  it('assigns every read to one family', () => {
    for (const key of [
      readingKeys.publications({ page: 2, q: 'harbour' }),
      readingKeys.publication('harbour'),
      readingKeys.issues('harbour', FIRST_PAGE),
      readingKeys.issue('spring'),
      readingKeys.issuesNamed({ q: 'harbour week 52', limit: 12 }),
      readingKeys.pageSearch('ferry'),
      readingKeys.continueReading(FIRST_PAGE),
    ]) expect(familiesOf(key), JSON.stringify(key)).toEqual(['activity'])
    for (const key of [readingKeys.marks('spring'), readingKeys.allMarks({ page: 1, q: 'harbour' })]) expect(familiesOf(key)).toEqual(['marks'])
    expect(familiesOf(readingKeys.review(FIRST_PAGE))).toEqual(['catalog'])
  })

  it.each<[string, LiveFamily, boolean]>([
    ['a position or read mark from another device', 'activity', false],
    ['an import or a correction', 'catalog', true],
  ])('shows %s without a reload', async (_, family, refreshesReview) => {
    const { client, coordinator, release } = startLiveClient(['catalog', 'activity'])
    releases.push(release)
    let issue = anIssueOf('2026-12-17', { reading: begun(12) })
    get.mockImplementation(async url => ({
      data: url === '/api/reading/issues/2026-12-17' ? { data: details(issue) } : pageOf([issue]),
    }))
    const reads = renderHook(() => ({
      issue: useIssue('2026-12-17'),
      issues: usePublicationIssues('harbour', FIRST_PAGE),
      unfinished: useContinueReading(FIRST_PAGE),
      review: useReadingReviews(FIRST_PAGE),
    }), {
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
    })
    releases.push(() => reads.unmount())
    await settle()
    expect(reads.result.current.issue.data?.data.reading).toEqual(begun(12))
    get.mockClear()

    issue = { ...issue, reading: READ }
    act(() => coordinator.hint([family]))
    await settle()

    const { result } = reads
    expect(result.current.issue.data?.data.reading).toEqual(READ)
    expect(result.current.issues.data?.data[0].reading).toEqual(READ)
    expect(result.current.unfinished.data?.data[0].reading).toEqual(READ)
    expect(get.mock.calls.some(([url]) => url === '/api/admin/reading/review')).toBe(refreshesReview)
  })

  it('shows a bookmark from another device in the open issue and in the list of all issues, and reads none for a position', async () => {
    const { client, coordinator, release } = startLiveClient(['catalog', 'activity', 'marks'])
    releases.push(release)
    const stored: MarkInIssue[] = []
    vi.mocked(readingIssueMarks).mockImplementation(async () => ({ data: [...stored] }))
    vi.mocked(getReadingMarks).mockImplementation(async () => pageOf([...stored]))
    const reads = renderHook(() => ({ marks: useIssueMarks('spring').marks, all: useReadingMarks(FIRST_PAGE) }), {
      wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
    })
    releases.push(() => reads.unmount())
    await settle()
    expect(reads.result.current.marks).toEqual([])

    stored.push({
      publicId: 'from-the-tablet',
      kind: 'bookmark',
      page: 40,
      note: null,
      createdAt: '2026-12-20T10:00:00Z',
      updatedAt: '2026-12-20T10:00:00Z',
      issue: anIssueOf('2026-12-17'),
    })
    act(() => coordinator.hint(['activity']))
    await settle()
    expect(readingIssueMarks).toHaveBeenCalledTimes(1)
    expect(getReadingMarks).toHaveBeenCalledTimes(1)

    act(() => coordinator.hint(['marks']))
    await settle()
    expect(reads.result.current.marks).toMatchObject([{ page: 40 }])
    expect(reads.result.current.all.marks).toMatchObject([{ page: 40 }])
  })
})
