import { PictureLine } from './picture-line'
import { PAGE_WIDTHS } from './reader-api'

/** Enough to fill a screen soon, and few enough that the pages being read do not wait behind them. */
const REQUESTS_AT_ONCE = 4

/** Holds the small pictures of the pages that the overview has in sight or near it. */
export class SmallPictures extends PictureLine {
  constructor(issueId: string) {
    super(issueId, REQUESTS_AT_ONCE)
  }

  /** The picture of a page, or null while it is on its way and when it failed. */
  src(page: number): string | null {
    return this.find(page, PAGE_WIDTHS.small)?.src ?? null
  }

  /** @param pages in the order in which their pictures are needed */
  show(pages: readonly number[]): void {
    this.need(pages.map(page => this.slot(page, PAGE_WIDTHS.small)))
  }

  protected publish(): void {
    this.notify()
  }
}
