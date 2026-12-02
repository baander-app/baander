import {
  onAccessTokenChange,
  prepareKeepaliveRequest,
  sendKeepaliveRequest,
  type PreparedKeepaliveRequest
} from '@/shared/api-client/keepalive-request'

/** How long a signed release is kept before it is signed again: the server refuses a proof a minute old. */
export const RELEASE_RESIGN_MS = 20_000

/**
 * Keeps the cancellation of a player's transcode session signed, so that a page that goes away
 * ends its stream as it unloads: a DPoP proof cannot be signed while unloading. A closed tab, a
 * reload and a navigation to another site end the stream this way. A page that sends nothing, such
 * as a crashed one or a hidden one whose timers let the proof age, is ended by the server once its
 * playback registration has been gone for a minute.
 */
export class TranscodeSessionRelease {
  private sessionId: string | null = null
  private prepared: { sessionId: string; request: PreparedKeepaliveRequest; signedAt: number } | null = null
  private preparation = 0
  private signing = false
  private readonly now: () => number
  private readonly unsubscribe: () => void

  constructor(now: () => number = () => Date.now()) {
    this.now = now
    this.unsubscribe = onAccessTokenChange(() => this.sign())
  }

  /** Names the session the page would end if it went away now, and signs its cancellation when that is due. */
  track(sessionId: string | null): void {
    if (sessionId !== this.sessionId) {
      this.sessionId = sessionId
      this.prepared = null
      this.sign()
      return
    }
    if (sessionId === null || this.signing) return
    if (this.prepared && this.now() - this.prepared.signedAt < RELEASE_RESIGN_MS) return
    this.sign()
  }

  /** Sends the signed cancellation of the session the page still holds; the page is going away. */
  send(): void {
    const prepared = this.prepared
    if (!prepared || prepared.sessionId !== this.sessionId) return
    this.prepared = null
    sendKeepaliveRequest(prepared.request)
  }

  dispose(): void {
    this.unsubscribe()
    this.preparation++
    this.sessionId = null
    this.prepared = null
  }

  private sign(): void {
    const sessionId = this.sessionId
    const preparation = ++this.preparation
    this.signing = sessionId !== null
    if (sessionId === null) return
    prepareKeepaliveRequest('DELETE', `/api/transcode/sessions/${encodeURIComponent(sessionId)}`)
      .then(request => {
        if (preparation !== this.preparation) return
        this.prepared = request ? { sessionId, request, signedAt: this.now() } : null
      })
      .catch((error: unknown) => {
        console.warn('[Player] A stream release could not be prepared:', error instanceof Error ? error.message : error)
      })
      .finally(() => {
        if (preparation === this.preparation) this.signing = false
      })
  }
}
