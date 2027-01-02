import { PictureLine, type PictureFailure, type PictureSlot } from './picture-line'
import { PAGE_WIDTHS } from './reader-api'
import { SmallPictures } from './small-pictures'

const PAGES_BEFORE = 2
const PAGES_AFTER = 4
/** The server draws one page after the other, for all readers together, so more requests would only wait. */
const REQUESTS_AT_ONCE = 2

/** What a page shows: its picture, before that a small one, a sharper one over it once that is there, or why there is none. */
export interface PagePicture {
  /** Null as soon as the usual picture is there. */
  readonly smallSrc: string | null
  readonly src: string | null
  readonly largeSrc: string | null
  readonly failure: PictureFailure | null
}

export interface ShownPages {
  pages: readonly number[]
  pageCount: number
  /** The direction of the last turn, which the requests ahead follow. */
  forward: boolean
  /** Those of the shown pages that need a sharper picture than the usual one. */
  large: readonly number[]
}

const NOTHING_YET: PagePicture = { smallSrc: null, src: null, largeSrc: null, failure: null }

function pagesBetween(first: number, last: number): number[] {
  return Array.from({ length: Math.max(0, last - first + 1) }, (_, index) => first + index)
}

const isSettled = ({ state }: PictureSlot) => state === 'ready' || state === 'failed'

/**
 * Holds the pictures of the shown pages, two before them and four after them. The pages around are asked for
 * once the shown ones are there: for the server every request is a reader who waits.
 */
export class PagePictures extends PictureLine {
  private readonly pictures = new Map<number, PagePicture>()
  private shown: readonly number[] = []
  private inSight: readonly PictureSlot[] = []
  private around: readonly number[] = []
  /** Those of the shown pages that have no usual picture yet. They are asked for beside the usual ones. */
  private readonly small: SmallPictures
  private withoutPicture = ''

  constructor(issueId: string) {
    super(issueId, REQUESTS_AT_ONCE)
    this.small = new SmallPictures(issueId)
    this.small.subscribe(() => this.publish())
  }

  picture(page: number): PagePicture {
    return this.pictures.get(page) ?? NOTHING_YET
  }

  show({ pages, pageCount, forward, large }: ShownPages): void {
    const first = pages[0]
    const last = pages[pages.length - 1]
    const before = pagesBetween(Math.max(1, first - PAGES_BEFORE), first - 1).reverse()
    const after = pagesBetween(last + 1, Math.min(pageCount, last + PAGES_AFTER))
    this.around = forward ? [...after, ...before] : [...before, ...after]

    for (const slot of this.held()) {
      // A page that failed before it was shown asks again when the reader comes to it.
      if (slot.state === 'failed' && !this.shown.includes(slot.page)) this.drop(slot)
    }
    const cameIntoView = pages.filter(page => !this.shown.includes(page))
    this.shown = pages

    const sharpened = pages.filter(page => large.includes(page) || this.find(page, PAGE_WIDTHS.large))
    this.inSight = [
      ...pages.map(page => this.slot(page, PAGE_WIDTHS.usual)),
      ...sharpened.map(page => this.slot(page, PAGE_WIDTHS.large)),
    ]
    for (const slot of this.inSight) {
      if (cameIntoView.includes(slot.page)) slot.wantedSince = Date.now()
    }
    this.needPages()
  }

  retry(page: number): void {
    for (const slot of this.held()) {
      if (slot.page !== page || slot.state !== 'failed') continue
      slot.state = 'waiting'
      slot.failure = null
    }
    this.needPages()
  }

  override reject(src: string): void {
    super.reject(src)
    this.small.reject(src)
  }

  /** The next `show` starts again. */
  override clear(): void {
    this.shown = []
    this.inSight = []
    this.around = []
    super.clear()
    this.small.clear()
  }

  /** Until the pages in sight are there, those around keep the pictures they have and give up their requests. */
  private needPages(): void {
    const around = this.around.map(page => this.slot(page, PAGE_WIDTHS.usual))
    this.need([...this.inSight, ...(this.inSight.every(isSettled) ? around : around.filter(isSettled))])
  }

  private needSmallPictures(): void {
    const pages = this.shown.filter(page => {
      const usual = this.find(page, PAGE_WIDTHS.usual)

      return !usual || !isSettled(usual)
    })
    if (pages.join() === this.withoutPicture) return
    this.withoutPicture = pages.join()
    this.small.show(pages)
  }

  protected publish(): void {
    this.needSmallPictures()
    if (this.inSight.every(isSettled) && this.around.some(page => !this.find(page, PAGE_WIDTHS.usual))) {
      this.needPages()
      return
    }
    const pages = new Set(this.held().map(({ page }) => page))
    let changed = false
    for (const page of this.pictures.keys()) {
      if (!pages.has(page)) changed = this.pictures.delete(page)
    }
    for (const page of pages) {
      const usual = this.find(page, PAGE_WIDTHS.usual)
      const next: PagePicture = {
        smallSrc: usual?.src ? null : this.small.src(page),
        src: usual?.src ?? null,
        largeSrc: this.find(page, PAGE_WIDTHS.large)?.src ?? null,
        failure: usual?.failure ?? null,
      }
      const known = this.picture(page)
      if ((Object.keys(next) as (keyof PagePicture)[]).every(part => known[part] === next[part])) continue
      this.pictures.set(page, next)
      changed = true
    }
    if (changed) this.notify()
  }
}
