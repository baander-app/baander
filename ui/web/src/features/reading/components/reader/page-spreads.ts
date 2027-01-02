export type PageSizes = readonly (readonly [number, number])[]

/** A4 upright, for an issue whose page sizes are not known. */
const USUAL_ASPECT = 210 / 297

/** The width of a page divided by its height. */
export function pageAspect(pageSizes: PageSizes, page: number): number {
  const size = pageSizes[page - 1]

  return size && size[0] > 0 && size[1] > 0 ? size[0] / size[1] : USUAL_ASPECT
}

/** The share of the sheet's width that each page of a spread has. */
export function pageShares(pageSizes: PageSizes, spread: readonly number[]): number[] {
  const aspects = spread.map(page => pageAspect(pageSizes, page))
  const whole = aspects.reduce((sum, aspect) => sum + aspect, 0)

  return aspects.map(aspect => aspect / whole)
}

/** One page, two pages, or two where they fit, which turn; or all of them one below the other. */
export type PageLayout = 'one' | 'two' | 'fitting' | 'scroll'

export interface SpreadLayout {
  pageCount: number
  pageSizes: PageSizes
  twoPages: boolean
  /** Pairs start with the cover instead of after it. */
  shifted: boolean
}

/** The pages shown together, in reading order. A page that is wider than high always stands alone. */
export function pageSpreads({ pageCount, pageSizes, twoPages, shifted }: SpreadLayout): number[][] {
  const standsAlone = (page: number) => (
    !twoPages
    || page > pageCount
    || (page === 1 && !shifted)
    || pageAspect(pageSizes, page) > 1
  )
  const spreads: number[][] = []

  for (let page = 1; page <= pageCount;) {
    const spread = standsAlone(page) || standsAlone(page + 1) ? [page] : [page, page + 1]
    spreads.push(spread)
    page += spread.length
  }

  return spreads
}

export function spreadName(
  spread: readonly number[],
  pageCount: number,
  isBookmarked: (page: number) => boolean = () => false,
): string {
  const name = spread.length > 1
    ? `Pages ${spread.join(' and ')} of ${pageCount}`
    : `Page ${spread[0]} of ${pageCount}`
  const marked = spread.filter(isBookmarked)
  if (marked.length === 0) return name

  return marked.length === spread.length ? `${name}, bookmarked` : `${name}, page ${marked[0]} bookmarked`
}
