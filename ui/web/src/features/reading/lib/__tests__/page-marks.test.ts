import { describe, expect, it } from 'vitest'
import type { PageMark } from '../../api/types'
import { withBookmarkChanges } from '../page-marks'

const mark = (page: number, note: string | null = null): PageMark => ({
  publicId: `mark-${page}`,
  kind: 'bookmark',
  page,
  note,
  createdAt: '2026-12-20T10:00:00Z',
  updatedAt: '2026-12-20T10:00:00Z',
})
const pages = (marks: readonly PageMark[]) => marks.map(({ page }) => page)

describe('changes that the server has not answered', () => {
  it('stand in the order of the pages', () => {
    expect(pages(withBookmarkChanges([mark(4), mark(9)], [{ action: 'set', page: 7 }]))).toEqual([4, 7, 9])
  })

  it('keep a stored note unless they bring another one, and an empty one removes it', () => {
    const stored = [mark(4, 'The crossword')]
    const noteAfter = (note?: string) => withBookmarkChanges(stored, [{ action: 'set', page: 4, note }])[0].note
    expect([noteAfter(), noteAfter('The recipe'), noteAfter('')]).toEqual(['The crossword', 'The recipe', null])
  })

  it('count in their order, so that the last press on a page stays', () => {
    expect(withBookmarkChanges([], [{ action: 'set', page: 4 }, { action: 'remove', page: 4 }])).toEqual([])
    expect(pages(withBookmarkChanges([mark(4)], [{ action: 'remove', page: 4 }, { action: 'set', page: 4 }]))).toEqual([4])
  })

  it('leave a bookmark of the server alone that they do not name', () => {
    const stored = mark(9, 'From the tablet')
    expect(withBookmarkChanges([mark(4), stored], [{ action: 'remove', page: 4 }])).toEqual([stored])
  })
})
