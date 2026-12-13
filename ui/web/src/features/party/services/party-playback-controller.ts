import type {
  PartyMediaReference,
  PartySessionResource,
} from '@/shared/api-client/gen/endpoints'
import { partyNoStreamError } from '@/features/player/services/media-delivery'
import type { PlaybackIntent } from '@/features/session/services/playback-execution'
import { createLogger } from '@/shared/lib/logger'
import { usePartyStore } from '../stores/party-store'
import {
  usePartyPlaybackStore,
  type PartyPendingStart,
  type PartyPlaybackMode,
} from '../stores/party-playback-store'
import type {
  PartyMediaObservation,
  PartyMusicOutput,
  PartyVideoOutput,
} from './party-media-outputs'
import { setPartyPlaybackHold } from './party-playback-hold'
import type { PartyPlaybackReport, PartySocket } from './party-socket'
import { PARTY_SYNC } from './party-sync-constants'
import {
  decidePartySync,
  partyTargetPosition,
  type PartyMediaKind,
  type PartySyncEvent,
} from './party-sync-engine'

const logger = createLogger('PartyPlaybackController')

/** What the controller reaches outside the party module. */
export interface PartyPlaybackPorts {
  /** The party socket; it is replaced on an ownership change, so the controller reads it each time. */
  socket: () => PartySocket | null
  /** This tab's player ID, which names it as the member's following device. */
  deviceId: (signal: AbortSignal) => Promise<string>
  /** The signed-in user's public ID. */
  userId: () => string | null
  music: () => PartyMusicOutput | null
  video: () => PartyVideoOutput | null
  /** The URL that plays the party's song in the element, with the party named for its admission. */
  songSource: (element: HTMLAudioElement, songId: string, partyId: string, signal: AbortSignal) => Promise<string>
  /** Pauses the personal playback session wherever it plays. */
  pausePersonal: () => Promise<void>
  stopRadio: () => void
  /** Resumes the audio output inside the tap that asked for party playback. */
  resumeAudio: () => void
  /** Applies the member's own volume, from 0 to 1, to the party's media in this tab. */
  applyVolume: (volume: number) => void
  /** Hands an intent to the personal playback session. */
  forward: (intent: PlaybackIntent) => Promise<void>
  addToParty: (partyId: string, item: PartyMediaReference) => Promise<void>
  /** Leaves the party over HTTP, for when the socket cannot send the leave. */
  leaveOverHttp: (partyId: string) => Promise<void>
  notify: (message: string, kind: 'info' | 'error') => void
}

export interface PartyPlaybackTimers {
  setInterval: (callback: () => void, delayMs: number) => number
  clearInterval: (handle: number) => void
  /** The local clock in milliseconds since the epoch. */
  now: () => number
}

export type PendingStartChoice = 'leave' | 'add' | 'cancel'

/** The calls the sync loop makes on the media, whichever kind plays. */
interface PartyMediaDriver {
  play: (signal: AbortSignal) => Promise<void>
  pause: () => void
  seek: (position: number, signal: AbortSignal) => Promise<void>
  setRate: (rate: number) => void
  observe: () => PartyMediaObservation
}

/** Ticks of the sync loop; the drift tiers act on what it measures. */
const SYNC_INTERVAL_MS = 250
/** How long a seek is assumed to take before one has been measured, in seconds. */
const INITIAL_SEEK_LEAD = 0.25
/** The longest seek lead, in seconds; a slower seek is a stall, not a measure of seek time. */
const MAX_SEEK_LEAD = 3
/** A position within this many seconds of the item's end counts as its end. */
const END_TOLERANCE = 0.1
/** How long a failed load of a party item waits before it tries again. */
const LOAD_RETRY_MS = 5_000

const browserTimers: PartyPlaybackTimers = {
  setInterval: (callback, delayMs) => window.setInterval(callback, delayMs),
  clearInterval: handle => window.clearInterval(handle),
  now: () => Date.now(),
}

const isAbort = (error: unknown) => error instanceof DOMException && error.name === 'AbortError'

const isGestureRefusal = (error: unknown) => error instanceof DOMException && error.name === 'NotAllowedError'

/**
 * Plays the followed party in this tab when this tab is the member's following device. It drives
 * the party's media outputs directly, not the personal playback session: it keeps the media within
 * the sync bound with the sync engine's drift tiers, reports this device's playback every two
 * seconds, and takes the personal player's transport while the party plays here. The personal
 * session is paused when the party takes the players and shown again when the account leaves.
 */
export class PartyPlaybackController {
  private readonly ports: PartyPlaybackPorts
  private readonly timers: PartyPlaybackTimers
  private readonly cleanup: (() => void)[] = []
  private disposed = false
  private deviceId: string | null = null
  private deviceRequest: AbortController | null = null
  private mode: PartyPlaybackMode = 'idle'
  /** The party whose media this tab plays, and the kind of player it took for it. */
  private taken: { partyId: string; kind: 'song' | 'video' } | null = null
  private taking: Promise<void> | null = null
  /** The party item loaded into the media, once its load finished. */
  private loadedItem: string | null = null
  private loadingItem: string | null = null
  private loading: AbortController | null = null
  /** The item whose last load failed, and when the next try may start. */
  private failedItem: string | null = null
  private retryAt = 0
  /** The party refused this member's stream because other members hold all of its streams. */
  private noStream = false
  private operation: AbortController | null = null
  /** The next sync seeks once, whatever the drift. */
  private event: PartySyncEvent | null = 'join'
  /** Measured seek time, in seconds, that a seek of playing media aims ahead by. */
  private seekLead = INITIAL_SEEK_LEAD
  private lastReportAt = 0
  private lastReportedLoaded: string | null = null
  /** A step out or back this tab asked for, which the party state does not show yet. */
  private localStep: 'out' | 'back' | null = null
  private ticking = false

  constructor(ports: PartyPlaybackPorts, timers: PartyPlaybackTimers = browserTimers) {
    this.ports = ports
    this.timers = timers
  }

  start(): () => void {
    this.cleanup.push(usePartyStore.subscribe(() => this.evaluate()))
    const interval = this.timers.setInterval(() => this.tick(), SYNC_INTERVAL_MS)
    this.cleanup.push(() => this.timers.clearInterval(interval))
    if (typeof document !== 'undefined') {
      const visible = () => {
        if (document.visibilityState === 'visible') {
          this.resync()
        }
      }
      const shown = () => this.resync()
      document.addEventListener('visibilitychange', visible)
      window.addEventListener('pageshow', shown)
      this.cleanup.push(() => {
        document.removeEventListener('visibilitychange', visible)
        window.removeEventListener('pageshow', shown)
      })
    }
    this.resolveDevice()
    this.evaluate()
    return () => this.dispose()
  }

  dispose(): void {
    if (this.disposed) {
      return
    }
    this.disposed = true
    this.deviceRequest?.abort()
    this.cleanup.splice(0).forEach(stop => stop())
    this.release()
    usePartyPlaybackStore.getState().reset()
  }

  /**
   * Takes a personal playback intent while the account takes part in a party; true when the party
   * handled it and the personal session must not see it.
   */
  route(intent: PlaybackIntent): boolean {
    if (this.mode === 'idle') {
      return false
    }
    const plays = this.mode === 'following' || this.mode === 'stepped-out'
    if (!plays) {
      if (intent.action === 'load' || intent.action === 'play') {
        this.holdStart(intent)
        return true
      }
      return false
    }
    switch (intent.action) {
      case 'play':
        this.transportPlay()
        return true
      case 'pause':
        this.transportPause()
        return true
      case 'seek':
        this.transportSeek(intent.position)
        return true
      case 'next':
        this.transportSkip()
        return true
      case 'previous':
        this.transportSeek(0)
        return true
      case 'volume':
        this.ports.applyVolume(intent.volume)
        this.ports.video()?.setVolume(intent.volume)
        return true
      case 'load':
        this.holdStart(intent)
        return true
      case 'stop-local-video':
        this.stepOut()
        return true
      // The member keeps their own subtitles in the party, and the party's video advances by the
      // party's queue, so these leave the personal session alone.
      case 'subtitle':
      case 'seek-intro':
      case 'pause-video-at-end':
      case 'advance-episode':
      case 'cancel-episode-advance':
        return true
      default:
        return false
    }
  }

  /**
   * Makes this tab the member's following device. Call it from the tap that asked for it, which
   * also lets the browser start the audio output.
   */
  playHere(): boolean {
    this.ports.resumeAudio()
    const socket = this.ports.socket()
    if (this.deviceId === null || socket === null) {
      return false
    }
    this.event = 'join'
    return socket.playHere(this.deviceId)
  }

  /** Steps out of the party's playback on this device; the media pauses here. */
  stepOut(): void {
    if (this.mode !== 'following') {
      return
    }
    this.localStep = 'out'
    this.ports.socket()?.stepOut()
    this.setMode('stepped-out')
    this.abortOperation()
    this.output()?.pause()
  }

  /** Returns from a step out: the media seeks to the party's position and follows it again. */
  backToParty(): void {
    if (this.mode !== 'stepped-out') {
      return
    }
    this.ports.resumeAudio()
    this.localStep = 'back'
    this.ports.socket()?.returnToParty()
    this.event = 'join'
    this.setMode('following')
    this.tick()
  }

  /** Starts the party's media from the tap the browser asked for. */
  resumeFromGesture(): void {
    this.ports.resumeAudio()
    usePartyPlaybackStore.getState().setNeedsGesture(false)
    this.event = 'join'
    this.tick()
  }

  /** Leaves the followed party; the personal player is shown again as it was set aside. */
  async leave(): Promise<void> {
    const partyId = usePartyStore.getState().sessionId
    if (partyId === null) {
      return
    }
    const socket = this.ports.socket()
    if (socket?.leave()) {
      return
    }
    await this.ports.leaveOverHttp(partyId)
    this.ports.socket()?.unfollow()
  }

  /** Answers the question a held personal playback start asked. */
  async resolvePendingStart(choice: PendingStartChoice): Promise<void> {
    const store = usePartyPlaybackStore.getState()
    const pending = store.pendingStart
    store.setPendingStart(null)
    if (pending === null || choice === 'cancel') {
      return
    }
    const partyId = usePartyStore.getState().sessionId
    if (choice === 'add') {
      if (partyId !== null && pending.addable) {
        await this.addToParty(partyId, pending.intent)
      }
      return
    }
    try {
      await this.leave()
    } catch (error) {
      this.ports.notify(error instanceof Error ? error.message : 'Leaving the party failed.', 'error')
      return
    }
    try {
      await this.ports.forward(pending.intent)
    } catch (error) {
      this.ports.notify(error instanceof Error ? error.message : 'The playback request failed.', 'error')
    }
  }

  private holdStart(intent: PlaybackIntent): void {
    const party = usePartyStore.getState().party
    usePartyPlaybackStore.getState().setPendingStart({
      intent,
      addable: party !== null && intent.action === 'load' && mediaFits(party, intent.media.kind),
    } satisfies PartyPendingStart)
  }

  private async addToParty(partyId: string, intent: PlaybackIntent): Promise<void> {
    if (intent.action !== 'load') {
      return
    }
    const ids = intent.media.kind === 'song' && intent.queue !== undefined
      ? intent.queue.slice(Math.max(0, intent.currentTrackIndex ?? 0))
      : [intent.media.publicId]
    try {
      for (const id of ids) {
        await this.ports.addToParty(partyId, {
          type: intent.media.kind === 'song' ? 'song' : 'video',
          id,
        })
      }
      this.ports.notify(ids.length === 1 ? 'Added to the party' : `Added ${ids.length} songs to the party`, 'info')
    } catch (error) {
      this.ports.notify(error instanceof Error ? error.message : 'Adding to the party failed.', 'error')
    }
  }

  private transportPlay(): void {
    const party = usePartyStore.getState().party
    if (party === null) {
      return
    }
    if (this.mode === 'stepped-out') {
      this.output()?.play(new AbortController().signal).catch((error: unknown) => this.playFailed(error))
      return
    }
    if (this.hasControl(party)) {
      this.ports.socket()?.command({ action: 'play' })
      return
    }
    this.stepOut()
    this.output()?.play(new AbortController().signal).catch((error: unknown) => this.playFailed(error))
  }

  private transportPause(): void {
    const party = usePartyStore.getState().party
    if (party === null) {
      return
    }
    if (this.mode === 'following' && this.hasControl(party)) {
      this.ports.socket()?.command({ action: 'pause' })
      return
    }
    if (this.mode === 'following') {
      this.stepOut()
      return
    }
    this.output()?.pause()
  }

  private transportSeek(position: number): void {
    const party = usePartyStore.getState().party
    if (party === null || !Number.isFinite(position)) {
      return
    }
    if (this.mode === 'following' && this.hasControl(party)) {
      this.ports.socket()?.command({
        action: 'seek',
        position: Math.max(0, position),
      })
      return
    }
    if (this.mode === 'following') {
      this.stepOut()
    }
    this.abortOperation()
    const operation = this.beginOperation()
    this.output()?.seek(Math.max(0, position), operation.signal).catch((error: unknown) => {
      if (!isAbort(error)) {
        logger.warn('A seek of the party media failed.', error)
      }
    })
  }

  private transportSkip(): void {
    const party = usePartyStore.getState().party
    if (party === null) {
      return
    }
    if (this.mode === 'following' && this.hasControl(party)) {
      this.ports.socket()?.command({ action: 'skip' })
      return
    }
    this.ports.notify('Only the host can skip while shared control is off.', 'info')
  }

  /** The host steers the party, and every member does while the host shares control. */
  private hasControl(party: PartySessionResource): boolean {
    return party.hostUserId !== null
      && (party.hostUserId === this.ports.userId() || party.controlShared)
  }

  private resolveDevice(): void {
    const request = new AbortController()
    this.deviceRequest = request
    this.ports.deviceId(request.signal).then(
      id => {
        if (!this.disposed) {
          this.deviceId = id
          this.evaluate()
        }
      },
      (error: unknown) => {
        if (!this.disposed && !isAbort(error)) {
          logger.warn('This tab has no player ID yet, so it cannot follow a party.', error)
        }
      },
    )
  }

  /** Reads the party state and moves this tab into the mode it names. */
  private evaluate(): void {
    if (this.disposed) {
      return
    }
    const { sessionId, party } = usePartyStore.getState()
    if (sessionId === null) {
      this.localStep = null
      this.setMode('idle')
      this.release()
      // Only leaving the party drops a held start: in standby and elsewhere modes every party
      // update runs release(), and the question must stay open until the member answers it.
      usePartyPlaybackStore.getState().setPendingStart(null)
      return
    }
    if (party === null || party.publicId !== sessionId) {
      return
    }
    const userId = this.ports.userId()
    const member = party.members?.find(entry => entry.userId === userId) ?? null
    const followDevice = member?.followDevice ?? null
    if (followDevice === null || followDevice !== this.deviceId) {
      this.localStep = null
      this.setMode(followDevice === null ? 'standby' : 'elsewhere')
      this.release()
      return
    }
    const steppedOut = member?.state === 'stepped_out'
    if ((this.localStep === 'out' && steppedOut) || (this.localStep === 'back' && !steppedOut)) {
      this.localStep = null
    }
    const mode = this.localStep === 'out'
      ? 'stepped-out'
      : this.localStep === 'back'
        ? 'following'
        : steppedOut ? 'stepped-out' : 'following'
    if (mode === 'following' && this.mode !== 'following') {
      this.event = 'join'
    }
    this.setMode(mode)
    this.take(party)
  }

  private setMode(mode: PartyPlaybackMode): void {
    this.mode = mode
    usePartyPlaybackStore.getState().setMode(mode)
  }

  /** Pauses personal playback, then takes the personal players for the party's media. */
  private take(party: PartySessionResource): void {
    if (this.taken?.partyId === party.publicId || this.taking !== null) {
      return
    }
    if (this.taken !== null) {
      this.release()
    }
    const kind = party.kind === 'jam' ? 'song' : 'video'
    this.ports.stopRadio()
    this.taking = this.ports.pausePersonal()
      .catch((error: unknown) => {
        logger.warn('The personal playback did not pause for the party.', error)
      })
      .then(() => {
        this.taking = null
        if (this.disposed || usePartyStore.getState().sessionId !== party.publicId) {
          return
        }
        if (this.mode !== 'following' && this.mode !== 'stepped-out') {
          return
        }
        this.taken = {
          partyId: party.publicId,
          kind,
        }
        this.event = 'join'
        setPartyPlaybackHold({
          partyId: party.publicId,
          takes: kind,
        })
        if (kind === 'song') {
          this.ports.music()?.claim()
        }
        this.tick()
      })
  }

  /**
   * Gives the players back to personal playback, as after leaving the party or when another device
   * takes the following role: the party's media stops here.
   */
  private release(): void {
    this.abortLoading()
    this.abortOperation()
    this.loadedItem = null
    this.failedItem = null
    this.noStream = false
    this.lastReportedLoaded = null
    usePartyPlaybackStore.getState().setNeedsGesture(false)
    const taken = this.taken
    this.taken = null
    if (taken === null) {
      setPartyPlaybackHold(null)
      return
    }
    if (taken.kind === 'song') {
      this.ports.music()?.release()
    } else {
      this.ports.video()?.stop(new AbortController().signal).catch((error: unknown) => {
        logger.warn('The party video did not stop.', error)
      })
    }
    setPartyPlaybackHold(null)
  }

  /** Starts the clock over and seeks once to the party's position, as after a page resume. */
  resync(): void {
    if (this.mode === 'idle') {
      return
    }
    this.ports.socket()?.clock.restart()
    this.event = 'join'
  }

  private output(): PartyMediaDriver | null {
    if (this.taken === null) {
      return null
    }
    if (this.taken.kind === 'video') {
      const video = this.ports.video()
      return video === null
        ? null
        : {
            play: signal => video.play(signal),
            pause: () => {
              video.pause(new AbortController().signal).catch((error: unknown) => {
                logger.warn('The party video did not pause.', error)
              })
            },
            seek: (position, signal) => video.seek(position, signal),
            setRate: rate => video.setRate(rate),
            observe: () => video.observe(),
          }
    }
    const music = this.ports.music()
    return music === null
      ? null
      : {
          play: () => music.play(),
          pause: () => music.pause(),
          seek: (position, signal) => music.seek(position, signal),
          setRate: rate => music.setRate(rate),
          observe: () => music.observe(),
        }
  }

  private mediaKind(): PartyMediaKind {
    return this.taken?.kind === 'song' ? 'music' : 'video'
  }

  private outputLatency(): number | null {
    return this.taken?.kind === 'song' ? this.ports.music()?.outputLatency() ?? null : null
  }

  private beginOperation(): AbortController {
    const operation = new AbortController()
    this.operation = operation
    return operation
  }

  private abortOperation(): void {
    this.operation?.abort()
    this.operation = null
  }

  private abortLoading(): void {
    this.loading?.abort()
    this.loading = null
    this.loadingItem = null
  }

  private playFailed(error: unknown): void {
    if (isGestureRefusal(error)) {
      usePartyPlaybackStore.getState().setNeedsGesture(true)
      return
    }
    if (!isAbort(error)) {
      logger.warn('The party media did not start.', error)
    }
  }

  /** One step of the sync loop, and the report when one is due. */
  tick(): void {
    if (this.disposed || this.ticking || this.taken === null || this.taking !== null) {
      return
    }
    if (this.mode !== 'following' && this.mode !== 'stepped-out') {
      return
    }
    this.ticking = true
    try {
      this.step()
      this.reportDue()
    } finally {
      this.ticking = false
    }
  }

  private step(): void {
    const party = usePartyStore.getState().party
    const output = this.output()
    if (party === null || output === null || party.publicId !== this.taken?.partyId) {
      return
    }
    const item = party.currentItem
    if (item === null || item.mediaId === null) {
      if (this.loadedItem !== null) {
        this.abortOperation()
        output.pause()
        this.loadedItem = null
      }
      return
    }
    const target = this.target(party)
    if (this.loadedItem !== item.publicId) {
      const waiting = this.failedItem === item.publicId && this.timers.now() < this.retryAt
      if (this.loadingItem !== item.publicId && !waiting) {
        this.load(party.publicId, item.publicId, item.mediaId, target ?? party.anchorPosition)
      }
      return
    }
    const observed = output.observe()
    if (this.operation !== null || observed.settling || target === null) {
      return
    }
    if (this.mode === 'stepped-out') {
      return
    }
    const playing = party.playbackState === 'playing'
    const duration = item.duration ?? null
    const atEnd = duration !== null && target >= duration - END_TOLERANCE
    if (!playing || atEnd) {
      output.setRate(1)
      if (!observed.paused) {
        output.pause()
      }
      const distance = Math.abs(observed.position - target)
      if ((this.event !== null || distance > PARTY_SYNC.toleranceSeconds) && !observed.ended) {
        this.event = null
        this.seek(output, target, false)
      }
      return
    }
    const decision = decidePartySync({
      mediaKind: this.mediaKind(),
      position: observed.position,
      target,
      event: this.event ?? undefined,
    })
    this.event = null
    if (decision.action === 'seek') {
      output.setRate(1)
      const lead = duration === null
        ? this.seekLead
        : Math.min(this.seekLead, Math.max(0, duration - END_TOLERANCE - decision.position))
      this.seek(output, decision.position + lead, true)
      return
    }
    output.setRate(decision.playbackRate)
    if (observed.paused && !usePartyPlaybackStore.getState().needsGesture) {
      const operation = this.beginOperation()
      output.play(operation.signal).then(
        () => this.endOperation(operation),
        (error: unknown) => {
          this.endOperation(operation)
          this.playFailed(error)
        },
      )
    }
  }

  private endOperation(operation: AbortController): void {
    if (this.operation === operation) {
      this.operation = null
    }
  }

  /** Seeks through the output's restore path, then starts the media when the party plays. */
  private seek(output: PartyMediaDriver, position: number, play: boolean): void {
    const operation = this.beginOperation()
    const startedAt = this.timers.now()
    output.seek(position, operation.signal)
      .then(async () => {
        if (play) {
          const measured = (this.timers.now() - startedAt) / 1_000
          this.seekLead = Math.min(MAX_SEEK_LEAD, Math.max(0, measured))
          if (!usePartyPlaybackStore.getState().needsGesture) {
            await output.play(operation.signal)
          }
        }
      })
      .then(
        () => this.endOperation(operation),
        (error: unknown) => {
          this.endOperation(operation)
          if (isGestureRefusal(error)) {
            this.playFailed(error)
          } else if (!isAbort(error)) {
            logger.warn('A seek of the party media failed.', error)
            this.event = 'seek'
          }
        },
      )
  }

  private load(partyId: string, itemId: string, mediaId: string, position: number): void {
    this.abortLoading()
    this.abortOperation()
    const loading = new AbortController()
    this.loading = loading
    this.loadingItem = itemId
    this.loadedItem = null
    const start = Math.max(0, position)
    const loaded = this.taken?.kind === 'video'
      ? this.loadVideo(mediaId, partyId, start, loading.signal)
      : this.loadSong(partyId, mediaId, start, loading.signal)
    loaded.then(
      () => {
        if (this.loading !== loading) {
          return
        }
        this.loading = null
        this.loadingItem = null
        this.loadedItem = itemId
        this.failedItem = null
        this.noStream = false
        this.event = 'item-start'
        this.lastReportAt = 0
        this.tick()
      },
      (error: unknown) => {
        if (this.loading !== loading) {
          return
        }
        this.loading = null
        this.loadingItem = null
        if (!isAbort(error)) {
          this.loadFailed(itemId, error)
        }
      },
    )
  }

  /**
   * Tries the item again after a pause. A refusal for want of a free stream is reported as this
   * device's health, so the member's row shows it; the member sees each failure once per item.
   */
  private loadFailed(itemId: string, error: unknown): void {
    const refusal = partyNoStreamError(error)
    const repeated = this.failedItem === itemId && this.noStream === (refusal !== null)
    this.failedItem = itemId
    this.retryAt = this.timers.now() + LOAD_RETRY_MS
    if (this.noStream !== (refusal !== null)) {
      this.noStream = refusal !== null
      this.lastReportAt = 0
    }
    if (repeated) {
      return
    }
    if (refusal !== null) {
      this.ports.notify(refusal.message, 'error')
      return
    }
    logger.warn('The party item did not load.', error)
    this.ports.notify('This party item could not be loaded here.', 'error')
  }

  private async loadVideo(videoId: string, partyId: string, position: number, signal: AbortSignal): Promise<void> {
    const video = this.ports.video()
    if (video === null) {
      throw new Error('The video player is not ready.')
    }
    await video.load(videoId, partyId, position, signal)
  }

  private async loadSong(partyId: string, songId: string, position: number, signal: AbortSignal): Promise<void> {
    const music = this.ports.music()
    if (music === null) {
      throw new Error('The music player is not ready.')
    }
    const url = await this.ports.songSource(music.element(), songId, partyId, signal)
    signal.throwIfAborted()
    await music.load(songId, url, position, signal)
  }

  /** The party's position now, for this tab's media; null until the clock has a sample. */
  private target(party: PartySessionResource): number | null {
    const playing = party.playbackState === 'playing'
    if (!playing) {
      return party.anchorPosition
    }
    const serverNow = this.ports.socket()?.clock.serverNow() ?? null
    const instant = Date.parse(party.anchorAt ?? party.serverTime)
    if (serverNow === null || !Number.isFinite(instant)) {
      return null
    }
    return partyTargetPosition({
      anchor: {
        position: party.anchorPosition,
        instant,
        playing,
      },
      serverNow,
      mediaKind: this.mediaKind(),
      outputLatency: this.outputLatency(),
    })
  }

  /**
   * Reports this device's playback every two seconds, and at once when an item finished loading,
   * which a new item's start waits for.
   */
  private reportDue(): void {
    const now = this.timers.now()
    const loadedChanged = this.loadedItem !== this.lastReportedLoaded
    if (!loadedChanged && now - this.lastReportAt < PARTY_SYNC.reportIntervalMs) {
      return
    }
    const party = usePartyStore.getState().party
    const socket = this.ports.socket()
    if (party === null || socket === null || this.deviceId === null) {
      return
    }
    const item = party.currentItem
    const loaded = item !== null && this.loadedItem === item.publicId
    const observed = loaded ? this.output()?.observe() ?? null : null
    // A member who stepped out plays on their own, so their distance from the party is no drift.
    const target = observed === null || this.mode === 'stepped-out' ? null : this.target(party)
    const drift = observed === null || target === null ? null : observed.position - target
    const report: PartyPlaybackReport = {
      deviceId: this.deviceId,
      itemId: item?.publicId,
      health: !loaded && this.noStream
        ? 'no_stream'
        : !loaded || observed?.buffering
          ? 'buffering'
          : drift !== null && Math.abs(drift) > PARTY_SYNC.toleranceSeconds ? 'catching_up' : 'in_sync',
      ...(observed !== null ? { position: observed.position } : {}),
      ...(drift !== null ? { drift } : {}),
      loaded,
      ended: observed?.ended === true,
    }
    if (socket.report(report)) {
      this.lastReportAt = now
      this.lastReportedLoaded = this.loadedItem
    }
  }
}

/** Whether the party's kind plays the media: songs in a jam, videos in a watch party. */
function mediaFits(party: PartySessionResource, kind: string): boolean {
  return party.kind === 'jam' ? kind === 'song' : kind === 'video'
}

let activeController: PartyPlaybackController | null = null

export function registerPartyPlaybackController(controller: PartyPlaybackController): () => void {
  activeController = controller
  return () => {
    if (activeController === controller) {
      activeController = null
    }
  }
}

/** The controller of this tab's party playback; null while no principal is signed in. */
export function activePartyPlaybackController(): PartyPlaybackController | null {
  return activeController
}
