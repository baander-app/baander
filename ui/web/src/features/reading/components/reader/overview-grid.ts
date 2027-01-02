import type { Size } from '@/features/reader/lib/geometry'
import { pageAspect, type PageSizes } from './page-spreads'

const LEAST_COLUMNS = 2
/** A narrower picture would not be recognized. */
const LEAST_WIDTH = 120
export const COLUMN_GAP = 8
/** The distance of a picture to the edge of its entry, which the fill of a shown page shows. */
export const ENTRY_EDGE = 6
/** What a row has beside its pictures: the edges, the number with its distance, and the gap to the next row. */
export const ROW_EXTRA = 2 * ENTRY_EDGE + 21 + 8

/** The pages in the order of reading, line by line. A place with null stays empty. */
type Cells = readonly (number | null)[]

export interface OverviewGrid {
  readonly columns: number
  readonly cellWidth: number
  readonly cells: Cells
}

/** Each spread has two places, so that its pages stand side by side as in the reader. The cover is the second page of its sheet. */
function cellsOf(spreads: readonly (readonly number[])[]): Cells {
  return spreads.flatMap(([first, second]) => first === 1 && second === undefined ? [null, 1] : [first, second ?? null])
}

/**
 * Two columns in the panel, and more where it covers a wider window.
 *
 * @param spreads the pages that are shown together, or null where each is shown alone
 */
export function overviewGrid(width: number, pageCount: number, spreads: readonly (readonly number[])[] | null): OverviewGrid {
  const room = Math.max(LEAST_COLUMNS, Math.floor((width + COLUMN_GAP) / (LEAST_WIDTH + COLUMN_GAP)))
  const columns = spreads ? room - room % 2 : room

  return {
    columns,
    cellWidth: Math.max(0, (width - COLUMN_GAP * (columns - 1)) / columns),
    cells: spreads ? cellsOf(spreads) : Array.from({ length: pageCount }, (_, index) => index + 1),
  }
}

export const rowCount = ({ cells, columns }: OverviewGrid): number => Math.ceil(cells.length / columns)

/** The size of a page's picture in its cell. It is set in px, because WebKit does not work out an aspect ratio inside of a button. */
export function pictureSize(page: number, { cellWidth }: OverviewGrid, pageSizes: PageSizes): Size {
  const width = Math.max(0, cellWidth - 2 * ENTRY_EDGE)

  return { width, height: width / pageAspect(pageSizes, page) }
}

export function rowOf(page: number, { cells, columns }: OverviewGrid): number {
  return Math.floor(cells.indexOf(page) / columns)
}

/** What stands in the places of a row. */
export function cellsOfRow(row: number, { cells, columns }: OverviewGrid): Cells {
  return cells.slice(row * columns, (row + 1) * columns)
}

const pagesOfRow = (row: number, grid: OverviewGrid) => cellsOfRow(row, grid).filter(page => page !== null)

/** The page in the next row or the one before, or null where there is none. Beside an empty place it is the other page of that sheet. */
export function pageInRow(page: number, step: 1 | -1, { cells, columns }: OverviewGrid): number | null {
  const place = cells.indexOf(page) + step * columns
  const there = cells[place] === null ? cells[place % 2 === 0 ? place + 1 : place - 1] : cells[place]

  return there ?? null
}

/** A row is as high as its highest page. */
export function rowHeight(row: number, grid: OverviewGrid, pageSizes: PageSizes): number {
  const heights = pagesOfRow(row, grid).map(page => pictureSize(page, grid, pageSizes).height)

  return Math.round(Math.max(0, ...heights)) + ROW_EXTRA
}

/** How far below the first row a row begins. */
export function rowStart(row: number, grid: OverviewGrid, pageSizes: PageSizes): number {
  let start = 0
  for (let above = 0; above < row; above++) start += rowHeight(above, grid, pageSizes)

  return start
}

export interface RowRange {
  first: number
  last: number
}

/**
 * The pages whose pictures are needed: those of the rows in sight, then of `near` rows after them,
 * then of as many before them.
 */
export function pagesInNeed(sight: RowRange, near: number, grid: OverviewGrid): number[] {
  const count = (length: number) => Array.from({ length }, (_, index) => index)
  const inSight = count(sight.last - sight.first + 1).map(index => sight.first + index)
  const after = count(near).map(index => sight.last + 1 + index)
  const before = count(Math.min(near, sight.first)).map(index => sight.first - 1 - index)

  return [...inSight, ...after, ...before].flatMap(row => pagesOfRow(row, grid))
}
