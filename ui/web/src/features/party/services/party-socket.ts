import { CanceledError } from 'axios'
import {
  getPartySessionIndex,
  getPartySessionShow,
  type PartySessionResource,
  type ReportPartyPlaybackRequest,
  type SteerPartyRequest,
} from '@/shared/api-client/gen/endpoints'
import { createLogger } from '@/shared/lib/logger/logger'
import { captureOwnership, isCurrentOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { authenticatedTransport, type SharedLiveTransport } from '@/shared/live/transport'
import { isPartyRefusal } from '../refusal-messages'
import {
  PARTY_LEAVE_REASONS,
  PARTY_NOTICES,
  usePartyStore,
  type PartyLeaveReason,
  type PartyNoticeKind,
} from '../stores/party-store'
import { PartyClock, type PartyClockOptions } from './party-clock'
import { UnansweredMessages, type PartyMessage as Message } from './unanswered-messages'

const logger = createLogger('PartySocket')

/** The first wait before a failed party read runs again; each failure doubles it, up to the cap. */
const READ_RETRY_FIRST_MS = 1_000
const READ_RETRY_CAP_MS = 30_000

/** Clock samples left unanswered beyond this many are given up, oldest first. */
const PENDING_SAMPLE_LIMIT = 8

const NOTICES: ReadonlySet<string> = new Set(PARTY_NOTICES)
const LEAVE_REASONS: ReadonlySet<string> = new Set(PARTY_LEAVE_REASONS)

export type PartyCommand = Omit<SteerPartyRequest, 'requestId'>

/** A device's sync health in a `party.report`. */
export type PartySyncHealth = ReportPartyPlaybackRequest['health']

export type PartyPlaybackReport = ReportPartyPlaybackRequest

export interface PartySocketOptions {
  transport?: SharedLiveTransport
  /** The local clock and timers the party clock runs on; the browser's by default. */
  clock?: Omit<PartyClockOptions, 'requestServerTime'>
}

interface PendingSample {
  resolve: (serverInstant: number) => void
  reject: (error: Error) => void
}

function isMessage(value: unknown): value is Message {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isPartyState(value: unknown): value is PartySessionResource {
  return isMessage(value)
    && typeof value.publicId === 'string'
    && typeof value.revision === 'number'
    && Number.isFinite(value.revision)
}

function isNotice(value: unknown): value is PartyNoticeKind {
  return typeof value === 'string' && NOTICES.has(value)
}

function isLeaveReason(value: unknown): value is PartyLeaveReason {
  return typeof value === 'string' && LEAVE_REASONS.has(value)
}

/**
 * Speaks the party protocol on the shared application socket for one signed-in principal.
 *
 * Every time the socket opens, it reads over HTTP which party the account takes part in and that
 * party's state, and enters the party's room with `party.join`. Pushes can be missed while the
 * socket is down, so the state read after each open is the one to trust. Pushed `party.state`
 * messages then reach the party store, which keeps the highest revision.
 *
 * The room entry names no device: naming one makes this tab the member's following device, which
 * only `playHere` asks for. The clock samples `party.time` while a party is followed and the
 * socket is open, and starts over with every open.
 */
export class PartySocket {
  readonly clock: PartyClock

  private readonly transport: SharedLiveTransport
  private readonly ownership = captureOwnership()
  private readonly cleanup: (() => void)[] = []
  private readonly samples = new Map<number, PendingSample>()
  private readonly unanswered = new UnansweredMessages(
    message => this.send(message),
    () => usePartyStore.getState().receiveRefusal('rate_limited', 'A later command took the place of one the server dropped.'),
  )
  private sampleSequence = 0
  private disposed = false
  private sampling = false
  /** The party whose room the open socket has entered; null until it enters one. */
  private room: string | null = null
  private read: AbortController | null = null
  private retryTimer: ReturnType<typeof setTimeout> | null = null
  private retryDelay = READ_RETRY_FIRST_MS

  constructor(options: PartySocketOptions = {}) {
    this.transport = options.transport ?? authenticatedTransport
    this.clock = new PartyClock({
      ...options.clock,
      requestServerTime: () => this.requestServerTime(),
    })
  }

  start(): () => void {
    this.cleanup.push(subscribeOwnership(() => {
      if (!this.current()) {
        this.dispose()
      }
    }))
    this.cleanup.push(this.transport.subscribe({
      onOpen: () => this.opened(),
      onClose: () => this.closed(),
      onMessage: message => this.receive(message),
    }))
    this.cleanup.push(this.transport.retain())
    if (this.transport.isConnected()) {
      this.opened()
    }
    return () => this.dispose()
  }

  /** Follows the party the account has just joined or started: reads it and enters its room. */
  follow(sessionId: string): void {
    if (!this.current()) {
      return
    }
    this.setFollowed(sessionId)
    if (this.transport.isConnected()) {
      this.load()
    }
  }

  /** Stops following the party here, as after leaving or ending it over HTTP. Sends nothing. */
  unfollow(): void {
    if (!this.current()) {
      return
    }
    this.stopReading()
    this.forget()
  }

  /**
   * Makes this tab the member's following device with a `party.join` that names it, which also
   * enters the party's room. False when nothing was sent.
   */
  playHere(deviceId: string): boolean {
    const sessionId = usePartyStore.getState().sessionId
    if (sessionId === null) {
      return false
    }
    const sent = this.unanswered.sendJoin({
      type: 'party.join',
      sessionId,
      deviceId,
    })
    if (sent) {
      this.room = sessionId
    }
    return sent
  }

  /** Leaves the followed party with `party.leave`; false, and still following, when not sent. */
  leave(): boolean {
    const sessionId = usePartyStore.getState().sessionId
    if (sessionId === null || !this.send({ type: 'party.leave', sessionId })) {
      return false
    }
    this.unfollow()
    return true
  }

  /**
   * Sends one `party.command` for the followed party. Answers with the command's request ID, or
   * null when nothing was sent. The resulting state arrives as `party.state`, and a refusal as
   * the store's `refusal`. One that a busy server drops is sent again a few times first.
   */
  command(command: PartyCommand): string | null {
    return this.sendWithRequestId('party.command', { ...command })
  }

  stepOut(): string | null {
    return this.sendWithRequestId('party.step', {})
  }

  returnToParty(): string | null {
    return this.sendWithRequestId('party.return', {})
  }

  /** Sends one `party.report` for the followed party; false when not sent. */
  report(report: PartyPlaybackReport): boolean {
    const sessionId = usePartyStore.getState().sessionId
    return sessionId !== null && this.send({
      type: 'party.report',
      sessionId,
      ...report,
    })
  }

  dispose(): void {
    if (this.disposed) {
      return
    }
    this.disposed = true
    this.unanswered.clear()
    this.stopReading()
    this.stopSampling()
    this.cleanup.splice(0).forEach(stop => stop())
  }

  private current(): boolean {
    return !this.disposed && isCurrentOwnership(this.ownership)
  }

  /** The transport can replace its socket without a close, so every open starts over. */
  private opened(): void {
    if (!this.current()) {
      return
    }
    this.room = null
    this.unanswered.clear()
    this.stopSampling()
    usePartyStore.getState().setConnected(true)
    this.load()
  }

  private closed(): void {
    if (!this.current()) {
      return
    }
    this.room = null
    this.unanswered.clear()
    this.stopReading()
    this.stopSampling()
    usePartyStore.getState().setConnected(false)
  }

  private load(): void {
    this.stopReading()
    const read = new AbortController()
    this.read = read
    this.readParty(read.signal).then(
      () => {
        if (this.read === read) {
          this.read = null
          this.retryDelay = READ_RETRY_FIRST_MS
        }
      },
      error => this.readFailed(read, error),
    )
  }

  /**
   * The account takes live part in one party at most. The followed party is kept when the server
   * still lists it; without it, the first one listed is followed.
   */
  private async readParty(signal: AbortSignal): Promise<void> {
    const parties = (await getPartySessionIndex({ signal })).data ?? []
    if (signal.aborted || !this.current()) {
      return
    }
    const followed = usePartyStore.getState().sessionId
    const party = parties.find(listed => listed.publicId === followed) ?? parties[0] ?? null
    if (party === null) {
      this.forget()
      return
    }

    this.setFollowed(party.publicId)
    this.enterRoom(party.publicId)
    this.startSampling()
    const state = (await getPartySessionShow(party.publicId, { signal })).data
    if (signal.aborted || !this.current() || state === undefined) {
      return
    }
    usePartyStore.getState().applyState(state)
  }

  private setFollowed(sessionId: string): void {
    if (usePartyStore.getState().sessionId !== sessionId) {
      this.unanswered.clear()
    }
    usePartyStore.getState().follow(sessionId)
  }

  private forget(): void {
    this.unanswered.clear()
    this.stopSampling()
    this.room = null
    usePartyStore.getState().unfollow()
  }

  private readFailed(read: AbortController, error: unknown): void {
    if (this.read !== read || read.signal.aborted || !this.current() || error instanceof CanceledError) {
      return
    }
    this.read = null
    logger.warn('Reading the party failed; reading it again shortly.', error)
    const delay = this.retryDelay
    this.retryDelay = Math.min(this.retryDelay * 2, READ_RETRY_CAP_MS)
    this.retryTimer = setTimeout(() => {
      this.retryTimer = null
      if (this.current() && this.transport.isConnected()) {
        this.load()
      }
    }, delay)
  }

  private stopReading(): void {
    this.read?.abort()
    this.read = null
    if (this.retryTimer !== null) {
      clearTimeout(this.retryTimer)
      this.retryTimer = null
    }
  }

  /** Sends `party.join` once per open socket and party; the server answers with the party's state. */
  private enterRoom(sessionId: string): void {
    if (this.room === sessionId) {
      return
    }
    if (this.unanswered.sendJoin({ type: 'party.join', sessionId })) {
      this.room = sessionId
    }
  }

  private startSampling(): void {
    if (this.sampling) {
      return
    }
    this.sampling = true
    this.clock.start()
  }

  /** Stops sampling and gives up unanswered samples; the estimate stays until sampling starts over. */
  private stopSampling(): void {
    this.sampling = false
    this.clock.stop()
    for (const sample of this.samples.values()) {
      sample.reject(new Error('The party socket closed before the clock sample was answered.'))
    }
    this.samples.clear()
  }

  /**
   * The echoed `clientTime` matches an answer to its request. A whole sequence number survives
   * the JSON round trip through the server exactly, where a fractional instant might not.
   */
  private requestServerTime(): Promise<number> {
    if (!this.current() || !this.transport.isConnected()) {
      return Promise.reject(new Error('The party socket is closed.'))
    }
    this.sampleSequence += 1
    const clientTime = this.sampleSequence
    const answer = new Promise<number>((resolve, reject) => {
      this.samples.set(clientTime, {
        resolve,
        reject,
      })
    })
    this.giveUpOldestSamples()
    this.send({
      type: 'party.time',
      clientTime,
    })
    return answer
  }

  private giveUpOldestSamples(): void {
    for (const [clientTime, sample] of this.samples) {
      if (this.samples.size <= PENDING_SAMPLE_LIMIT) {
        return
      }
      this.samples.delete(clientTime)
      sample.reject(new Error('The clock sample was never answered.'))
    }
  }

  private receive(message: unknown): void {
    if (!this.current() || !isMessage(message)) {
      return
    }
    switch (message.type) {
      case 'party.joined':
        if (message.sessionId === usePartyStore.getState().sessionId) {
          this.unanswered.joinAnswered()
        }
        return
      case 'party.state':
        this.unanswered.commandAnswered(message.requestId)
        if (isPartyState(message.party)) {
          usePartyStore.getState().applyState(message.party)
        }
        return
      case 'party.time':
        this.answerSample(message)
        return
      case 'party.notice':
        this.receiveNotice(message)
        return
      case 'party.member_event':
        this.receiveMemberEvent(message)
        return
      case 'error':
        this.receiveError(message)
        return
    }
  }

  private receiveError({ reason, message, requestId }: Message): void {
    if (reason === 'rate_limited') {
      if (!this.unanswered.commandDropped(requestId)) {
        return
      }
    } else {
      this.unanswered.commandAnswered(requestId)
      if (isPartyRefusal(reason)) {
        this.unanswered.joinAnswered()
      }
    }
    // Only a party's refusal is stored: any other error would replace one still to be shown.
    if (isPartyRefusal(reason) && typeof message === 'string') {
      usePartyStore.getState().receiveRefusal(reason, message)
    }
  }

  private answerSample(message: Message): void {
    const clientTime = message.clientTime
    if (typeof clientTime !== 'number') {
      return
    }
    const sample = this.samples.get(clientTime)
    if (sample === undefined) {
      return
    }
    this.samples.delete(clientTime)
    const serverInstant = typeof message.serverTime === 'string' ? Date.parse(message.serverTime) : Number.NaN
    if (Number.isFinite(serverInstant)) {
      sample.resolve(serverInstant)
    } else {
      sample.reject(new Error('The clock sample carried no server instant.'))
    }
  }

  private receiveNotice(message: Message): void {
    if (typeof message.sessionId !== 'string' || !isNotice(message.notice)) {
      return
    }
    const store = usePartyStore.getState()
    const followed = store.sessionId
    store.receiveNotice(message.sessionId, message.notice)
    if (followed !== null && usePartyStore.getState().sessionId === null) {
      this.unfollow()
      return
    }
    // The account joined or started a party from another tab or device, so this tab follows it too.
    if (message.notice === 'joined' && followed !== message.sessionId) {
      this.follow(message.sessionId)
    }
  }

  private receiveMemberEvent(message: Message): void {
    const { sessionId, action, userId } = message
    if (typeof sessionId !== 'string' || typeof userId !== 'string' || (action !== 'join' && action !== 'leave')) {
      return
    }
    usePartyStore.getState().receiveMemberEvent({
      sessionId,
      action,
      userId,
      reason: isLeaveReason(message.reason) ? message.reason : null,
    })
  }

  private sendWithRequestId(type: string, payload: Message): string | null {
    const sessionId = usePartyStore.getState().sessionId
    if (sessionId === null) {
      return null
    }
    const requestId = crypto.randomUUID()
    const sent = this.unanswered.sendCommand({
      type,
      sessionId,
      requestId,
      ...payload,
    })
    return sent ? requestId : null
  }

  private send(message: Message): boolean {
    if (!this.current() || !this.transport.isConnected()) {
      return false
    }
    this.transport.send(message)
    return true
  }
}

let active: PartySocket | null = null

/** Makes the socket the one `activePartySocket` answers with until the returned call. */
export function registerPartySocket(socket: PartySocket): () => void {
  active = socket
  return () => {
    if (active === socket) {
      active = null
    }
  }
}

/** The running party socket of the signed-in principal; null while signed out. */
export function activePartySocket(): PartySocket | null {
  return active
}
