import {
  onAccessTokenChange,
  onPageDeparture,
  prepareKeepaliveRequest,
  sendKeepaliveRequest,
  type PreparedKeepaliveRequest,
} from '@/shared/api-client/keepalive-request'
import type { ReadingState } from '../api/types'
import { positionPath, putPosition, type PagePosition } from './reader-api'

export const REPORT_AFTER_MS = 1000

/** How long a signed report is kept before it is signed again: the server refuses a proof a minute old. */
const RESIGN_AFTER_MS = 20_000

/**
 * Reports the page a member stands at, once the pages rest. A report the server has not confirmed is
 * sent again as the browser leaves, from a request signed ahead, because a proof cannot be signed while
 * a page unloads. The server keeps the newest `observedAt`, so a report that arrives twice changes nothing.
 */
export class PositionReporter {
  private readonly issueId: string
  private readonly onReported: (reading: ReadingState) => void
  private pending: PagePosition | null = null
  private sending: PagePosition | null = null
  private timer: ReturnType<typeof setTimeout> | undefined
  private signed: { request: PreparedKeepaliveRequest; at: number } | null = null
  private signing = 0
  private readonly unsubscribe: () => void
  private readonly unregister: () => void

  constructor(issueId: string, onReported: (reading: ReadingState) => void) {
    this.issueId = issueId
    this.onReported = onReported
    this.unsubscribe = onAccessTokenChange(() => {
      this.signed = null
      if (this.pending) this.sign()
    })
    this.unregister = onPageDeparture(() => this.depart())
  }

  stand(page: number): void {
    this.pending = { page, observedAt: new Date().toISOString() }
    clearTimeout(this.timer)
    this.timer = setTimeout(() => this.report(), REPORT_AFTER_MS)
    if (!this.signed || Date.now() - this.signed.at > RESIGN_AFTER_MS) this.sign()
  }

  /** Ends the reports of this issue. The application goes on, so the last one takes the usual way. */
  close(): void {
    clearTimeout(this.timer)
    if (this.pending && this.pending !== this.sending) this.report()
    this.unregister()
    this.unsubscribe()
    this.signing++
  }

  private report(): void {
    const position = this.pending
    if (!position) return
    this.sending = position
    putPosition(this.issueId, position)
      .then(reading => {
        if (this.pending !== position) return
        this.pending = null
        this.onReported(reading)
      })
      .catch((error: unknown) => {
        // The next turn, or leaving, reports again.
        console.warn('[Reader] The page could not be saved:', error instanceof Error ? error.message : error)
      })
      .finally(() => {
        if (this.sending === position) this.sending = null
      })
  }

  private depart(): void {
    if (!this.pending || !this.signed) return
    clearTimeout(this.timer)
    sendKeepaliveRequest(this.signed.request, this.pending)
    this.signed = null
  }

  private sign(): void {
    const signing = ++this.signing
    const at = Date.now()
    prepareKeepaliveRequest('PUT', positionPath(this.issueId))
      .then(request => {
        if (signing === this.signing) this.signed = request ? { request, at } : null
      })
      .catch((error: unknown) => {
        console.warn('[Reader] The report on leaving could not be prepared:', error instanceof Error ? error.message : error)
      })
  }
}
