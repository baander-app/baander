import { describe, expect, it } from 'vitest'
import { pageSpreads, spreadName, type PageSizes } from '../page-spreads'

const upright = (count: number): PageSizes => Array.from({ length: count }, () => [595, 842] as const)

describe('the pages shown together', () => {
  it('shows one page at a time without room for two', () => {
    expect(pageSpreads({ pageCount: 3, pageSizes: upright(3), twoPages: false, shifted: false }))
      .toEqual([[1], [2], [3]])
  })

  it('leaves the cover alone, and the last page when it has no partner', () => {
    expect(pageSpreads({ pageCount: 6, pageSizes: upright(6), twoPages: true, shifted: false }))
      .toEqual([[1], [2, 3], [4, 5], [6]])
  })

  it('pairs the cover with page 2 when the pairs are shifted', () => {
    expect(pageSpreads({ pageCount: 5, pageSizes: upright(5), twoPages: true, shifted: true }))
      .toEqual([[1, 2], [3, 4], [5]])
  })

  it('lets a page that is wider than high stand alone, and pairs the pages after it anew', () => {
    const pageSizes = upright(8).map((size, index) => index === 4 ? [1190, 842] as const : size)

    expect(pageSpreads({ pageCount: 8, pageSizes, twoPages: true, shifted: false }))
      .toEqual([[1], [2, 3], [4], [5], [6, 7], [8]])
  })

  it('takes pages of unknown size as upright', () => {
    expect(pageSpreads({ pageCount: 3, pageSizes: [], twoPages: true, shifted: false })).toEqual([[1], [2, 3]])
  })

  it('names what is shown', () => {
    expect(spreadName([12], 106)).toBe('Page 12 of 106')
    expect(spreadName([12, 13], 106)).toBe('Pages 12 and 13 of 106')
  })
})
