import { describe, expect, it } from 'vitest'
import { cellsOfRow, overviewGrid, pageInRow, pagesInNeed, ROW_EXTRA, rowCount, rowHeight, rowOf, rowStart } from '../overview-grid'
import { pageSpreads } from '../page-spreads'

const UPRIGHT = [600, 800] as const
const WIDE = [1200, 800] as const

/** The grid of a reader that shows two pages side by side. */
function gridOfPairs(width: number, pageSizes: readonly (readonly [number, number])[], shifted = false) {
  return overviewGrid(width, pageSizes.length, pageSpreads({ pageCount: pageSizes.length, pageSizes, twoPages: true, shifted }))
}

const rowsOf = (grid: ReturnType<typeof overviewGrid>) => Array.from({ length: rowCount(grid) }, (_, row) => cellsOfRow(row, grid))

describe('the overview', () => {
  it('has two columns in the panel, and more where it covers a wider window', () => {
    expect(overviewGrid(272, 9, null).columns).toBe(2)
    expect(overviewGrid(343, 9, null).columns).toBe(2)
    expect(overviewGrid(720, 9, null).columns).toBe(5)
  })

  it('has the pages of a pair in one row, with an empty place before a cover that stands alone', () => {
    const six = Array.from({ length: 6 }, () => UPRIGHT)
    expect(rowsOf(gridOfPairs(272, six))).toEqual([[null, 1], [2, 3], [4, 5], [6, null]])
    expect(rowsOf(gridOfPairs(272, six, true))).toEqual([[1, 2], [3, 4], [5, 6]])
    expect(rowsOf(overviewGrid(272, 6, null))).toEqual([[1, 2], [3, 4], [5, 6]])
    // No pair is divided where five pages would have room.
    expect(rowsOf(gridOfPairs(720, six))).toEqual([[null, 1, 2, 3], [4, 5, 6, null]])
  })

  it('goes on with pairs after a wide page, which stands alone', () => {
    expect(rowsOf(gridOfPairs(272, [UPRIGHT, UPRIGHT, UPRIGHT, WIDE, UPRIGHT, UPRIGHT]))).toEqual([[null, 1], [2, 3], [4, null], [5, 6]])
  })

  it('leads from row to row, beside an empty place to the other page there', () => {
    const grid = gridOfPairs(272, [UPRIGHT, UPRIGHT, UPRIGHT, WIDE, UPRIGHT, UPRIGHT])
    expect([1, 3, 2, 4].map(page => pageInRow(page, 1, grid))).toEqual([3, 4, 4, 5])
    expect([2, 3, 6, 5].map(page => pageInRow(page, -1, grid))).toEqual([1, 1, 4, 4])
    expect([pageInRow(1, -1, grid), pageInRow(6, 1, grid)]).toEqual([null, null])
    expect(pageInRow(4, 1, overviewGrid(272, 5, null))).toBeNull()
  })

  it('knows the row of a page, and that the last one can be short', () => {
    const grid = overviewGrid(272, 99, null)
    expect([1, 2, 3, 99].map(page => rowOf(page, grid))).toEqual([0, 0, 1, 49])
    expect(cellsOfRow(0, grid)).toEqual([1, 2])
    expect(cellsOfRow(49, grid)).toEqual([99])
  })

  it('makes each row as high as its highest page, before any picture is there', () => {
    const grid = overviewGrid(272, 4, null)
    const sizes = [UPRIGHT, WIDE, WIDE, WIDE]
    expect(grid.cellWidth).toBe(132)
    // The pictures are 120 px wide between the edges of their entries.
    expect(rowHeight(0, grid, sizes)).toBe(160 + ROW_EXTRA)
    expect(rowHeight(1, grid, sizes)).toBe(80 + ROW_EXTRA)
    expect(rowStart(2, grid, sizes)).toBe(rowHeight(0, grid, sizes) + rowHeight(1, grid, sizes))
  })

  it('needs the pages in sight first, then those after them, then those before', () => {
    expect(pagesInNeed({ first: 2, last: 3 }, 1, overviewGrid(272, 100, null))).toEqual([5, 6, 7, 8, 9, 10, 3, 4])
    expect(pagesInNeed({ first: 1, last: 2 }, 3, overviewGrid(272, 7, null))).toEqual([3, 4, 5, 6, 7, 1, 2])
  })
})
