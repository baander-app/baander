import type { IssueState } from '../api/types'
import { fetchPagePicture, IssueRefused, type PageWidth } from './reader-api'

export type PictureFailure = IssueState | 'failed'

export interface PictureSlot {
  readonly page: number
  readonly width: PageWidth
  state: 'waiting' | 'loading' | 'ready' | 'failed'
  readonly abort: AbortController
  /** When the page was asked for or came into view: a page ahead can have waited long before that. */
  wantedSince: number
  src: string | null
  failure: PictureFailure | null
}

function slotKey(page: number, width: PageWidth): string {
  return `${page}@${width}`
}

/**
 * Loads pictures of one issue in the order of need, a few at once, and holds them as object URLs. The
 * server allows no cache for them, so a picture that nobody needs any more is revoked, and a request
 * for it is aborted.
 */
export abstract class PictureLine {
  private readonly issueId: string
  private readonly requestsAtOnce: number
  private readonly slots = new Map<string, PictureSlot>()
  private readonly listeners = new Set<() => void>()

  constructor(issueId: string, requestsAtOnce: number) {
    this.issueId = issueId
    this.requestsAtOnce = requestsAtOnce
  }

  readonly subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener)
    return () => { this.listeners.delete(listener) }
  }

  /** Lets go of every picture and request. */
  clear(): void {
    this.need([])
  }

  /** Counts a picture as failed that has arrived and that the browser cannot draw. */
  reject(src: string): void {
    const slot = this.held().find(other => other.src === src)
    if (!slot) return
    URL.revokeObjectURL(src)
    slot.src = null
    slot.state = 'failed'
    slot.failure = 'failed'
    this.publish()
  }

  /** Called when the slots changed; ends in `notify` when somebody has to know. */
  protected abstract publish(): void

  protected notify(): void {
    for (const listener of this.listeners) listener()
  }

  protected held(): PictureSlot[] {
    return [...this.slots.values()]
  }

  protected find(page: number, width: PageWidth): PictureSlot | undefined {
    return this.slots.get(slotKey(page, width))
  }

  /** The slot of a picture, or a new one that waits. */
  protected slot(page: number, width: PageWidth): PictureSlot {
    return this.find(page, width) ?? {
      page,
      width,
      state: 'waiting',
      abort: new AbortController(),
      wantedSince: 0,
      src: null,
      failure: null,
    }
  }

  protected drop(slot: PictureSlot): void {
    slot.abort.abort()
    if (slot.src) URL.revokeObjectURL(slot.src)
    this.slots.delete(slotKey(slot.page, slot.width))
  }

  /** Keeps the pictures of `wanted`, which stand in the order of need, and drops all others. */
  protected need(wanted: readonly PictureSlot[]): void {
    for (const slot of this.held()) {
      if (!wanted.includes(slot)) this.drop(slot)
    }
    this.slots.clear()
    for (const slot of wanted) this.slots.set(slotKey(slot.page, slot.width), slot)
    this.load()
    this.publish()
  }

  protected load(): void {
    const slots = this.held()
    const free = this.requestsAtOnce - slots.filter(slot => slot.state === 'loading').length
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
}
