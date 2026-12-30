import { isAxiosError } from 'axios'
import { playbackClock, type PlaybackClock } from '@/features/session/services/playback-clock'
import {
  onAccessTokenChange,
  onPageDeparture,
  prepareKeepaliveRequest,
  sendKeepaliveRequest,
  type PreparedKeepaliveRequest,
} from '@/shared/api-client/keepalive-request'
import { createLogger } from '@/shared/lib/logger'
import { capturePrincipal, isCurrentOwnership } from '@/shared/live/ownership'
import type { ListeningPlace, ListeningPositions, ListeningReport } from './listening-positions'

const logger = createLogger('ListeningReporter')

const REPORT_AFTER_PLAY_MS = 30_000
const RETRY_AFTER_MS = 30_000

/** The server refuses a proof that is a minute old. */
const SIGN_AGAIN_AFTER_MS = 20_000

/** The server decided against the report, as for a book that has gone, and decides so again. */
function isRefused(error: unknown): boolean {
  const status = isAxiosError(error) ? error.response?.status : undefined

  return status === 404 || status === 403 || status === 422
}

/**
 * Tells the server where a member is in one book or episode: after every 30 seconds of play, and at
 * once where play stopped or a seek went. A report that failed is sent again until a newer one takes
 * its place or it arrives. While the item plays, a request is signed ahead for a page that goes away,
 * because a proof cannot be signed while a page unloads.
 */
export class ListeningReporter {
  private readonly itemId: string
  private readonly positions: ListeningPositions
  private readonly clock: Pick<PlaybackClock, 'read' | 'elapsed'>
  private readonly owner = capturePrincipal()
  /** Where play is, while the server does not know it. */
  private place: ListeningPlace | null = null
  private unconfirmed: ListeningReport | null = null
  private sending: Promise<void> = Promise.resolve()
  private playedAt: number | null = null
  private playedMs = 0
  private reportedAt = 0
  private retry: ReturnType<typeof setTimeout> | undefined
  private signed: PreparedKeepaliveRequest | null = null
  private signedAt: number | null = null
  private closed = false
  private readonly cleanup: (() => void)[]

  constructor(itemId: string, positions: ListeningPositions, clock: Pick<PlaybackClock, 'read' | 'elapsed'> = playbackClock) {
    this.itemId = itemId
    this.positions = positions
    this.clock = clock
    const online = () => this.sendAgain()
    window.addEventListener('online', online)
    this.cleanup = [
      () => window.removeEventListener('online', online),
      onPageDeparture(() => this.depart()),
      onAccessTokenChange(() => {
        this.signed = null
        this.signedAt = null
      }),
    ]
  }

  /** Called as often as the time moves while the item is heard. */
  play(place: ListeningPlace): void {
    const now = this.clock.elapsed()
    if (this.playedAt !== null) this.playedMs += now - this.playedAt
    this.playedAt = now
    this.place = place
    this.sign(now)
    if (this.playedMs >= REPORT_AFTER_PLAY_MS) {
      this.report(place)
    }
  }

  /** Play stopped here, or a seek went here. */
  stand(place: ListeningPlace): void {
    this.playedAt = null
    this.report(place)
  }

  /** Ends the reports, once the last one has arrived. */
  close(): void {
    this.closed = true
    this.release()
  }

  private report(place: ListeningPlace): void {
    this.playedMs = 0
    this.place = null
    this.unconfirmed = this.dated(place)
    this.send()
  }

  private dated(place: ListeningPlace): ListeningReport {
    this.reportedAt = Math.max(this.clock.read().milliseconds, this.reportedAt + 1)

    return { ...place, observedAt: new Date(this.reportedAt).toISOString() }
  }

  private send(): void {
    clearTimeout(this.retry)
    this.sending = this.sending.then(async () => {
      const report = this.unconfirmed
      if (report === null || !isCurrentOwnership(this.owner)) return
      try {
        await this.positions.report(this.itemId, report)
        if (this.unconfirmed === report) this.unconfirmed = null
      } catch (error) {
        logger.warn('The listening position could not be saved:', error)
        if (isRefused(error)) {
          if (this.unconfirmed === report) this.unconfirmed = null
        } else {
          clearTimeout(this.retry)
          this.retry = setTimeout(() => this.sendAgain(), RETRY_AFTER_MS)
        }
      }
      this.release()
    })
  }

  private sendAgain(): void {
    if (this.unconfirmed !== null) this.send()
  }

  private release(): void {
    if (!this.closed || (this.unconfirmed !== null && isCurrentOwnership(this.owner))) return
    clearTimeout(this.retry)
    this.cleanup.splice(0).forEach(stop => stop())
  }

  private depart(): void {
    const last = this.place === null ? this.unconfirmed : this.dated(this.place)
    if (last === null || this.signed === null || !isCurrentOwnership(this.owner)) return
    sendKeepaliveRequest(this.signed, last)
    this.signed = null
  }

  private sign(now: number): void {
    if (this.signedAt !== null && now - this.signedAt < SIGN_AGAIN_AFTER_MS) return
    this.signedAt = now
    prepareKeepaliveRequest('PUT', this.positions.reportPath(this.itemId))
      .then(request => { this.signed = request })
      .catch((error: unknown) => { logger.warn('The report on leaving could not be prepared:', error) })
  }
}
