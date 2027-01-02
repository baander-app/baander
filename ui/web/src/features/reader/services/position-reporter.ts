import { isAxiosError } from 'axios'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import {
  onAccessTokenChange,
  onPageDeparture,
  prepareKeepaliveRequest,
  sendKeepaliveRequest,
  type PreparedKeepaliveRequest,
} from '@/shared/api-client/keepalive-request'

export const REPORT_AFTER_MS = 1000

/** One report that got lost is nothing to tell, since the next one has the newer place. */
const TELLS_AFTER_FAILURES = 3

/** How long a signed report is kept before it is signed again: the server refuses a proof a minute old. */
const RESIGN_AFTER_MS = 20_000

type Report<Place> = Place & { observedAt: string }

/**
 * Reports the place a member stands at, once the pages rest. A report the server has not confirmed is
 * sent again as the browser leaves, from a request signed ahead, because a proof cannot be signed while
 * a page unloads. The server keeps the newest `observedAt`, so a report that arrives twice changes nothing.
 */
export class PositionReporter<Place extends object, Reading> {
  private readonly path: string
  private readonly onReported: (reading: Reading) => void
  private readonly onRefused: (error: unknown) => void
  private readonly onLost: (isLost: boolean) => void
  private pending: Report<Place> | null = null
  private sending: Report<Place> | null = null
  private timer: ReturnType<typeof setTimeout> | undefined
  private signed: { request: PreparedKeepaliveRequest; at: number } | null = null
  private signing = 0
  private failures = 0
  private isClosed = false
  private readonly unsubscribe: () => void
  private readonly unregister: () => void

  /**
   * @param path where the server takes the reports, which it answers with what it stored
   * @param onRefused gets the reason of a report that the server will never take, while the reports go on
   * @param onLost hears that several reports in a row have failed, and that one came through again
   */
  constructor(
    path: string,
    onReported: (reading: Reading) => void,
    onRefused: (error: unknown) => void = () => undefined,
    onLost: (isLost: boolean) => void = () => undefined,
  ) {
    this.path = path
    this.onRefused = onRefused
    this.onLost = onLost
    this.onReported = onReported
    this.unsubscribe = onAccessTokenChange(() => {
      this.signed = null
      if (this.pending) this.sign()
    })
    this.unregister = onPageDeparture(() => this.depart())
  }

  stand(place: Place): void {
    this.pending = { ...place, observedAt: new Date().toISOString() }
    clearTimeout(this.timer)
    this.timer = setTimeout(() => this.report(), REPORT_AFTER_MS)
    if (!this.signed || Date.now() - this.signed.at > RESIGN_AFTER_MS) this.sign()
  }

  /** Ends the reports. The application goes on, so the last one takes the usual way. */
  close(): void {
    this.isClosed = true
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
    AXIOS_INSTANCE.put<{ data: Reading }>(this.path, position)
      .then(({ data: { data: reading } }) => {
        this.count(0)
        if (this.pending !== position) return
        this.pending = null
        this.onReported(reading)
      })
      .catch((error: unknown) => {
        if (isAxiosError(error) && error.response?.status === 409) {
          if (this.pending === position) this.pending = null
          if (!this.isClosed) this.onRefused(error)
          return
        }
        this.count(this.failures + 1)
        // The next turn, or leaving, reports again.
        console.warn('[Reader] The place could not be saved:', error instanceof Error ? error.message : error)
      })
      .finally(() => {
        if (this.sending === position) this.sending = null
      })
  }

  private count(failures: number): void {
    const wasLost = this.failures >= TELLS_AFTER_FAILURES
    const isLost = failures >= TELLS_AFTER_FAILURES
    this.failures = failures
    if (isLost !== wasLost && !this.isClosed) this.onLost(isLost)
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
    prepareKeepaliveRequest('PUT', this.path)
      .then(request => {
        if (signing === this.signing) this.signed = request ? { request, at } : null
      })
      .catch((error: unknown) => {
        console.warn('[Reader] The report on leaving could not be prepared:', error instanceof Error ? error.message : error)
      })
  }
}
