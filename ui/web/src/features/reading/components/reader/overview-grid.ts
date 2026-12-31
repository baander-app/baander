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

export interface OverviewGrid {
  readonly columns: number
  readonly cellWidth: number
}

/** Two columns in the panel, and more where it covers a wider window. */
export function overviewGrid(width: number): OverviewGrid {
  const columns = Math.max(LEAST_COLUMNS, Math.floor((width + COLUMN_GAP) / (LEAST_WIDTH + COLUMN_GAP)))

  return { columns, cellWidth: Math.max(0, (width - COLUMN_GAP * (columns - 1)) / columns) }
}

/** The size of a page's picture in its cell. It is set in px, because WebKit does not work out an aspect ratio inside of a button. */
export function pictureSize(page: number, { cellWidth }: OverviewGrid, pageSizes: PageSizes): Size {
  const width = Math.max(0, cellWidth - 2 * ENTRY_EDGE)

  return { width, height: width / pageAspect(pageSizes, page) }
}

export function rowOf(page: number, { columns }: OverviewGrid): number {
  return Math.floor((page - 1) / columns)
}

export function pagesOfRow(row: number, { columns }: OverviewGrid, pageCount: number): number[] {
  const first = row * columns + 1

  return Array.from({ length: Math.max(0, Math.min(columns, pageCount - first + 1)) }, (_, index) => first + index)
}

/** A row is as high as its highest page. */
export function rowHeight(row: number, grid: OverviewGrid, pageSizes: PageSizes, pageCount: number): number {
  const heights = pagesOfRow(row, grid, pageCount).map(page => pictureSize(page, grid, pageSizes).height)

  return Math.round(Math.max(0, ...heights)) + ROW_EXTRA
}

/** How far below the first row a row begins. */
export function rowStart(row: number, grid: OverviewGrid, pageSizes: PageSizes, pageCount: number): number {
  let start = 0
  for (let above = 0; above < row; above++) start += rowHeight(above, grid, pageSizes, pageCount)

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
export function pagesInNeed(sight: RowRange, near: number, grid: OverviewGrid, pageCount: number): number[] {
  const count = (length: number) => Array.from({ length }, (_, index) => index)
  const inSight = count(sight.last - sight.first + 1).map(index => sight.first + index)
  const after = count(near).map(index => sight.last + 1 + index)
  const before = count(Math.min(near, sight.first)).map(index => sight.first - 1 - index)

  return [...inSight, ...after, ...before].flatMap(row => pagesOfRow(row, grid, pageCount))
}
