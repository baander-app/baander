import { pageAspect, type PageSizes } from './page-spreads'

/** Between two pages that follow each other without a turn, in px. */
export const STRIP_GAP = 8

/** A page is no wider than this in a wide window, in px: a line of print would be too long to follow. */
const WIDEST = 960

/** All pages one below the other. They keep their places while their pictures come, since the issue names their sizes. */
export interface PageStrip {
  readonly width: number
  readonly height: number
  /** Where each page begins; that of page 1 is the first. */
  readonly tops: readonly number[]
}

/** The strips of the open issue. A stage has one width, and another one while a hand enlarges the pages. */
const known = new WeakMap<PageSizes, PageStrip>()

/**
 * @param room the width of the stage
 * @param zoom how much larger than that the pages are
 */
export function pageStrip(pageSizes: PageSizes, pageCount: number, room: number, zoom: number): PageStrip {
  const width = Math.min(room, WIDEST) * zoom
  const last = known.get(pageSizes)
  if (last?.width === width && last.tops.length === pageCount) return last

  let below = 0
  const tops = Array.from({ length: pageCount }, (_, index) => {
    const top = below
    // Not every browser stops between two pixels.
    below += Math.round(width / pageAspect(pageSizes, index + 1)) + STRIP_GAP

    return top
  })
  const strip = { width, height: Math.max(0, below - STRIP_GAP), tops }
  known.set(pageSizes, strip)

  return strip
}

export function heightInStrip({ height, tops }: PageStrip, page: number): number {
  return (tops[page] ?? height + STRIP_GAP) - STRIP_GAP - tops[page - 1]
}

/** The page at a height of the strip. The gap below a page belongs to it. */
export function pageAtHeight({ tops }: PageStrip, height: number): number {
  let [low, high] = [0, tops.length - 1]
  while (low < high) {
    const middle = Math.ceil((low + high) / 2)
    if (tops[middle] <= height) low = middle
    else high = middle - 1
  }

  return low + 1
}
