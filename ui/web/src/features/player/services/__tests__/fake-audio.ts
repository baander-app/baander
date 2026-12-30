/**
 * An audio element that loads, seeks and plays as far as a test drives it. As in browsers, `load` sets
 * the rate back, a seek past the end stops at the end, and `play` on an element at its end begins again.
 */
export class FakeAudio extends EventTarget {
  /** Seconds of each source, by its address; what is not here does not load by itself. */
  readonly lengths: Map<string, number>
  readyState = 0
  duration = Number.NaN
  paused = true
  ended = false
  playbackRate = 1
  preservesPitch = false
  volume = 1
  muted = false
  disableRemotePlayback = false
  error: { code: number; MEDIA_ERR_NETWORK: 2; MEDIA_ERR_SRC_NOT_SUPPORTED: 4 } | null = null
  refusesPlay: DOMException | null = null
  loads: string[] = []
  private source = ''
  private time = 0

  constructor(lengths: Map<string, number>) {
    super()
    this.lengths = lengths
  }

  get src(): string { return this.source }
  set src(value: string) {
    this.source = value === '' ? '' : new URL(value, 'https://baander.app').href
  }

  get currentTime(): number { return this.time }
  set currentTime(value: number) {
    this.time = Number.isNaN(this.duration) ? value : Math.min(value, this.duration)
    this.ended = this.time === this.duration
    queueMicrotask(() => {
      this.dispatchEvent(new Event('seeked'))
      if (this.ended) this.end()
    })
  }

  canPlayType(type: string): string {
    return type === 'audio/mpeg' ? 'probably' : ''
  }

  removeAttribute(name: string): void {
    if (name === 'src') this.source = ''
  }

  load(): void {
    this.readyState = 0
    this.duration = Number.NaN
    this.time = 0
    this.paused = true
    this.ended = false
    this.error = null
    this.playbackRate = 1
    const { source } = this
    if (source === '') return
    this.loads.push(source)
    queueMicrotask(() => {
      const length = this.lengths.get(new URL(source).pathname)
      if (this.source !== source || length === undefined) return
      this.readyState = 4
      this.duration = length
      this.dispatchEvent(new Event('canplay'))
    })
  }

  play(): Promise<void> {
    if (this.refusesPlay) return Promise.reject(this.refusesPlay)
    if (this.ended) this.currentTime = 0
    this.paused = false
    this.dispatchEvent(new Event('play'))
    return Promise.resolve()
  }

  pause(): void {
    if (this.paused) return
    this.paused = true
    queueMicrotask(() => this.dispatchEvent(new Event('pause')))
  }

  /** The stream breaks off, or the browser refuses the source. */
  fail(cause: 'network' | 'unsupported'): void {
    this.error = { code: cause === 'network' ? 2 : 4, MEDIA_ERR_NETWORK: 2, MEDIA_ERR_SRC_NOT_SUPPORTED: 4 }
    this.dispatchEvent(new Event('error'))
  }

  /** What a quarter of a second of listening does. */
  playQuarter(): void {
    if (this.paused || this.ended) return
    this.time = Math.min(this.duration, this.time + this.playbackRate / 4)
    this.dispatchEvent(new Event('timeupdate'))
    if (this.time < this.duration || this.paused) return
    this.ended = true
    this.end()
  }

  private end(): void {
    if (!this.paused) {
      this.paused = true
      this.dispatchEvent(new Event('pause'))
    }
    this.dispatchEvent(new Event('ended'))
  }
}
