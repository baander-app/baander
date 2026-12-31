import { PictureLine, type PictureFailure } from './picture-line'
import { PAGE_WIDTHS } from './reader-api'

const PAGES_BEFORE = 2
const PAGES_AFTER = 4
/** The server draws one page after the other, for all readers together, so more requests would only wait. */
const REQUESTS_AT_ONCE = 2

/** What a page shows: its picture, a sharper one over it once that is there, or why there is none. */
export interface PagePicture {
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

const NOTHING_YET: PagePicture = { src: null, largeSrc: null, failure: null }

function pagesBetween(first: number, last: number): number[] {
  return Array.from({ length: Math.max(0, last - first + 1) }, (_, index) => first + index)
}

/** Holds the pictures of the shown pages, two before them and four after them. */
export class PagePictures extends PictureLine {
  private readonly pictures = new Map<number, PagePicture>()
  private shown: readonly number[] = []

  constructor(issueId: string) {
    super(issueId, REQUESTS_AT_ONCE)
  }

  picture(page: number): PagePicture {
    return this.pictures.get(page) ?? NOTHING_YET
  }

  show({ pages, pageCount, forward, large }: ShownPages): void {
    const first = pages[0]
    const last = pages[pages.length - 1]
    const before = pagesBetween(Math.max(1, first - PAGES_BEFORE), first - 1).reverse()
    const after = pagesBetween(last + 1, Math.min(pageCount, last + PAGES_AFTER))
    const around = forward ? [...after, ...before] : [...before, ...after]

    for (const slot of this.held()) {
      // A page that failed before it was shown asks again when the reader comes to it.
      if (slot.state === 'failed' && !this.shown.includes(slot.page)) this.drop(slot)
    }
    const cameIntoView = pages.filter(page => !this.shown.includes(page))
    this.shown = pages

    const sharpened = pages.filter(page => large.includes(page) || this.find(page, PAGE_WIDTHS.large))
    const wanted = [
      ...pages.map(page => this.slot(page, PAGE_WIDTHS.usual)),
      ...sharpened.map(page => this.slot(page, PAGE_WIDTHS.large)),
      ...around.map(page => this.slot(page, PAGE_WIDTHS.usual)),
    ]
    for (const slot of wanted) {
      if (cameIntoView.includes(slot.page)) slot.wantedSince = Date.now()
    }
    this.need(wanted)
  }

  retry(page: number): void {
    for (const slot of this.held()) {
      if (slot.page !== page || slot.state !== 'failed') continue
      slot.state = 'waiting'
      slot.failure = null
    }
    this.load()
    this.publish()
  }

  /** The next `show` starts again. */
  override clear(): void {
    this.shown = []
    super.clear()
  }

  protected publish(): void {
    const pages = new Set(this.held().map(({ page }) => page))
    let changed = false
    for (const page of this.pictures.keys()) {
      if (!pages.has(page)) changed = this.pictures.delete(page)
    }
    for (const page of pages) {
      const usual = this.find(page, PAGE_WIDTHS.usual)
      const next: PagePicture = {
        src: usual?.src ?? null,
        largeSrc: this.find(page, PAGE_WIDTHS.large)?.src ?? null,
        failure: usual?.failure ?? null,
      }
      const known = this.picture(page)
      if (known.src === next.src && known.largeSrc === next.largeSrc && known.failure === next.failure) continue
      this.pictures.set(page, next)
      changed = true
    }
    if (changed) this.notify()
  }
}
