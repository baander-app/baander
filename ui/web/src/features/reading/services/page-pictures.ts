import type { IssueState } from '../api/types'
import { fetchPagePicture, IssueRefused, PAGE_WIDTHS, type PageWidth } from './reader-api'

const PAGES_BEFORE = 2
const PAGES_AFTER = 4
/** The server draws one page after the other, for all readers together, so more requests would only wait. */
const REQUESTS_AT_ONCE = 2

/** What a page shows: its picture, a sharper one over it once that is there, or why there is none. */
export interface PagePicture {
  readonly src: string | null
  readonly largeSrc: string | null
  readonly failure: IssueState | 'failed' | null
}

export interface ShownPages {
  pages: readonly number[]
  pageCount: number
  /** The direction of the last turn, which the requests ahead follow. */
  forward: boolean
  /** Whether the shown pages are wider than the usual picture can fill. */
  large: boolean
}

interface Slot {
  readonly page: number
  readonly width: PageWidth
  state: 'waiting' | 'loading' | 'ready' | 'failed'
  readonly abort: AbortController
  /** When the page was asked for or came into view: a page ahead can have waited long before that. */
  wantedSince: number
  src: string | null
  failure: IssueState | 'failed' | null
}

const NOTHING_YET: PagePicture = { src: null, largeSrc: null, failure: null }

function slotKey(page: number, width: PageWidth): string {
  return `${page}@${width}`
}

function pagesBetween(first: number, last: number): number[] {
  return Array.from({ length: Math.max(0, last - first + 1) }, (_, index) => first + index)
}

/**
 * Holds the page pictures of one issue as object URLs: the shown pages, two before them and four
 * after them. The server allows no cache for them, so what leaves this range is revoked, and a request
 * for it is aborted. A few requests run at once, in the order in which the reader will need the pages.
 */
export class PagePictures {
  private readonly issueId: string
  private readonly slots = new Map<string, Slot>()
  private readonly pictures = new Map<number, PagePicture>()
  private readonly listeners = new Set<() => void>()
  private shown: readonly number[] = []

  constructor(issueId: string) {
    this.issueId = issueId
  }

  readonly subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener)
    return () => { this.listeners.delete(listener) }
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
    const kept = new Set([...pages, ...around])

    for (const slot of [...this.slots.values()]) {
      // A page that failed before it was shown asks again when the reader comes to it.
      const failedUnseen = slot.state === 'failed' && !this.shown.includes(slot.page)
      const outgrown = slot.width === PAGE_WIDTHS.large && !pages.includes(slot.page)
      if (failedUnseen || outgrown || !kept.has(slot.page)) this.drop(slot)
    }
    const cameIntoView = pages.filter(page => !this.shown.includes(page))
    this.shown = pages

    const sharpened = pages.filter(page => large || this.slots.has(slotKey(page, PAGE_WIDTHS.large)))
    const wanted = [
      ...pages.map(page => this.slot(page, PAGE_WIDTHS.usual)),
      ...sharpened.map(page => this.slot(page, PAGE_WIDTHS.large)),
      ...around.map(page => this.slot(page, PAGE_WIDTHS.usual)),
    ]
    this.slots.clear()
    for (const slot of wanted) {
      if (cameIntoView.includes(slot.page)) slot.wantedSince = Date.now()
      this.slots.set(slotKey(slot.page, slot.width), slot)
    }
    this.load()
    this.publish()
  }

  retry(page: number): void {
    const failed = [...this.slots.values()].filter(slot => slot.page === page && slot.state === 'failed')
    for (const slot of failed) {
      slot.state = 'waiting'
      slot.failure = null
    }
    this.load()
    this.publish()
  }

  /** Lets go of every picture and request. The next `show` starts again. */
  clear(): void {
    for (const slot of [...this.slots.values()]) this.drop(slot)
    this.shown = []
    this.publish()
  }

  private slot(page: number, width: PageWidth): Slot {
    return this.slots.get(slotKey(page, width)) ?? {
      page,
      width,
      state: 'waiting',
      abort: new AbortController(),
      wantedSince: 0,
      src: null,
      failure: null,
    }
  }

  private drop(slot: Slot): void {
    slot.abort.abort()
    if (slot.src) URL.revokeObjectURL(slot.src)
    this.slots.delete(slotKey(slot.page, slot.width))
  }

  /** The slots stand in the order of need, so the first ones that wait go next. */
  private load(): void {
    const slots = [...this.slots.values()]
    const free = REQUESTS_AT_ONCE - slots.filter(slot => slot.state === 'loading').length
    for (const slot of slots.filter(({ state }) => state === 'waiting').slice(0, Math.max(0, free))) {
      slot.state = 'loading'
      slot.wantedSince = Date.now()
      fetchPagePicture(this.issueId, slot.page, slot.width, slot.abort.signal, () => slot.wantedSince)
        .then(blob => {
          if (slot.abort.signal.aborted) return
          slot.src = URL.createObjectURL(blob)
          slot.state = 'ready'
        })
        .catch((error: unknown) => {
          slot.failure = error instanceof IssueRefused ? error.reason : 'failed'
          slot.state = 'failed'
        })
        .finally(() => {
          if (slot.abort.signal.aborted) return
          this.load()
          this.publish()
        })
    }
  }

  private publish(): void {
    const pages = new Set([...this.slots.values()].map(({ page }) => page))
    let changed = false
    for (const page of this.pictures.keys()) {
      if (!pages.has(page)) changed = this.pictures.delete(page)
    }
    for (const page of pages) {
      const usual = this.slots.get(slotKey(page, PAGE_WIDTHS.usual))
      const large = this.slots.get(slotKey(page, PAGE_WIDTHS.large))
      const next: PagePicture = {
        src: usual?.src ?? null,
        largeSrc: large?.src ?? null,
        failure: usual?.failure ?? null,
      }
      const known = this.picture(page)
      if (known.src === next.src && known.largeSrc === next.largeSrc && known.failure === next.failure) continue
      this.pictures.set(page, next)
      changed = true
    }
    if (changed) for (const listener of this.listeners) listener()
  }
}
