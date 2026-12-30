import { describe, expect, it } from 'vitest'
import { overviewGrid, pagesInNeed, pagesOfRow, ROW_EXTRA, rowHeight, rowOf, rowStart } from '../overview-grid'

describe('the overview', () => {
  it('has two columns in the panel, and more where it covers a wider window', () => {
    expect(overviewGrid(272).columns).toBe(2)
    expect(overviewGrid(343).columns).toBe(2)
    expect(overviewGrid(720).columns).toBe(5)
  })

  it('knows the row of a page and the pages of a row, whose last one can be short', () => {
    const grid = overviewGrid(272)
    expect([1, 2, 3, 99].map(page => rowOf(page, grid))).toEqual([0, 0, 1, 49])
    expect(pagesOfRow(0, grid, 99)).toEqual([1, 2])
    expect(pagesOfRow(49, grid, 99)).toEqual([99])
  })

  it('makes each row as high as its highest page, before any picture is there', () => {
    const grid = overviewGrid(272)
    const sizes = [[600, 800], [1200, 800], [1200, 800], [1200, 800]] as const
    expect(grid.cellWidth).toBe(132)
    // The pictures are 120 px wide between the edges of their entries.
    expect(rowHeight(0, grid, sizes, 4)).toBe(160 + ROW_EXTRA)
    expect(rowHeight(1, grid, sizes, 4)).toBe(80 + ROW_EXTRA)
    expect(rowStart(2, grid, sizes, 4)).toBe(rowHeight(0, grid, sizes, 4) + rowHeight(1, grid, sizes, 4))
  })

  it('needs the pages in sight first, then those after them, then those before', () => {
    const grid = overviewGrid(272)
    expect(pagesInNeed({ first: 2, last: 3 }, 1, grid, 100)).toEqual([5, 6, 7, 8, 9, 10, 3, 4])
    expect(pagesInNeed({ first: 1, last: 2 }, 3, grid, 7)).toEqual([3, 4, 5, 6, 7, 1, 2])
  })
})
