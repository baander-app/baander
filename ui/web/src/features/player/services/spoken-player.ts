import { isAxiosError } from 'axios'
import { playbackClock } from '@/features/session/services/playback-clock'
import type { PlaybackObservation } from '@/features/session/services/playback-execution'
import { chapterAt, hasMoved, placeAt } from '@/features/session/services/spoken-item'
import type { SpokenItemResource, SpokenItemResourceFilesItem } from '@/shared/api-client/gen/endpoints'
import { createLogger } from '@/shared/lib/logger'
import { spokenTime } from '../stores/player-time-tracker'
import { useSpokenStore, type SpokenStatus } from '../stores/spoken-store'
import type { ListeningPlace } from './listening-positions'
import type { ListeningReporter } from './listening-reporter'
import { MediaCompatibilityError } from './media-delivery'
import { elementReady, playElement, seekElement } from './media-element'
import { sourceIdentity } from './music-delivery'
import { probeServerLiveness } from './server-liveness'
import type { SpokenSource } from './spoken-delivery'
import { takeStreamRetryAfter } from './stream-retry-after'

const logger = createLogger('SpokenPlayer')

/** How often the server is asked whether a conversion is complete. */
const CONVERSION_POLL_MS = 5_000
const FIRST_RETRY_MS = 1_000
const LONGEST_RETRY_MS = 15_000
/** How long a server that does not answer is asked again before play gives up. */
const RETRY_FOR_MS = 120_000
/** The server holds the request for a copy for a minute while it makes the copy. */
const LOAD_TIMEOUT_MS = 75_000
/** Chromium can wait for a cut stream without ever reporting an error. */
const STALL_TIMEOUT_MS = 10_000
const TWICE_IN_A_ROW_MS = 60_000
/** How long before the end of a file, in seconds of listening, the next one is loaded. */
const PRELOAD_SECONDS = 30
/** Updates of the time come four times a second; the end of a chapter within one is awaited exactly. */
const UPDATE_SECONDS = 0.3

export interface SpokenOutput {
  /** The music player's two elements, which the audio graph has captured. */
  readonly elements: readonly [HTMLAudioElement, HTMLAudioElement]
  /** The element that is heard. */
  active(): HTMLAudioElement
  /** Lets the other element be heard, and silences this one. */
  switchTo(audio: HTMLAudioElement): void
  /** Takes the elements from the songs. */
  take(): void
  /** Gives them back. */
  release(): void
  /** Connects the audio graph and starts it. */
  connect(): Promise<void>
  setPlaying(playing: boolean): void
}

export interface SpokenPlayerPorts {
  output: SpokenOutput
  source(audio: HTMLAudioElement, fileId: string, signal: AbortSignal, failedSource?: string): Promise<SpokenSource>
  reporter(item: SpokenItemResource): Pick<ListeningReporter, 'play' | 'stand' | 'close'>
  /** Play ended by itself: at the end of the item, or where the sleep timer stops it. */
  ended(reason: 'item' | 'sleep'): void
  /** Play gave up some time after it was asked for. */
  failed(error: unknown): void
}

/** A file in an element, for as long as the element keeps that source. */
interface LoadedFile {
  audio: HTMLAudioElement
  fileId: string
  src: string
  kind: SpokenSource['kind']
}

/** Waits for the source that the element was given, and gives up on a server that sends nothing. */
async function sourceLoaded(audio: HTMLAudioElement, signal: AbortSignal): Promise<void> {
  const limit = new AbortController()
  const timer = setTimeout(() => limit.abort(), LOAD_TIMEOUT_MS)
  try {
    await elementReady(audio, AbortSignal.any([signal, limit.signal]))
  } finally {
    clearTimeout(timer)
  }
}

const pause = (milliseconds: number, signal: AbortSignal) => new Promise<void>((resolve, reject) => {
  const cancel = () => {
    clearTimeout(timer)
    reject(new DOMException('Playback was given up.', 'AbortError'))
  }
  const timer = setTimeout(() => {
    signal.removeEventListener('abort', cancel)
    resolve()
  }, milliseconds)
  signal.addEventListener('abort', cancel, { once: true })
})

/** The server decided against the request, and decides so again. */
function isRefused(error: unknown): boolean {
  const status = isAxiosError(error) ? error.response?.status : undefined

  return status !== undefined && status >= 400 && status < 500 && status !== 408 && status !== 429
}

/** The stream broke off, where other errors say that the browser cannot play it. */
const isCutOff = (error: MediaError | null) => error === null || error.code === error.MEDIA_ERR_NETWORK

const holds = ({ audio, src }: LoadedFile) => audio.src === src && audio.error === null

/**
 * A stream that the server still converts goes on from where it is, and the server says when it is
 * complete. The element does not tell: Firefox guesses a length for an MP3 stream without one.
 */
const canSeek = (file: LoadedFile) => file.kind !== 'encoded'

/**
 * Whether the element stands at the end of its file, where `play()` would begin the file again. Its
 * length differs from the server's by some milliseconds. Firefox does not call an element ended that
 * was brought there in a pause.
 */
const isAtEnd = ({ audio }: LoadedFile) => (
  audio.currentTime > 0 && (audio.ended || (audio.paused && audio.currentTime >= audio.duration))
)

/**
 * Plays a book or an episode through the music player's two elements, as one item however many files
 * it has: while one file plays in one element, the next one loads in the other.
 */
export class SpokenPlayer {
  private readonly ports: SpokenPlayerPorts
  private readonly removeListeners: () => void
  private item: SpokenItemResource | null = null
  /** Whether it has the elements, which songs use otherwise. */
  private engaged = false
  private reporter: Pick<ListeningReporter, 'play' | 'stand' | 'close'> | null = null
  /** The time in the item while no element tells it. */
  private time = 0
  private rate = 1
  /** Whether it is to play. While a file is on its way this is true and nothing is heard. */
  private wanted = false
  private stopped = true
  /** Whether something was heard that no report names yet. */
  private unreported = false
  /** Counts the times that it was told to go somewhere, so that only the last one is reported. */
  private moves = 0
  private loaded: LoadedFile | null = null
  private next: LoadedFile | null = null
  private preloading: AbortController | null = null
  /** The file whose loading ahead failed: its turn comes when it is to play. */
  private notPreloaded: string | null = null
  /** The last source that an element called unsupported. */
  private refusal: { source: string; at: number } | null = null
  /** The work that brings the player to its time. */
  private work: AbortController | null = null
  private settled: Promise<void> = Promise.resolve()
  private stall: ReturnType<typeof setTimeout> | undefined
  private boundary: ReturnType<typeof setTimeout> | undefined

  constructor(ports: SpokenPlayerPorts) {
    this.ports = ports
    const removers = ports.output.elements.map(audio => this.listen(audio))
    this.removeListeners = () => removers.forEach(remove => remove())
  }

  holdsItem(itemId: string | undefined): boolean {
    return itemId !== undefined && this.item?.publicId === itemId
  }

  observe(): PlaybackObservation {
    return {
      observedState: this.wanted ? 'playing' : this.stopped ? 'stopped' : 'paused',
      position: this.position(),
      rate: this.rate,
    }
  }

  /** Brings the item to the time without a sound. `settle()` tells when it is there. */
  open(item: SpokenItemResource, time: number, rate: number): void {
    if (!this.holdsItem(item.publicId)) {
      this.pause()
      this.forgetFiles()
      this.reporter?.close()
      this.reporter = this.ports.reporter(item)
      this.unreported = false
    }
    const from = this.time
    this.item = item
    this.stopped = false
    // Before the rate, which looks at where play is: the files may be others than before.
    this.moveTo(time)
    this.setRate(rate)
    if (hasMoved(from, this.time)) this.renewSleep()
  }

  seek(time: number): void {
    if (this.item === null) return
    this.moveTo(time)
    this.renewSleep()
    const move = this.moves
    this.settled.then(() => {
      if (move === this.moves) this.report()
    }, () => undefined)
  }

  /** Goes on where it stands, and from the beginning once the item has ended. */
  play(): void {
    if (this.item === null) return
    this.wanted = true
    this.stopped = false
    useSpokenStore.getState().observe({ isPlaying: true })
    if (this.time >= this.item.duration) this.moveTo(0)
    else if (this.work === null) this.run(this.standsInPlace() ? this.start() : this.bring())
  }

  /** Ends a wait for the server as well: `play()` asks again. */
  pause(): void {
    this.time = this.position()
    this.wanted = false
    this.stopped = false
    this.stopWaiting()
    this.work?.abort()
    this.work = null
    this.loaded?.audio.pause()
    this.ports.output.setPlaying(false)
    if (this.unreported) this.report()
    useSpokenStore.getState().observe({ isPlaying: false, status: 'ready' })
  }

  stop(): void {
    this.pause()
    this.stopped = true
  }

  setRate(rate: number): void {
    this.rate = rate
    useSpokenStore.getState().observe({ rate })
    if (this.loaded !== null) this.applyRate(this.loaded)
    if (this.next !== null) this.applyRate(this.next)
    this.update()
  }

  /**
   * Resolves once the player is where it was told to go, and after `patienceMs` at the latest: what
   * the server prepares can take minutes, and play then begins by itself. Rejects when it cannot.
   */
  async settle(patienceMs: number): Promise<void> {
    const work = this.settled
    let timer: ReturnType<typeof setTimeout> | undefined
    const patience = new Promise<'late'>(resolve => { timer = setTimeout(() => resolve('late'), patienceMs) })
    try {
      if (await Promise.race([work, patience]) === 'late') this.tellFailure(work)
    } finally {
      clearTimeout(timer)
    }
  }

  /** Lets go of the elements for something else to play in them. The item keeps its time. */
  yield(): void {
    if (!this.engaged) return
    this.pause()
    this.forgetFiles()
    this.engaged = false
    this.ports.output.release()
  }

  private take(): void {
    this.engaged = true
    this.ports.output.take()
  }

  dispose(): void {
    this.yield()
    this.reporter?.close()
    this.reporter = null
    this.item = null
    this.removeListeners()
  }

  /** Whether the element that is heard only has to go on. */
  private standsInPlace(): boolean {
    const { loaded, item } = this

    return loaded !== null && holds(loaded) && !loaded.audio.ended && loaded.fileId === placeAt(item!, this.time).file.publicId
  }

  private position(): number {
    const { loaded, item } = this
    if (item === null || loaded === null || this.work !== null || !holds(loaded)) return this.time
    const { start, end } = this.spanOf(loaded)

    return isAtEnd(loaded) ? end : Math.min(start + loaded.audio.currentTime, end)
  }

  /** Where a file lies in the item. It lasts until the next one begins. */
  private spanOf({ fileId }: LoadedFile): { start: number; end: number; following: SpokenItemResourceFilesItem | undefined } {
    const { files, duration } = this.item!
    const index = files.findIndex(({ publicId }) => publicId === fileId)
    const following = files[index + 1]

    return { start: files[index].start, end: following?.start ?? duration, following }
  }

  private place(): ListeningPlace | null {
    if (this.item === null) return null
    const { file, offset } = placeAt(this.item, this.time)

    return { file: file.publicId, offsetMs: Math.round(offset * 1000) }
  }

  private report(): void {
    const place = this.place()
    this.unreported = false
    useSpokenStore.getState().observe({ heardAt: playbackClock.read().milliseconds })
    if (place !== null) this.reporter?.stand(place)
  }

  private moveTo(time: number): void {
    if (this.item === null) return
    this.moves++
    this.time = Math.min(Math.max(0, time), this.item.duration)
    spokenTime.update(this.time)
    this.run(this.bring())
  }

  private run(work: Promise<void>): void {
    this.settled = work
    // Whoever waits for `settle()` handles the failure.
    work.catch(() => undefined)
  }

  private tellFailure(work: Promise<void>): void {
    work.catch((error: unknown) => this.ports.failed(error))
  }

  private async bring(failedSource?: string): Promise<void> {
    this.work?.abort()
    this.stopWaiting()
    const work = new AbortController()
    this.work = work
    try {
      await this.load(work.signal, failedSource)
    } catch (error) {
      if (work.signal.aborted) return
      this.work = null
      this.giveUp()
      throw error
    }
    if (this.work !== work) return
    this.work = null
    this.status('ready')
    if (this.wanted) await this.start()
  }

  private giveUp(): void {
    this.wanted = false
    this.ports.output.setPlaying(false)
    useSpokenStore.getState().observe({ isPlaying: false, status: 'ready' })
  }

  private status(status: SpokenStatus): void {
    useSpokenStore.getState().observe({ status })
  }

  private async load(signal: AbortSignal, failedSource?: string): Promise<void> {
    const item = this.item!
    const { file: { publicId: fileId }, offset } = placeAt(item, this.time)
    this.take()
    if (this.loaded?.fileId === fileId && holds(this.loaded) && canSeek(this.loaded)) {
      await seekElement(this.loaded.audio, offset, signal)
      return
    }
    this.dropNext()
    this.loaded = null
    const audio = this.ports.output.active()
    audio.pause()
    const kind = await this.fill(audio, fileId, offset, signal, failedSource)
    this.loaded = { audio, fileId, src: audio.src, kind }
    this.notPreloaded = null
    await seekElement(audio, offset, signal)
  }

  /** Gives the element the file, as often as it takes: an answer that says no ends it, and silence does after a while. */
  private async fill(
    audio: HTMLAudioElement,
    fileId: string,
    offset: number,
    signal: AbortSignal,
    failedSource?: string,
  ): Promise<SpokenSource['kind']> {
    let failed = failedSource
    let retryMs = FIRST_RETRY_MS
    let giveUpAt: number | null = null
    for (;;) {
      let waitMs: number
      let requested = false
      try {
        const source = await this.ports.source(audio, fileId, signal, failed)
        signal.throwIfAborted()
        if (source.url !== null && (source.kind !== 'encoded' || offset === 0)) {
          if (source.kind === 'copy') this.status('preparing')
          audio.src = source.url
          requested = true
          audio.load()
          await sourceLoaded(audio, signal)

          return source.kind
        }
        this.status('preparing')
        giveUpAt = null
        waitMs = CONVERSION_POLL_MS
      } catch (error) {
        signal.throwIfAborted()
        if (error instanceof MediaCompatibilityError || isRefused(error)) throw error
        const busyMs = requested ? takeStreamRetryAfter(audio.src) : null
        const verdict = busyMs === null && requested && !isCutOff(audio.error) ? await this.judge(audio.src) : 'cut-off'
        signal.throwIfAborted()
        if (busyMs !== null) {
          this.status('preparing')
          giveUpAt = null
          waitMs = Math.max(FIRST_RETRY_MS, busyMs)
        } else if (verdict !== 'cut-off') {
          if (verdict === 'refused') failed = audio.src
          waitMs = 0
        } else {
          giveUpAt ??= Date.now() + RETRY_FOR_MS
          if (Date.now() >= giveUpAt) throw error
          this.status('reconnecting')
          waitMs = retryMs
          retryMs = Math.min(retryMs * 2, LONGEST_RETRY_MS)
        }
      }
      await pause(waitMs, signal)
    }
  }

  private async start(): Promise<void> {
    const file = this.loaded!
    this.take()
    await this.ports.output.connect()
    if (!this.wanted || this.loaded !== file || this.work !== null) return
    if (isAtEnd(file)) {
      await this.leave(file)
      return
    }
    this.applyRate(file)
    try {
      await playElement(file.audio)
    } catch (error) {
      if (!this.wanted || this.loaded !== file || this.work !== null) return
      this.giveUp()
      if (error instanceof DOMException && error.name === 'NotAllowedError') this.status('tap-to-resume')
      throw error
    }
    if (!this.wanted) {
      file.audio.pause()
      return
    }
    this.ports.output.setPlaying(true)
    this.status('ready')
    this.announceNext()
  }

  private applyRate({ audio }: LoadedFile): void {
    audio.preservesPitch = true
    audio.playbackRate = this.rate
  }

  /** Asks for the file after this one when the server has to convert it, which takes longer than the last seconds. */
  private announceNext(): void {
    const { item, loaded } = this
    if (item === null || loaded === null || loaded.kind === 'original') return
    const { following } = this.spanOf(loaded)
    if (following === undefined) return
    this.ports.source(loaded.audio, following.publicId, new AbortController().signal).catch((error: unknown) => {
      logger.warn('The next file could not be asked for ahead:', error)
    })
  }

  private preload(file: LoadedFile): void {
    const { following } = this.spanOf(file)
    if (following === undefined || this.preloading !== null) return
    const { publicId: fileId } = following
    if (this.next?.fileId === fileId || this.notPreloaded === fileId) return
    if ((following.start - this.time) / this.rate > PRELOAD_SECONDS) return
    const audio = this.ports.output.elements.find(element => element !== file.audio)!
    const work = new AbortController()
    this.preloading = work
    this.ports.source(audio, fileId, work.signal).then(async ({ url, kind }) => {
      work.signal.throwIfAborted()
      if (url === null) throw new Error('The conversion has not begun.')
      audio.src = url
      audio.load()
      await sourceLoaded(audio, work.signal)
      this.next = { audio, fileId, src: audio.src, kind }
      this.applyRate(this.next)
    }).catch((error: unknown) => {
      if (work.signal.aborted) return
      this.notPreloaded = fileId
      logger.warn('The next file could not be loaded ahead:', error)
    }).finally(() => {
      if (this.preloading === work) this.preloading = null
    })
  }

  private dropNext(): void {
    this.preloading?.abort()
    this.preloading = null
    this.next = null
  }

  /** The file played to its end, or was brought there. */
  private async leave(file: LoadedFile): Promise<void> {
    const { end, following } = this.spanOf(file)
    if (this.fallsAsleep(end)) return
    this.time = end
    spokenTime.update(end)
    if (following === undefined) {
      this.finish('item')
      return
    }
    const next = this.next
    if (next?.fileId !== following.publicId || !holds(next)) {
      await this.bring()
      return
    }
    this.next = null
    this.loaded = next
    const started = next.audio.play()
    this.ports.output.switchTo(next.audio)
    this.announceNext()
    started.catch((error: unknown) => {
      if (!this.wanted || this.loaded !== next) return
      logger.warn('The next file did not start:', error)
      this.recover(next)
    })
  }

  private finish(reason: 'item' | 'sleep'): void {
    this.wanted = false
    this.unreported = false
    this.stopWaiting()
    this.loaded?.audio.pause()
    this.ports.output.setPlaying(false)
    useSpokenStore.getState().observe({ isPlaying: false })
    this.report()
    this.ports.ended(reason)
  }

  /** The sleep timer waits for the end of the chapter that play was moved to. */
  private renewSleep(): void {
    useSpokenStore.getState().renewSleep(chapterAt(this.item!, this.time).end)
  }

  /** Whether play stopped because it came to the end of the chapter that the sleep timer waits for. */
  private fallsAsleep(time: number): boolean {
    const end = useSpokenStore.getState().sleep?.chapterEnd ?? null
    // The last chapter ends with the item, which stops by itself.
    if (end === null || end >= this.item!.duration) return false
    if (time >= end) {
      this.time = end
      spokenTime.update(end)
      this.finish('sleep')
      return true
    }
    clearTimeout(this.boundary)
    const seconds = (end - time) / this.rate
    if (seconds < UPDATE_SECONDS) this.boundary = setTimeout(() => this.update(), seconds * 1000)
    return false
  }

  private update(): void {
    const { loaded } = this
    if (loaded === null || this.work !== null || !this.wanted || loaded.audio.paused || !holds(loaded)) return
    const time = this.position()
    if (this.fallsAsleep(time)) return
    this.time = time
    spokenTime.update(time)
    const place = this.place()
    if (place !== null) this.reporter?.play(place)
    this.unreported = true
    this.preload(loaded)
  }

  private recover(file: LoadedFile): void {
    const { error } = file.audio
    this.loaded = null
    if (!this.wanted) return
    this.status('reconnecting')
    this.run(isCutOff(error) ? this.bring() : this.recoverRefused(file.src))
    this.tellFailure(this.settled)
  }

  private async recoverRefused(src: string): Promise<void> {
    const verdict = await this.judge(src)
    if (this.wanted && this.loaded === null && this.work === null) await this.bring(verdict === 'refused' ? src : undefined)
  }

  /**
   * What an element means that calls its source unsupported. It says so of a format that the browser
   * does not know, and also when the server refuses the request, as it does for an address that has
   * expired or a copy that failed: a new negotiation then helps. So only a source that is refused
   * twice in a row is one for the server to replace, and not even that while the server is away.
   */
  private async judge(src: string): Promise<'negotiate-again' | 'refused' | 'cut-off'> {
    const source = sourceIdentity(src)
    const isRepeated = this.refusal?.source === source && Date.now() - this.refusal.at < TWICE_IN_A_ROW_MS
    this.refusal = { source, at: Date.now() }
    if (!isRepeated) return 'negotiate-again'

    return await probeServerLiveness() === 'up' ? 'refused' : 'cut-off'
  }

  private stopWaiting(): void {
    clearTimeout(this.stall)
    clearTimeout(this.boundary)
    this.stall = undefined
  }

  private forgetFiles(): void {
    const own = [this.loaded, this.next].filter(file => file !== null).filter(holds)
    this.loaded = null
    this.dropNext()
    this.notPreloaded = null
    for (const { audio } of own) {
      audio.pause()
      audio.removeAttribute('src')
      audio.load()
    }
  }

  private listen(audio: HTMLAudioElement): () => void {
    const current = () => {
      const { loaded } = this
      return loaded !== null && loaded.audio === audio && audio.src === loaded.src && this.work === null ? loaded : null
    }
    const listeners: Record<string, () => void> = {
      timeupdate: () => {
        if (current() === null) return
        this.stopWaiting()
        this.update()
      },
      pause: () => {
        // The browser paused it by itself, as when headphones are pulled out.
        if (current() !== null && this.wanted && audio.paused && !audio.ended) this.pause()
      },
      ended: () => {
        const file = current()
        if (file === null || !audio.ended || !this.wanted) return
        this.run(this.leave(file))
        this.tellFailure(this.settled)
      },
      error: () => {
        const file = current()
        if (file !== null && audio.error !== null) {
          this.stopWaiting()
          this.recover(file)
        }
      },
    }
    const onWait = () => {
      const file = current()
      if (file === null || !this.wanted || this.stall !== undefined) return
      const from = audio.currentTime
      this.stall = setTimeout(() => {
        this.stall = undefined
        if (current() === file && this.wanted && !audio.paused && audio.currentTime === from) this.recover(file)
      }, STALL_TIMEOUT_MS)
    }
    listeners.waiting = onWait
    listeners.stalled = onWait
    for (const [name, listener] of Object.entries(listeners)) audio.addEventListener(name, listener)

    return () => {
      this.stopWaiting()
      for (const [name, listener] of Object.entries(listeners)) audio.removeEventListener(name, listener)
    }
  }
}
