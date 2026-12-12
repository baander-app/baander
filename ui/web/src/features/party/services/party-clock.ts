import { PARTY_SYNC } from './party-sync-constants'

export interface PartyClockTimers {
  setTimeout: (callback: () => void, delayMs: number) => number
  clearTimeout: (handle: number) => void
}

export interface PartyClockOptions {
  /** Sends one `party.time` request and resolves with the server instant of its answer, in milliseconds since the epoch. */
  requestServerTime: () => Promise<number>
  /** A monotonic local clock in milliseconds. */
  now?: () => number
  timers?: PartyClockTimers
}

interface ClockSample {
  roundTrip: number
  /** Server instant minus local instant, taken at the midpoint of the round trip. */
  offset: number
}

const browserTimers: PartyClockTimers = {
  setTimeout: (callback, delayMs) => window.setTimeout(callback, delayMs),
  clearTimeout: handle => window.clearTimeout(handle),
}

/**
 * Estimates the server's anchor clock from `party.time` samples. Each sample assumes the server
 * read its clock halfway through the round trip, so its error is at most half the round trip;
 * the estimate uses the sample with the lowest round trip in the window.
 */
export class PartyClock {
  private readonly requestServerTime: () => Promise<number>
  private readonly now: () => number
  private readonly timers: PartyClockTimers
  private samples: ClockSample[] = []
  private running = false
  /** Answers to requests sent before the last start or stop belong to another generation and are dropped. */
  private generation = 0
  private timer: number | null = null
  private lastSentAt = 0

  constructor(options: PartyClockOptions) {
    this.requestServerTime = options.requestServerTime
    this.now = options.now ?? (() => performance.now())
    this.timers = options.timers ?? browserTimers
  }

  /** Starts sampling from an empty window; a running clock starts over. */
  start(): void {
    this.stop()
    this.samples = []
    this.running = true
    this.tick()
  }

  stop(): void {
    this.running = false
    this.generation += 1
    this.cancelTimer()
  }

  /**
   * Starts over after a reconnect or a page resume. The monotonic clock need not advance while
   * a page is suspended, so samples from before it can measure a different offset.
   */
  restart(): void {
    if (this.running) {
      this.start()
    }
  }

  /** The estimated server instant now, in milliseconds since the epoch; null before the first sample. */
  serverNow(): number | null {
    const best = this.bestSample()
    return best === null ? null : this.now() + best.offset
  }

  /** True once the window holds enough samples for the estimate to be trusted. */
  isSettled(): boolean {
    return this.samples.length >= PARTY_SYNC.clock.warmUpSamples
  }

  /**
   * The next request is scheduled when this one is sent, not when it is answered, so a request
   * that is refused or never answered does not stop sampling.
   */
  private tick(): void {
    this.timer = null
    this.sendSample()
    this.schedule(this.isSettled() ? PARTY_SYNC.clock.steadyIntervalMs : PARTY_SYNC.clock.warmUpIntervalMs)
  }

  private sendSample(): void {
    const generation = this.generation
    const sentAt = this.now()
    this.lastSentAt = sentAt
    this.requestServerTime().then(
      serverInstant => {
        if (generation === this.generation) {
          this.record(sentAt, this.now(), serverInstant)
        }
      },
      () => {},
    )
  }

  private record(sentAt: number, receivedAt: number, serverInstant: number): void {
    this.samples.push({
      roundTrip: receivedAt - sentAt,
      offset: serverInstant - (sentAt + receivedAt) / 2,
    })
    if (this.samples.length > PARTY_SYNC.clock.sampleWindow) {
      this.samples.shift()
    }
    // The warm-up tick already scheduled assumed the window was short; the steady cadence runs
    // from the last request sent.
    if (this.samples.length === PARTY_SYNC.clock.warmUpSamples) {
      this.schedule(this.lastSentAt + PARTY_SYNC.clock.steadyIntervalMs - this.now())
    }
  }

  private bestSample(): ClockSample | null {
    let best: ClockSample | null = null
    for (const sample of this.samples) {
      if (best === null || sample.roundTrip < best.roundTrip) {
        best = sample
      }
    }
    return best
  }

  private schedule(delayMs: number): void {
    this.cancelTimer()
    this.timer = this.timers.setTimeout(() => this.tick(), delayMs)
  }

  private cancelTimer(): void {
    if (this.timer !== null) {
      this.timers.clearTimeout(this.timer)
      this.timer = null
    }
  }
}
