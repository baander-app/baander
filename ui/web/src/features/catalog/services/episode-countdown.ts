const COUNTDOWN_MS = 10_000

export interface EpisodeAdvanceOffer {
  sourceEpisodeId: string
  sourceVideoId: string
  targetEpisodeId: string
  targetVideoId: string
  title: string
}

interface CountdownObservation {
  generation: string | null
  available: boolean
  active: boolean
  cancelled: boolean
  playing: boolean
  ended: boolean
  seeking: boolean
  eligible: boolean
  offer: EpisodeAdvanceOffer | null
  fileHash?: string
}

export class EpisodeCountdown {
  private generation: string | null = null
  private committed = false
  private timer: { key: string; remaining: number; deadline: number | null } | null = null

  update(observation: CountdownObservation, now: number): number | null {
    const { generation, available, active, cancelled, playing, ended, seeking, eligible, offer, fileHash } = observation
    if (generation !== this.generation) {
      this.generation = generation
      this.committed = false
      this.timer = null
    }

    if (!generation || !available || !active || cancelled || this.committed || !eligible || !offer) {
      this.timer = null
      return null
    }

    const running = (playing || ended) && !seeking
    const key = JSON.stringify([offer.targetEpisodeId, offer.targetVideoId, fileHash])
    if (this.timer?.key !== key) {
      this.timer = running ? { key, remaining: COUNTDOWN_MS, deadline: now + COUNTDOWN_MS } : null
    }
    const timer = this.timer
    if (!timer) return null
    if (!running && timer.deadline !== null) {
      timer.remaining = Math.max(0, timer.deadline - now)
      timer.deadline = null
    } else if (running && timer.deadline === null) {
      timer.deadline = now + timer.remaining
    }

    // The sum of a clock with decimals and the count, less that clock, can exceed the count by a rounding error.
    const remaining = timer.deadline === null ? timer.remaining : Math.min(timer.remaining, timer.deadline - now)
    return Math.max(0, Math.ceil(remaining / 1000))
  }

  releaseSuperseded(generation: string) {
    if (this.generation !== generation || !this.committed) return false
    this.committed = false
    return true
  }

  commit() {
    this.committed = true
    this.timer = null
  }
}
