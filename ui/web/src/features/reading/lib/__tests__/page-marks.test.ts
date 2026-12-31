import { describe, expect, it } from 'vitest'
import { aBookmark, aHighlight } from '../../__tests__/fixtures'
import type { PageMark } from '../../api/types'
import { markLabel, removes, withMarkChanges, type MarkChange } from '../page-marks'

const pages = (marks: readonly PageMark[]) => marks.map(({ page }) => page)
const passage = { page: 7, text: 'opens again', lines: [[1000, 1000, 3000, 1200]] as [number, number, number, number][] }

describe('changes that the server has not answered', () => {
  it('stand in the order of the pages', () => {
    const changes: MarkChange[] = [{ action: 'bookmark', page: 7 }, { action: 'highlight', key: 'new', passage, color: 'pink' }]
    const marks = withMarkChanges([aBookmark(4), aBookmark(9)], changes)
    expect(marks.map(({ kind, page }) => [kind, page])).toEqual([['bookmark', 4], ['bookmark', 7], ['highlight', 7], ['bookmark', 9]])
    expect(marks[2]).toMatchObject({ publicId: 'new', text: 'opens again', color: 'pink', lines: passage.lines, note: null })
  })

  it('keep a stored note unless they bring another one, and an empty one removes it', () => {
    const stored = [aBookmark(4, 'The crossword'), aHighlight(9, { note: 'For Ove' })]
    const notes = (note?: string) => withMarkChanges(stored, [
      { action: 'bookmark', page: 4, note },
      { action: 'change', markId: 'highlight-9', note },
    ]).map(mark => mark.note)
    expect(notes()).toEqual(['The crossword', 'For Ove'])
    expect(notes('The recipe')).toEqual(['The recipe', 'The recipe'])
    expect(notes('')).toEqual([null, null])
  })

  it('give a highlight another color and leave its words', () => {
    const [mark] = withMarkChanges([aHighlight(9)], [{ action: 'change', markId: 'highlight-9', color: 'blue' }])
    expect(mark).toMatchObject({ color: 'blue', text: 'The harbour library' })
  })

  it('count in their order, so that the last press on a page stays', () => {
    expect(withMarkChanges([], [{ action: 'bookmark', page: 4 }, { action: 'unbookmark', page: 4 }])).toEqual([])
    const again: MarkChange[] = [{ action: 'unbookmark', page: 4 }, { action: 'bookmark', page: 4 }]
    expect(pages(withMarkChanges([aBookmark(4)], again))).toEqual([4])
  })

  it('leave the marks alone that they do not name, also those of the same page', () => {
    const highlight = aHighlight(4)
    expect(withMarkChanges([aBookmark(4), highlight], [{ action: 'unbookmark', page: 4 }])).toEqual([highlight])
    expect(withMarkChanges([aBookmark(4), highlight], [{ action: 'remove', markId: 'highlight-4' }])).toEqual([aBookmark(4)])
  })
})

it('takes a bookmark away by its page and a highlight by its id', () => {
  expect(removes({ action: 'unbookmark', page: 4 }, aBookmark(4))).toBe(true)
  expect(removes({ action: 'unbookmark', page: 4 }, aHighlight(4))).toBe(false)
  expect(removes({ action: 'remove', markId: 'highlight-4' }, aHighlight(4))).toBe(true)
  expect(removes({ action: 'change', markId: 'highlight-4', color: 'blue' }, aHighlight(4))).toBe(false)
})

it('names a highlight with its color, its page, its words and its note', () => {
  expect(markLabel(aHighlight(40))).toBe('Yellow highlight, page 40, The harbour library')
  expect(markLabel(aHighlight(40, { color: 'pink', note: 'For Ove' }))).toBe('Pink highlight, page 40, The harbour library, For Ove')
})
