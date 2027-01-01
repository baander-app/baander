import type { QueryClient } from '@tanstack/react-query'
import type {
  ApiError,
  OverridePlaybackRequest,
  PlaybackCommandResource,
  PlaybackEndpointResource,
  PlaybackSnapshotResource
} from '@/shared/api-client/gen/endpoints'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { authenticatedTransport, type SharedLiveTransport } from '@/shared/live/transport'
import { captureOwnership, isCurrentOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { getDeviceId, getDeviceName } from '../utils/device-id'
import { isBesideQueue, MEDIA_KINDS, parsePlaybackSnapshot, type PlaybackMediaKind } from './playback-protocol'
import { isStoppedRemoteForVideoResume, matchesEpisodeAdvance, matchesVideoEndPause } from './video-playback-guards'
import { announceListenerAction, EpisodeAdvanceSuperseded, getPlaybackAdapter, getPlaybackAdapters, PlaybackIntentRefused, PlaybackPreparationAbandoned, playsOutsideSession, registerPlaybackIntentHandler, RESTART_AFTER_SECONDS, type EpisodeAdvanceIntent, type EpisodeCancellationIntent, type PlaybackIntent, type PlaybackObservation, type PlaybackQueueOperation } from './playback-execution'
import { PlaybackLocalRecovery, type LocalRecoveryState, type RecoveryEndpoint } from './playback-local-recovery'
import type { PlaybackRecoveryCheckpoint, PlaybackRecoveryRecord } from './playback-recovery-store'
import { PlaybackCommandRunner, type PlaybackAcknowledgement } from './playback-command-runner'
import { hasUnconfirmedPlayback, UNCONFIRMED_PLAYBACK_REFUSAL } from './playback-status'
import { playbackPageId } from './playback-page-identity'
import { CLOSE_REPORT_PATH, PlaybackCloseReporter } from './playback-close-reporter'
import { observePlaybackDate, playbackClock } from './playback-clock'
import { MediaCompatibilityError } from '@/features/player/services/media-delivery'
import { partyPlaysHere, routeIntentToParty } from '@/features/party/services/party-playback-hold'

type RequestResult = NonNullable<PlaybackSnapshotResource['requestResult']>
type TransferResult = NonNullable<PlaybackSnapshotResource['transferResult']>
type ControlSnapshot = PlaybackSnapshotResource
type ControlPath = '/api/session/control' | '/api/session/advance'

interface PendingRequest {
  path: ControlPath
  payload: Record<string, unknown>
  resolve: () => void
  reject: (error: Error) => void
  lastRevision: number
  commandId: string | null
  reading: boolean
}

type LoadIntent = Extract<PlaybackIntent, { action: 'load' }>

/** What the target of a transfer starts in place of what the session holds. */
type TransferredMedia = Pick<LoadIntent, 'media' | 'position' | 'rate' | 'desiredState'>

interface PendingTransfer {
  payload: { requestId: string; expectedRevision: number; targetIncarnationId: string } & Partial<TransferredMedia>
  attemptId: string | null
  resolve: () => void
  reject: (error: Error) => void
  reading: boolean
  lastRevision: number
  /** When the first of the reads that have gone unanswered since the last answer was sent. */
  unansweredSince: number | null
  /** Aborted when the listener gives the playback up before this tab started it. */
  abandon?: AbortSignal
}

/** An incarnation this page stopped playing for and has not yet reported closed. */
interface ClosedIncarnation {
  endpoint: PlaybackEndpointResource
  checkpoint: PlaybackRecoveryCheckpoint
}
let retirement: { owner: ReturnType<typeof captureOwnership>; closing: Promise<ClosedIncarnation | null> } | null = null

const PRESENCE_INTERVAL_MS = 10_000
const REQUEST_TIMEOUT_MS = 15_000
/** How long the server keeps a command deliverable. A page that cannot be registered for that long cannot be commanded. */
const COMMAND_LIFETIME_MS = 20_000
const REGISTRATION_RETRY_MS = 1_000
/** How soon a transfer whose state read went unanswered is read again. */
const TRANSFER_REREAD_MS = 1_000
/** How long a transfer is read again while none of its reads is answered. */
const TRANSFER_UNANSWERED_LIMIT_MS = 30_000
const OVERRIDE_PATH = '/api/session/override'
/** How long a refused request still says what the listener wants once the hold on the session is overridden. */
const REFUSED_REQUEST_LIFETIME_MS = 120_000

/** Whether the server answered the request that failed, as opposed to a request the network dropped or that timed out. */
function answered(error: unknown): boolean {
  return (error as { response?: unknown } | null)?.response != null
}

function isStaleControl(error: unknown): boolean {
  const response = (error as { response?: { status: number; data?: ApiError } } | null)?.response
  return response?.status === 409 && response.data?.error?.details?.reason === 'playback_control_stale_revision'
}

/** Where a copy of a song stands in the queue, which can hold several. Copies are counted from 0. */
function indexOfCopy(queue: string[], publicId: string | null, occurrence = 0): number {
  return queue.findIndex(value => value === publicId && occurrence-- === 0)
}

/** A request this tab was refused for unconfirmed playback, which an override may start again. */
class RefusedRequest {
  private readonly intent: PlaybackIntent
  private readonly at: number

  constructor(intent: PlaybackIntent, at: number) {
    this.intent = intent
    this.at = at
  }

  /**
   * The refused intent while it is still what the listener wants at `now`. The wall clock keeps
   * counting while the machine sleeps: a refusal older than the limit, or one the clock puts in
   * the future, starts nothing.
   */
  freshIntent(now: number): PlaybackIntent | null {
    const age = now - this.at
    return age >= 0 && age <= REFUSED_REQUEST_LIFETIME_MS ? this.intent : null
  }
}

export const PLAYBACK_SESSION_KEY = ['session', 'current'] as const
export const PLAYBACK_CONNECTION_KEY = ['session', 'connection'] as const
export interface PlaybackConnection {
  endpoint: Omit<PlaybackEndpointResource, 'capability'> | null
  connected: boolean
  error: string | null
  localRecovery?: LocalRecoveryState
}

export class PlaybackSessionCoordinator {
  private readonly ownership = captureOwnership()
  private readonly endpointId = crypto.randomUUID()
  private clientRequestId: string | null = null
  private readonly identityWaiters = new Set<{ resolve: (id: string) => void; reject: (error: unknown) => void }>()
  private readonly runner = new PlaybackCommandRunner(ack => this.acknowledge(ack), (command, signal) => this.checkpointCommand(command, signal),
    () => this.giveSignOfLife())
  private endpoint: PlaybackEndpointResource | null = null
  private snapshot: PlaybackSnapshotResource | null = null
  private readonly transfers = new Set<PendingTransfer>()
  private readonly httpRequests = new Set<AbortController>()
  private readonly pendingRequests = new Map<string, PendingRequest>()
  private readonly registrationReady = new Set<() => void>()
  private intentTail: Promise<void> = Promise.resolve()
  private queuedStep: { intent: Extract<PlaybackIntent, { action: 'seek' | 'volume' | 'rate' }>; result: Promise<void> } | null = null
  private disposed = false
  private connection = 0
  private localQualified = false
  private suspended = false
  private executionBlocked = false
  private presenceConfirmedAt: number | null = null
  private registrationStartedAt: number | null = null
  private ready = false
  private registrationPending = false
  /** Whether the socket now open carries an answered registration: the server reaches the page only through such a socket. */
  private socketRegistered = false
  private registrationRetry: ReturnType<typeof setTimeout> | undefined
  private registrationDeadline: ReturnType<typeof setTimeout> | undefined
  private transferReread: ReturnType<typeof setTimeout> | undefined
  private cleanup: (() => void)[] = []
  private interval: ReturnType<typeof setInterval> | undefined
  private recovery: Promise<void> = Promise.resolve()
  private closed: ClosedIncarnation | null = null
  /** Whether the page has disconnected, and stopped its players, since its last answered registration. */
  private returning = false
  /** Every incarnation this page has been assigned. A snapshot that names any of them names this page. */
  private readonly incarnations = new Set<string>()
  /** Set from the moment a page that never disconnected sends its registration until the answer is bound. */
  private rebinding = false
  /** The last request this tab was refused for unconfirmed playback, when starting it again is what an override is for. */
  private refused: RefusedRequest | null = null
  private readonly closeReport = new PlaybackCloseReporter({
    current: () => this.current(),
    endpoint: () => this.endpoint,
    snapshot: () => this.snapshot,
    cursor: snapshot => this.cursor(snapshot),
    checkpoint: (snapshot, position) => this.checkpointAt(snapshot, position),
  })

  private readonly client: QueryClient
  private readonly transport: SharedLiveTransport
  private readonly localRecovery?: PlaybackLocalRecovery

  constructor(client: QueryClient, transport: SharedLiveTransport = authenticatedTransport, localRecovery?: PlaybackLocalRecovery) {
    this.client = client
    this.transport = transport
    this.localRecovery = localRecovery
  }

  start(): () => void {
    this.publish(false, null)
    // While the account takes part in a party, its playback controller sees each intent first: the
    // personal transport steers the party's playback in the tab that plays it.
    this.cleanup.push(registerPlaybackIntentHandler(intent => routeIntentToParty(intent) ? Promise.resolve() : this.request(intent)))
    this.cleanup.push(subscribeOwnership(() => {
      if (!this.current()) this.dispose()
    }))
    this.cleanup.push(this.transport.subscribe({
      onOpen: () => { this.opened() },
      onClose: () => { this.disconnect() },
      onMessage: message => this.message(message),
      onError: error => {
        this.fail(error)
        this.unreplaced()
      },
    }))
    this.cleanup.push(this.transport.retain())
    this.cleanup.push(this.closeReport.start())
    if (this.transport.isConnected()) this.register()
    // Only an unloading page reports its close. A tab that is merely hidden keeps playing, and
    // nothing tells the two apart but this event.
    const hide = () => {
      this.closeReport.send()
      this.suspended = true
      this.disconnect()
      this.localRecovery?.dispose()
    }
    const show = () => {
      if (!this.suspended || !this.current()) return
      this.suspended = false
      this.retry().catch(error => this.fail(error))
    }
    window.addEventListener('pagehide', hide)
    window.addEventListener('pageshow', show)
    this.cleanup.push(() => { window.removeEventListener('pagehide', hide); window.removeEventListener('pageshow', show) })
    this.interval = setInterval(() => { this.observe().catch(error => this.fail(error)) }, PRESENCE_INTERVAL_MS)
    return () => this.dispose()
  }

  async getClientRequestId(signal: AbortSignal): Promise<string> {
    const check = () => {
      signal.throwIfAborted()
      if (!this.current()) throw new Error('Playback account or runtime changed.')
    }
    check()
    const id = this.clientRequestId ?? await new Promise<string>((resolve, reject) => {
      const waiter = {
        resolve: (value: string) => { cleanup(); resolve(value) },
        reject: (error: unknown) => { cleanup(); reject(error) },
      }
      const abort = () => waiter.reject(signal.reason)
      const cleanup = () => {
        this.identityWaiters.delete(waiter)
        signal.removeEventListener('abort', abort)
      }
      this.identityWaiters.add(waiter)
      signal.addEventListener('abort', abort, { once: true })
    })
    check()
    return id
  }

  private current(): boolean {
    return !this.disposed && isCurrentOwnership(this.ownership)
  }

  private publish(connected: boolean, error: string | null): void {
    if (!this.current()) return
    const endpoint = this.endpoint
    this.client.setQueryData<PlaybackConnection>(PLAYBACK_CONNECTION_KEY, {
      endpoint: endpoint ? { destinationId: endpoint.destinationId, incarnationId: endpoint.incarnationId, epoch: endpoint.epoch } : null,
      connected, error,
      ...(this.localRecovery ? { localRecovery: this.localRecovery.getState() } : {}),
    })
  }

  private fail(error: unknown): void {
    if (this.clientRequestId === null) {
      for (const waiter of this.identityWaiters) waiter.reject(error)
    }
    this.presenceConfirmedAt = null
    this.publish(this.ready, error instanceof Error ? error.message : 'Playback connection failed.')
  }

  private apply(value: unknown): ControlSnapshot {
    const snapshot = parsePlaybackSnapshot(value) as ControlSnapshot | null
    if (!snapshot) throw new Error('Invalid playback state received.')
    if (!this.current()) throw new Error('Playback account changed.')
    if (this.snapshot && snapshot.revision < this.snapshot.revision) return snapshot
    const retainedViewing = this.snapshot?.viewing
    if (retainedViewing?.cancelled && snapshot.viewing?.generation === retainedViewing.generation) {
      snapshot.viewing = { ...snapshot.viewing, cancelled: true }
    }
    this.snapshot = snapshot
    const published = { ...snapshot, commands: [] }
    delete published.endpoint
    delete published.requestResult
    delete published.transferResult
    delete published.recoveryResult
    this.client.setQueryData(PLAYBACK_SESSION_KEY, published)
    // The refusal describes the session, not a failed request: once the session has no unconfirmed
    // playback left, the alert would tell the viewer to recover a browser that holds nothing.
    const connection = this.client.getQueryData<PlaybackConnection>(PLAYBACK_CONNECTION_KEY)
    if (!hasUnconfirmedPlayback(snapshot)) {
      // Whatever released the session, the refused request was an answer to a hold that is gone.
      this.refused = null
      if (connection?.error === UNCONFIRMED_PLAYBACK_REFUSAL) this.publish(connection.connected, null)
    }
    this.runner.fence(snapshot.revision)
    // While the page registers again as itself its place moves to a new incarnation without a new
    // revision, so nothing is judged until the answer is bound; binding the answer judges it then.
    if (this.endpoint && !this.rebinding) this.letGoUnlessNamed(snapshot)
    this.refreshRequests()
    this.refreshTransfers()
    return snapshot
  }

  /**
   * The runner that the controls of this tab went to gives no sign of life. Whoever waits for its answer
   * hears that now, and the next request is not held up. An answer that comes later arrives with a snapshot.
   */
  private giveUpUnanswered(): void {
    for (const [requestId, request] of this.pendingRequests) {
      // One without a command may not have reached the server, which its next attempt settles.
      if (request.reading || request.commandId === null) continue
      this.pendingRequests.delete(requestId)
      this.rejectControlRequest(request, new Error(UNCONFIRMED_PLAYBACK_REFUSAL))
    }
  }

  /** What the listener wanted to hear is started here once the hold of the lost runner is overridden. */
  private rememberWish(intent: PlaybackIntent): void {
    // A seek in what plays asks for sound at another place, which the session may have by now.
    const wish: PlaybackIntent = intent.action === 'seek' && this.snapshot?.desiredState === 'playing' ? { action: 'play' } : intent
    if (wish.action !== 'play' && wish.action !== 'load' && wish.action !== 'pause' && wish.action !== 'stop') return
    // Only a Play or a choice of audio that wanted to play is worth starting after an override:
    // a queue restore wants paused, and a movie opens its view from its own Play button.
    const wantsPlaying = wish.action === 'play'
      || (wish.action === 'load' && wish.media.kind !== 'video' && wish.desiredState === 'playing')
    this.refused = wantsPlaying ? new RefusedRequest(wish, Date.now()) : null
  }

  /** Whether another device has playback and gives no sign of life. */
  private isRunnerLost(): boolean {
    return hasUnconfirmedPlayback(this.snapshot) && !this.incarnations.has(this.snapshot!.activeIncarnationId!)
  }

  /**
   * A session that no longer names this tab sends it nothing further. A transfer that failed or
   * expired leaves its target a preparation nobody will start or stop, and a session that was
   * taken over elsewhere leaves a tab that still plays: the tab lets go of the one and silences
   * the other.
   */
  private letGoUnlessNamed(snapshot: PlaybackSnapshotResource): void {
    if (this.names(snapshot)) return
    this.runner.dropPreparation().catch(error => this.fail(error))
    this.runner.silenceLostPlayback().catch(error => this.fail(error))
  }

  /** Whether the session names this page: as its runner, or as a participant of its open transfer. */
  private names(snapshot: PlaybackSnapshotResource): boolean {
    return [snapshot.activeIncarnationId, snapshot.transfer?.sourceIncarnationId, snapshot.transfer?.targetIncarnationId]
      .some(incarnation => incarnation != null && this.incarnations.has(incarnation))
  }

  private async withRequest<T>(operation: (signal: AbortSignal) => Promise<T>): Promise<T> {
    if (!this.current()) throw new Error('Playback account changed.')
    const request = new AbortController()
    this.httpRequests.add(request)
    const timeout = setTimeout(() => request.abort(new Error('Playback request timed out; its result is unconfirmed.')), REQUEST_TIMEOUT_MS)
    let onAbort = () => {}
    const aborted = new Promise<never>((_, reject) => {
      onAbort = () => reject(request.signal.reason instanceof Error ? request.signal.reason : new Error('Playback request aborted.'))
      request.signal.addEventListener('abort', onAbort, { once: true })
    })
    try { return await Promise.race([operation(request.signal), aborted]) }
    finally {
      clearTimeout(timeout)
      request.signal.removeEventListener('abort', onAbort)
      this.httpRequests.delete(request)
    }
  }

  private abortRequests(): void {
    for (const request of this.httpRequests) request.abort(new Error('Playback connection or account changed.'))
  }

  private async post(path: string, body: object, endpoint?: PlaybackEndpointResource): Promise<ControlSnapshot> {
    const startedAt = playbackClock.elapsed()
    const response = await this.withRequest(signal => AXIOS_INSTANCE.post(path, body, {
      signal,
      ...(endpoint?.capability ? { headers: { 'X-Baander-Playback-Endpoint': endpoint.capability } } : {}),
    }))
    if (this.current()) observePlaybackDate(response.headers?.date, startedAt, response.config?.baseURL)
    return this.apply(response.data?.data ?? response.data)
  }

  private message(message: unknown): void {
    if (!this.current() || typeof message !== 'object' || message === null || !('type' in message)) return
    if (message.type === 'session.error') {
      this.registrationPending = false
      this.rebinding = false
      this.fail(new Error('message' in message && typeof message.message === 'string' ? message.message : 'Playback request failed.'))
      this.registerAgainWhileBound()
      return
    }
    if (message.type !== 'session.snapshot' || !('data' in message)) return
    try {
      const snapshot = this.apply(message.data)
      // A registration answer binds the page whatever its revision: a control this page sent
      // meanwhile may already have shown it a later one.
      if (snapshot.endpoint?.capability && this.transport.isConnected()) {
        this.acceptEndpoint(snapshot).catch(error => {
          this.registrationPending = false
          this.fail(error)
          this.registerAgainWhileBound()
        })
        return
      }
      if (this.snapshot && snapshot.revision < this.snapshot.revision) return
      this.dispatchCommands(snapshot)
    } catch (error) { this.fail(error) }
  }

  private dispatchCommands(snapshot: PlaybackSnapshotResource): void {
    if (!this.current() || !this.ready || !this.snapshot || snapshot.revision < this.snapshot.revision) return
    for (const command of snapshot.commands) {
      this.runner.accept(command, snapshot.revision).catch(error => this.fail(error))
    }
  }

  private disconnect(): void {
    this.clientRequestId = null
    this.presenceConfirmedAt = null
    this.registrationStartedAt = null
    this.clearRegistrationTimers()
    this.socketRegistered = false
    this.rebinding = false
    this.refused = null
    this.closeReport.lose()
    const holdsMedia = this.runner.holds(this.snapshot?.media)
    const cursor = this.snapshot ? this.cursor(this.snapshot) : 0
    const fenced = this.runner.fenceLocalExecution()
    this.localRecovery?.noteFence(fenced)
    this.abortRequests()
    this.ready = false
    this.registrationPending = false
    this.connection++
    const endpoint = this.endpoint
    const snapshot = this.snapshot
    this.endpoint = null
    this.publish(false, 'Playback connection lost. Remote playback may still be active.')
    const previous = this.recovery
    const stopping = this.runner.disconnect().catch(error => { this.fail(error); return null })
    const closing = Promise.all([previous, stopping]).then(([, observation]) => {
      if (endpoint && snapshot) {
        const position = (holdsMedia ? observation?.position : undefined) ?? cursor
        this.closed = { endpoint, checkpoint: this.checkpointAt(snapshot, position) }
      }
      return this.closed
    })
    retirement = { owner: this.ownership, closing }
    this.recovery = closing.then(() => {})
  }

  private clearRegistrationTimers(): void {
    clearTimeout(this.registrationRetry)
    clearTimeout(this.registrationDeadline)
    this.registrationRetry = undefined
    this.registrationDeadline = undefined
  }

  /** Whether any player of this page is audible, whoever started it. */
  private playing(): boolean {
    return getPlaybackAdapters().some(adapter => adapter.observe().observedState === 'playing')
  }

  private opened(): void {
    if (!this.current()) return
    // The socket this one replaced will never answer a registration that was sent on it.
    this.registrationPending = false
    this.socketRegistered = false
    this.clearRegistrationTimers()
    // An endpoint that is still bound means the socket was replaced without a close, and the page
    // keeps playing. The server reaches a page only through a socket that carries its
    // registration, so a page that stays without one for a command's lifetime cannot be
    // commanded any more: it then stops as it does after a close.
    if (this.endpoint) this.registrationDeadline = setTimeout(() => this.registrationOverdue(), COMMAND_LIFETIME_MS)
    this.register()
  }

  /**
   * The socket went without a close, and the attempt to replace it failed. No open follows that
   * would start the registration's deadline, so the deadline starts here.
   */
  private unreplaced(): void {
    if (!this.endpoint || this.transport.isConnected()) return
    this.socketRegistered = false
    this.registrationDeadline ??= setTimeout(() => this.registrationOverdue(), COMMAND_LIFETIME_MS)
  }

  private register(): void {
    this.reconnect().catch(error => {
      this.fail(error)
      this.registerAgainWhileBound()
    })
  }

  /**
   * A page that plays through a replaced socket has nobody to press Retry for it: a registration
   * that failed, was refused or stayed unanswered is sent again for as long as the socket is open.
   */
  private registerAgainWhileBound(delay = REGISTRATION_RETRY_MS): void {
    const due = () => this.current() && this.endpoint !== null && !this.socketRegistered && !this.suspended && this.transport.isConnected()
    if (!due()) return
    clearTimeout(this.registrationRetry)
    this.registrationRetry = setTimeout(() => {
      this.registrationRetry = undefined
      if (!due()) return
      this.registrationPending = false
      this.register()
    }, delay)
  }

  private registrationOverdue(): void {
    this.registrationDeadline = undefined
    if (!this.current() || this.socketRegistered || !this.endpoint) return
    this.disconnect()
    if (this.transport.isConnected()) this.register()
  }

  private async reconnect(): Promise<void> {
    if (this.registrationPending || this.suspended) return
    this.registrationPending = true
    this.registrationStartedAt = Date.now()
    const connection = ++this.connection
    try {
      await this.sendRegistration(connection)
    } catch (error) {
      // A later attempt or a disconnect took over: this failure describes nothing that is current.
      if (connection !== this.connection) return
      this.registrationPending = false
      throw error
    }
  }

  private async sendRegistration(connection: number): Promise<void> {
    const current = () => this.current() && connection === this.connection && this.transport.isConnected()
    // An endpoint that is still bound means the socket was replaced without a close. The page
    // never stopped and still answers for its own players, so it fences nothing, recovers nothing
    // of its own and registers again as the same page; the server then keeps its place.
    const bound = this.endpoint !== null
    await this.recovery
    if (!bound && retirement && this.ownership.principal !== null && retirement.owner.principal === this.ownership.principal) this.closed = await retirement.closing
    if (!current()) return
    const closed = bound ? null : this.closed
    if (closed) this.returning = true
    // A player that survived the stop still speaks for itself: reporting its incarnation closed,
    // or recovering its record, would tell the server that a playing page had stopped.
    const silent = closed === null || !this.playing()
    if (closed) {
      this.closed = null
      retirement = null
      if (silent) await this.reportClosed(closed)
      if (!current()) return
    }
    if (this.localRecovery) {
      const initializing = this.localRecovery.initialize(record => this.recoverLocal(record), bound || !silent ? 'keep' : 'recover')
      this.publishRecovery(bound)
      await initializing
      if (!current()) return
      this.publishRecovery(bound)
    }
    this.clientRequestId = this.localRecovery?.tabId ?? this.endpointId
    for (const waiter of this.identityWaiters) waiter.resolve(this.clientRequestId)
    const startedAt = playbackClock.elapsed()
    const response = await this.withRequest(signal => AXIOS_INSTANCE.post(
      '/api/devices',
      { deviceId: getDeviceId(), name: getDeviceName() },
      { signal }
    ))
    if (!current()) return
    observePlaybackDate(response.headers?.date, startedAt, response.config?.baseURL)
    const adapters = MEDIA_KINDS.map(kind => getPlaybackAdapter(kind)).filter(adapter => adapter !== undefined)
    const capabilities: string[] = adapters.map(adapter => adapter.kind)
    if (adapters.length > 0 && adapters.every(adapter => adapter.supportsVolume)) capabilities.push('volume')
    if (adapters.some(adapter => adapter.kind === 'video' && adapter.supportsSubtitles)) capabilities.push('subtitle-rendering')
    this.localQualified = !!this.localRecovery?.isEligible() && adapters.length > 0 && adapters.every(adapter => adapter.localRecovery?.eligible)
    this.rebinding = bound
    this.transport.send({ type: 'session.endpoint', deviceId: getDeviceId(), endpointId: this.localRecovery?.tabId ?? this.endpointId, capabilities,
      pageId: playbackPageId,
      ...(this.localRecovery ? { tabId: this.localRecovery.tabId, localRecoveryEligible: this.localQualified } : {}),
    })
    if (bound) this.registerAgainWhileBound(REQUEST_TIMEOUT_MS)
  }

  /** Shows the recovery progress without calling a page that never disconnected disconnected. */
  private publishRecovery(bound: boolean): void {
    if (!bound) this.publish(false, null)
    else this.publish(this.ready, this.client.getQueryData<PlaybackConnection>(PLAYBACK_CONNECTION_KEY)?.error ?? null)
  }

  /**
   * Tells the server that an incarnation of this page has gone and its players are silent, so the
   * session is released from it at once. The registration that follows does not depend on the
   * answer: a page that registers again keeps its place, and a runner that holds no player then
   * reports itself stopped.
   */
  private async reportClosed(closed: ClosedIncarnation): Promise<void> {
    try {
      await this.post(CLOSE_REPORT_PATH, { incarnationId: closed.endpoint.incarnationId, checkpoint: closed.checkpoint }, closed.endpoint)
    } catch (error) {
      console.warn('[PlaybackSession] The close report for the previous registration was not accepted:', this.refusal(error, 'The request failed.').message)
    }
  }

  /** What this page's player does with the snapshot's media. The rate of other media says nothing about them. */
  private observationOf({ rate, ...held }: PlaybackObservation, snapshot: PlaybackSnapshotResource): PlaybackObservation {
    const holdsMedia = this.runner.holds(snapshot.media)

    return { ...held, position: this.cursor(snapshot), ...(holdsMedia && rate !== undefined ? { rate } : {}) }
  }

  /** Where this page's player stands in the snapshot's media, or the snapshot's cursor while it holds none of it. */
  private cursor(snapshot: PlaybackSnapshotResource): number {
    return (this.runner.holds(snapshot.media) ? this.runner.observe()?.position : undefined) ?? snapshot.position
  }

  private checkpointAt(snapshot: Pick<PlaybackSnapshotResource, 'revision' | 'media' | 'currentTrackIndex'>, position: number): PlaybackRecoveryCheckpoint {
    return { revision: snapshot.revision, media: snapshot.media, currentTrackIndex: snapshot.currentTrackIndex, position }
  }

  private async recoverLocal(record: PlaybackRecoveryRecord): Promise<void> {
    const snapshot = await this.post('/api/session/recover-local', { incarnationId: record.incarnationId, tabId: record.tabId,
      recoveryCredential: record.recoveryCredential, checkpoint: record.checkpoint })
    const result = snapshot.recoveryResult
    if (result?.incarnationId !== record.incarnationId || result.outcome !== 'recovered') throw new Error('The server did not confirm local playback recovery.')
  }

  private async acceptEndpoint(snapshot: PlaybackSnapshotResource): Promise<void> {
    const generation = this.connection
    const endpoint = snapshot.endpoint as RecoveryEndpoint
    if (!endpoint?.capability) return
    if (this.localRecovery) await this.localRecovery.registered(endpoint, this.checkpointAt(snapshot, snapshot.position), this.localQualified)
    if (!this.current() || this.suspended || generation !== this.connection) return
    // A page that registered again through a replaced socket was never fenced. Rearming its
    // adapters would cancel what they are executing, so only a fenced page is rearmed.
    const fenced = this.endpoint === null || this.executionBlocked
    const returning = this.returning
    this.returning = false
    this.registrationPending = false
    this.clearRegistrationTimers()
    this.socketRegistered = true
    this.rebinding = false
    if (this.endpoint?.incarnationId !== endpoint.incarnationId) this.refused = null
    this.endpoint = endpoint
    this.incarnations.add(endpoint.incarnationId)
    this.runner.bind(endpoint)
    // The answer is the first session this incarnation is shown. A page that kept playing through
    // a replaced socket, and was taken over while it could not be reached, learns here that the
    // server kept no place for it, as any other snapshot would tell it.
    if (this.snapshot) this.letGoUnlessNamed(this.snapshot)
    this.executionBlocked = false
    if (fenced) for (const adapter of getPlaybackAdapters()) adapter.localRecovery?.rearmAfterRegistration()
    this.ready = true
    this.presenceConfirmedAt = this.registrationStartedAt
    this.publish(true, null)
    this.closeReport.prepare()
    this.refreshRequests(true)
    this.refreshTransfers(true)
    this.dispatchCommands(snapshot)
    // A command for the new incarnation may have been relayed while the answer was being bound.
    if (this.snapshot && this.snapshot !== snapshot) this.dispatchCommands(this.snapshot)
    for (const ready of this.registrationReady) ready()
    // The session may still name this page as its runner although the page stopped its players
    // when it disconnected: its close report was lost, and the registration kept its place. It
    // says so at once instead of leaving the session to show playback that is not there.
    if (returning && this.snapshot?.activeIncarnationId === endpoint.incarnationId && this.runner.observe() === null) {
      this.observe().catch(error => this.fail(error))
    }
  }

  private async ensureLocalEndpoint(): Promise<PlaybackEndpointResource> {
    if (!this.current() || !this.ready || !this.endpoint) throw new Error('Playback connection is unavailable.')
    // Without a socket the page never receives the commands that would start its player.
    if (!this.socketRegistered && !this.transport.isConnected()) throw new Error('Playback connection is unavailable.')
    const available = () => this.snapshot?.destinations.some(destination =>
      destination.incarnationId === this.endpoint?.incarnationId && destination.available)
    const presenceAge = this.presenceConfirmedAt === null ? null : Date.now() - this.presenceConfirmedAt
    if (this.snapshot?.activeIncarnationId === this.endpoint.incarnationId && available()
      && presenceAge !== null && presenceAge >= 0 && presenceAge < PRESENCE_INTERVAL_MS) return this.endpoint
    performance.mark('baander:ensure-local-observe', { detail: { available: available(), presenceAge, active: this.snapshot?.activeIncarnationId ?? null, destinations: this.snapshot?.destinations.map(destination => `${destination.incarnationId}:${destination.available}`) ?? null } })
    await this.observe()
    const observedAvailable = available()
    performance.mark('baander:ensure-local-observed', { detail: { available: observedAvailable, current: this.current(), ready: this.ready, endpoint: this.endpoint?.incarnationId ?? null } })
    if (!this.current() || !this.ready || !this.endpoint) throw new Error('Playback connection is unavailable.')
    if (observedAvailable) return this.endpoint

    this.disconnect()
    try {
      await this.untilRegistered(this.reconnect())
    } catch (error) {
      // The registration was sent and stayed unanswered: a later retry may send another.
      this.registrationPending = false
      throw error
    }
    if (!this.current() || !this.ready || !this.endpoint || !available()) throw new Error('Local playback registration is unavailable. Retry the playback connection.')
    return this.endpoint
  }

  /**
   * Waits until a registration answer is bound, for at most the request timeout. A disconnect or
   * an account change ends the wait, and so does the failure of `sending`, a registration the
   * caller sends itself.
   */
  private async untilRegistered(sending?: Promise<void>): Promise<void> {
    let finish: (() => void) | undefined
    const answered = this.withRequest(() => new Promise<void>(resolve => {
      finish = resolve
      this.registrationReady.add(resolve)
    }))
    try {
      await Promise.all([sending, answered])
    } finally {
      if (finish) {
        this.registrationReady.delete(finish)
        finish()
      }
    }
  }

  private async checkpointCommand(command: PlaybackCommandResource, signal: AbortSignal): Promise<void> {
    if (this.abandonedPreparation(command)) throw new PlaybackPreparationAbandoned('The playback was given up before it started.')
    if (command.type === 'stop' || command.type === 'quiesce') return
    if (this.executionBlocked) throw new Error('Local playback requires a fresh registration after recovery storage failed.')
    if (!this.localQualified || !this.localRecovery) return
    try {
      await this.localRecovery.checkpoint({ revision: command.revision, media: command.payload.media,
        currentTrackIndex: command.payload.currentTrackIndex, position: command.payload.position })
      signal.throwIfAborted()
    } catch (error) {
      if (signal.aborted || !this.current()) throw error
      this.executionBlocked = true
      this.localRecovery.noteFence(this.runner.fenceLocalExecution())
      this.fail(error)
      throw error
    }
  }

  /**
   * Resolves once this page's registration is answered, so the caller reads the session that
   * answer brought: the registration it has pending, or, without a socket, the one that follows
   * the reconnection, which starts at once. It resolves at once for a registered page, and for a
   * page whose registration was refused, where nothing is pending. A wait that ends unanswered
   * (the request timeout, a disconnect or an account change) is refused as an intent waiting
   * for the same answer would be, so a caller that sends an intent next does not wait twice.
   */
  async untilRegistrationAnswered(): Promise<void> {
    if (!this.current() || this.ready) return
    const socketless = !this.transport.isConnected()
    if (!socketless && !this.registrationPending) return
    const answered = this.untilRegistered()
    if (socketless) this.transport.reconnect()
    await answered.catch(() => {
      // The wait timed out, or the connection or account changed: the check below refuses.
    })
    if (!this.current() || !this.ready) throw new Error('Playback connection is unavailable.')
  }

  async pauseForRadio(): Promise<void> {
    if (!this.snapshot) throw new Error('Playback state is unavailable.')
    if (this.snapshot.transfer) throw new Error('Wait for playback transfer or recovery before starting radio.')
    if (!this.snapshot.media || (this.snapshot.desiredState === 'stopped' && this.snapshot.observedState === 'stopped')) return
    await this.request({ action: 'pause' })
  }

  async retry(): Promise<void> {
    if (!this.current()) throw new Error('Playback account changed.')
    if (this.ready && !this.executionBlocked) {
      this.refreshRequests(true)
      this.refreshTransfers(true)
      // A page that kept playing through a replaced socket is ready and still has to register on it.
      if (this.socketRegistered || this.registrationPending || !this.transport.isConnected()) return
      clearTimeout(this.registrationRetry)
      this.registrationRetry = undefined
      try { await this.reconnect() }
      catch (error) { this.fail(error); this.registerAgainWhileBound(); throw error }
      return
    }
    if (this.executionBlocked) this.disconnect()
    if (this.registrationPending) throw new Error('Playback registration is still pending.')
    this.publish(false, null)
    try {
      if (this.transport.isConnected()) await this.reconnect()
      else this.transport.reconnect()
    } catch (error) { this.fail(error); throw error }
  }

  private async acknowledge(ack: PlaybackAcknowledgement): Promise<void> {
    const endpoint = this.endpoint
    if (!endpoint || !this.ready) return
    try {
      await this.post('/api/session/ack', ack, endpoint)
    } catch (error) {
      // The page registered again while this answer was on its way, so the answer named an
      // incarnation that has been succeeded. The command comes again for the new one.
      if (this.endpoint !== endpoint) return
      throw error
    }
    if (ack.outcome === 'rejected') this.fail(ack.rejectionReason
      ? new MediaCompatibilityError(ack.rejectionReason)
      : new Error('Playback could not start or apply the control. Try again on the destination; it may require a user gesture.'))
    else await this.observe()
  }

  private async observe(): Promise<void> {
    const generation = this.connection
    const endpoint = this.endpoint
    const snapshot = this.snapshot
    if (!this.current() || !this.ready || !endpoint || !snapshot) return
    const observation = this.observed(endpoint, snapshot)
    if (this.localQualified && this.localRecovery) {
      try { await this.localRecovery.checkpoint(this.checkpointAt(snapshot, observation.position)) }
      catch (error) {
        if (generation !== this.connection || !this.current()) return
        this.executionBlocked = true; this.localRecovery.noteFence(this.runner.fenceLocalExecution()); throw error
      }
    }
    // The relay repeats a snapshot of the same revision each second while a command is open, and transfer
    // activation can name another runner under the same one.
    const isSuperseded = snapshot.revision !== this.snapshot?.revision || snapshot.activeIncarnationId !== this.snapshot.activeIncarnationId
    if (generation !== this.connection || endpoint !== this.endpoint || isSuperseded || !this.ready || !this.current()) return
    await this.report(endpoint, snapshot, observation)
  }

  /**
   * One report while a command runs. The command has written its place for a recovery itself, so nothing
   * delays this one. Returns whether the server heard it.
   */
  private async giveSignOfLife(): Promise<boolean> {
    const { endpoint, snapshot } = this
    if (!this.current() || !this.ready || !endpoint || !snapshot) return false
    await this.report(endpoint, snapshot, this.observed(endpoint, snapshot))
    return true
  }

  private observed(endpoint: PlaybackEndpointResource, snapshot: PlaybackSnapshotResource): PlaybackObservation {
    // A runner that holds no player and hears none plays nothing: it disconnected, stopped, and
    // was kept as the runner when it registered again. Saying so releases the session from it.
    const held = this.runner.observe()
    const silentRunner = held === null && snapshot.activeIncarnationId === endpoint.incarnationId && !this.playing()
    return held ? this.observationOf(held, snapshot) : { observedState: silentRunner ? 'stopped' : 'unknown', position: snapshot.position }
  }

  private async report(endpoint: PlaybackEndpointResource, snapshot: PlaybackSnapshotResource, observation: PlaybackObservation): Promise<void> {
    const generation = this.connection
    const startedAt = Date.now()
    try {
      await this.post('/api/session/observe', { incarnationId: endpoint.incarnationId, expectedRevision: snapshot.revision, ...observation }, endpoint)
      if (generation === this.connection && endpoint === this.endpoint && this.ready && this.current()) {
        this.presenceConfirmedAt = startedAt
        // The proof inside a prepared close report ages; each presence report replaces it.
        this.closeReport.prepare()
      }
    } catch (error) {
      this.presenceConfirmedAt = null
      throw error
    }
  }

  request(intent: PlaybackIntent): Promise<void> {
    // An abort signal cannot be cloned: the copy carries the caller's own.
    const captured: PlaybackIntent = intent.action === 'load' && intent.abandon
      ? { ...structuredClone({ ...intent, abandon: undefined }), abandon: intent.abandon }
      : structuredClone(intent)
    performance.mark('baander:intent-request', { detail: { action: captured.action, ready: this.ready, endpoint: this.endpoint?.incarnationId ?? null, active: this.snapshot?.activeIncarnationId ?? null, pending: this.pendingRequests.size } })
    if (captured.action === 'cancel-episode-advance') return this.executeIntent(captured)
    // Scrubbing and held volume keys commit several values while an earlier intent is still
    // executing; only the last one matters, so consecutive queued seeks collapse into one, and so
    // do changes of the volume or the rate. None jumps ahead of another queued intent: a later intent of another
    // kind closes the window.
    if (this.queuedStep?.intent.action === captured.action) {
      Object.assign(this.queuedStep.intent, captured)
      return this.queuedStep.result
    }
    const queued = captured.action === 'seek' || captured.action === 'volume' || captured.action === 'rate' ? { intent: captured, result: Promise.resolve() } : null
    const result = this.intentTail.then(() => {
      if (queued && this.queuedStep === queued) this.queuedStep = null
      return this.executeIntent(captured)
    })
    if (queued) queued.result = result
    this.queuedStep = queued
    this.intentTail = result.catch(() => {})
    return result
  }

  private async executeIntent(intent: PlaybackIntent): Promise<void> {
    performance.mark('baander:intent-execute', { detail: { action: intent.action, current: this.current(), ready: this.ready, snapshot: !!this.snapshot, endpoint: this.endpoint?.incarnationId ?? null, active: this.snapshot?.activeIncarnationId ?? null, pending: this.pendingRequests.size, transfer: !!this.snapshot?.transfer } })
    // A page that has just loaded, or whose socket closed, has no endpoint to send under until its
    // registration is answered. An intent issued meanwhile waits for that answer instead of
    // failing, and is then sent under the endpoint the answer bound.
    if (this.current() && !this.ready && this.registrationPending) {
      await this.untilRegistered().catch(() => {
        // The wait timed out, or the connection or account changed: the check below refuses the intent.
      })
    }
    if (!this.current() || !this.ready || !this.snapshot || !this.endpoint) throw new Error('Playback connection is unavailable.')
    if (intent.action === 'volume' && !this.snapshot.activeIncarnationId) {
      // Nothing plays anywhere, so the server refuses the command; the change is for this tab's next playback.
      getPlaybackAdapter('song')?.setVolume?.(intent.volume)
      return
    }
    try {
      if (intent.action === 'subtitle') {
        const { expected, ...selection } = intent
        const media = this.snapshot.media
        if (this.snapshot.transfer || media?.kind !== 'video' ||
          media.publicId !== expected.videoId || selection.media.publicId !== expected.videoId ||
          (media.viewing?.titleKind ?? null) !== (expected.viewing?.titleKind ?? null) ||
          (media.viewing?.titleId ?? null) !== (expected.viewing?.titleId ?? null) ||
          this.snapshot.activeIncarnationId !== expected.incarnationId ||
          this.snapshot.activeDestinationId !== expected.destinationId) {
          throw new Error('The video subtitle target has changed.')
        }
        intent = selection as typeof intent
      }
      if (intent.action === 'seek-intro') {
        const expected = intent.expected
        const media = this.snapshot.media
        // A press during a start names no destination; it holds for the one the start brought.
        const duringStart = expected.destinationId === null && expected.incarnationId === null
        if (
          this.snapshot.transfer ||
          !this.snapshot.activeDestinationId ||
          !this.snapshot.activeIncarnationId ||
          media?.kind !== 'video' ||
          media.publicId !== expected.videoId ||
          (media.viewing?.titleKind ?? null) !== (expected.viewing?.titleKind ?? null) ||
          (media.viewing?.titleId ?? null) !== (expected.viewing?.titleId ?? null) ||
          !duringStart && (this.snapshot.activeDestinationId !== expected.destinationId ||
            this.snapshot.activeIncarnationId !== expected.incarnationId)
        ) {
          performance.mark('baander:intent-refused', { detail: { action: intent.action, reason: 'intro source or destination changed' } })
          throw new PlaybackIntentRefused('The intro source or destination has changed.')
        }
        intent = { action: 'seek', position: intent.position }
      }
      if (intent.action === 'pause-video-at-end') {
        if (!matchesVideoEndPause(this.snapshot, this.endpoint.incarnationId, intent)) return
        intent = { action: 'pause' }
      }
      if (intent.action === 'stop-local-video') {
        // A local video close only stops a session this endpoint actively plays. Another
        // runner, another video or a live handoff owns stopping, so the close resolves
        // without a control and records why. A transfer whose destination never proved it
        // stopped keeps the session fenced for every tab, and the server refuses every
        // control until it settles; silencing this tab's own video can start nothing, so
        // the view still closes.
        if (this.endpoint.incarnationId !== intent.incarnationId || this.snapshot.activeIncarnationId !== intent.incarnationId
          || this.snapshot.media?.kind !== 'video' || this.snapshot.media.publicId !== intent.videoId) {
          performance.mark('baander:intent-refused', { detail: { action: intent.action, reason: 'not the active local video' } })
          return
        }
        if (this.snapshot.transfer) {
          const uncertain = this.snapshot.transfer.state === 'uncertain'
          performance.mark('baander:intent-refused', { detail: { action: intent.action, reason: uncertain ? 'destination uncertain' : 'transfer in progress' } })
          if (uncertain) await this.runner.silence().catch(error => this.fail(error))
          return
        }
        intent = { action: 'stop' }
      }
      if (intent.action === 'cancel-episode-advance') {
        await this.cancelEpisodeAdvance(intent)
        return
      }
      if (this.pendingRequests.size > 0 && intent.action !== 'stop') throw new Error('A previous playback result is unconfirmed. Retry its result before sending another control.')
      if (intent.action === 'advance-episode') {
        await this.advanceEpisode(intent)
        return
      }
      if (intent.action === 'play' && intent.song) intent = this.playSong(intent.song)
      if (intent.action === 'next' || intent.action === 'previous') intent = this.navigate(intent)
      if (intent.action === 'queue' && 'operation' in intent && intent.operation.type === 'restore') intent = this.restoreQueue(intent.operation)
      let rowVideoLoad = false
      let abandon: AbortSignal | undefined
      let chosenCopy: number | undefined
      if (intent.action === 'load') {
        const { preferLocalWhenStopped, abandon: abandonLoad, occurrence, ...load } = intent
        rowVideoLoad = load.media.kind === 'video' && preferLocalWhenStopped === true
        abandon = abandonLoad
        chosenCopy = occurrence
        intent = load
      }
      if (rowVideoLoad && isStoppedRemoteForVideoResume(this.snapshot, this.endpoint.incarnationId) &&
        !(await this.prepareVideoResumeDestination(this.snapshot.activeIncarnationId))) {
        throw new Error('The playback destination changed before the video could resume.')
      }
      if ((intent.action === 'load' || intent.action === 'play')
        && (!this.snapshot.activeIncarnationId || this.snapshot.activeIncarnationId === this.endpoint.incarnationId)) {
        await this.ensureLocalEndpoint()
      }
      if ((intent.action === 'load' || intent.action === 'play') && hasUnconfirmedPlayback(this.snapshot)) {
        throw new Error(UNCONFIRMED_PLAYBACK_REFUSAL)
      }
      if (intent.action === 'load' && intent.media.kind === 'spoken' && this.isActiveDeviceWithout('spoken')) {
        const { media, position, rate, desiredState } = intent
        await this.performTransfer((await this.ensureLocalEndpoint()).incarnationId, abandon, { media, position, rate, desiredState })
        this.refused = null
        return
      }
      if (intent.action === 'queue' && 'operation' in intent) {
        intent = this.editQueue(intent.operation)
        // What stands beside the queue goes on without it.
        if (intent.action === 'queue' && 'queue' in intent && intent.queue.length === 0 && !isBesideQueue(this.snapshot.media)) await this.executeIntent({ action: 'stop' })
      }
      if (intent.action === 'load' && intent.media.kind === 'song' && intent.queue === undefined) {
        const queue = [...this.snapshot.queue]
        let index = chosenCopy === undefined ? -1 : indexOfCopy(queue, intent.media.publicId, chosenCopy)
        if (index < 0) index = queue[this.snapshot.currentTrackIndex] === intent.media.publicId ? this.snapshot.currentTrackIndex : queue.indexOf(intent.media.publicId)
        if (index < 0) { index = queue.length; queue.push(intent.media.publicId) }
        intent = { ...intent, queue, currentTrackIndex: index }
      }
      const payload = { requestId: crypto.randomUUID(), expectedRevision: this.snapshot.revision, ...intent }
      await this.sendControl(payload, '/api/session/control', rowVideoLoad)
      if ((intent.action === 'load' || intent.action === 'play') && !this.snapshot.activeIncarnationId && !this.snapshot.transfer) {
        if (abandon?.aborted) throw new PlaybackPreparationAbandoned('The playback was given up before it started.')
        await this.performTransfer(this.endpoint.incarnationId, abandon)
      }
      // A request of this tab went through: an earlier refusal no longer says what the listener wants.
      this.refused = null
      performance.mark('baander:intent-done', { detail: { action: intent.action, active: this.snapshot?.activeIncarnationId ?? null } })
    } catch (error) {
      performance.mark('baander:intent-error', { detail: { action: intent.action, message: error instanceof Error ? error.message : String(error) } })
      if (!(error instanceof EpisodeAdvanceSuperseded || error instanceof PlaybackPreparationAbandoned || error instanceof PlaybackIntentRefused)) this.fail(error)
      if (error instanceof Error && error.message === UNCONFIRMED_PLAYBACK_REFUSAL) this.rememberWish(intent)
      throw error
    }
  }

  private async cancelEpisodeAdvance(intent: EpisodeCancellationIntent): Promise<void> {
    const snapshot = this.snapshot
    if (!snapshot || snapshot.viewing?.generation !== intent.sourceGeneration || snapshot.viewing.cancelled) return
    const response = await this.postControl('/api/session/advance', {
      action: 'cancel',
      requestId: intent.requestId,
      expectedRevision: snapshot.revision,
      sourceGeneration: intent.sourceGeneration
    })
    if (!response.viewing || (response.viewing.generation === intent.sourceGeneration && !response.viewing.cancelled)) {
      throw new Error('Episode autoplay cancellation could not be confirmed.')
    }
    this.publish(this.ready, null)
  }

  private async advanceEpisode(intent: EpisodeAdvanceIntent): Promise<void> {
    if (!intent.naturalEnd && matchesEpisodeAdvance(this.snapshot, this.endpoint?.incarnationId, intent)) {
      // A credit boundary can fall between two scheduled playback observations.
      await this.observe()
    }
    if (!this.snapshot || !matchesEpisodeAdvance(this.snapshot, this.endpoint?.incarnationId, intent)) {
      throw new EpisodeAdvanceSuperseded('The episode advance was superseded.')
    }

    await this.sendControl({
      action: 'advance',
      requestId: intent.requestId,
      expectedRevision: this.snapshot.revision,
      sourceGeneration: intent.sourceGeneration,
      targetEpisodeId: intent.targetEpisodeId,
      targetVideoId: intent.targetVideoId,
      naturalEnd: intent.naturalEnd
    }, '/api/session/advance')
  }

  private async prepareVideoResumeDestination(previousIncarnationId: string | null): Promise<boolean> {
    const eligible = () => {
      const current = this.snapshot
      const local = this.endpoint?.incarnationId
      return Boolean(this.current() && this.ready && current && local && !current.transfer && !hasUnconfirmedPlayback(current) &&
        (current.activeIncarnationId === null || current.activeIncarnationId === local ||
          (current.activeIncarnationId === previousIncarnationId && isStoppedRemoteForVideoResume(current, local))))
    }
    if (!eligible()) return false
    const endpoint = await this.ensureLocalEndpoint()
    if (!eligible()) return false
    const active = this.snapshot!.activeIncarnationId
    if (active !== null && active !== endpoint.incarnationId) await this.performTransfer(endpoint.incarnationId)
    return eligible() && (this.snapshot!.activeIncarnationId === null || this.snapshot!.activeIncarnationId === endpoint.incarnationId)
  }

  private async postVideoResume(request: PendingRequest): Promise<ControlSnapshot> {
    const previousIncarnationId = this.snapshot?.activeIncarnationId ?? null
    try {
      return await this.postControl(request.path, request.payload)
    } catch (error) {
      if (!isStaleControl(error)) throw error
      // The server checks for a recorded request before refusing a stale revision. A timeout
      // supplies no such proof and remains subject to ordinary request reconciliation.
      try {
        const response = await this.withRequest(signal => AXIOS_INSTANCE.get('/api/session/snapshot', { signal }))
        this.dispatchCommands(this.apply(response.data?.data ?? response.data))
        if (!this.snapshot || this.snapshot.revision <= request.lastRevision ||
          !(await this.prepareVideoResumeDestination(previousIncarnationId)) || !this.snapshot) throw error
        request.payload = { ...request.payload, expectedRevision: this.snapshot.revision }
      } catch (failure) {
        this.pendingRequests.delete(String(request.payload.requestId))
        throw failure
      }
      return this.postControl(request.path, request.payload)
    }
  }

  private async postControl(path: ControlPath, payload: Record<string, unknown>): Promise<ControlSnapshot> {
    const endpoint = this.endpoint
    const response = await this.post(path, {
      ...payload,
      ...(endpoint ? { incarnationId: endpoint.incarnationId } : {}),
    }, endpoint ?? undefined)
    this.dispatchCommands(response)
    return response
  }

  private sendControl(payload: Record<string, unknown>, path: ControlPath = '/api/session/control', rowVideoLoad = false): Promise<void> {
    return new Promise((resolve, reject) => {
      const request: PendingRequest = { path, payload, resolve, reject, lastRevision: this.snapshot!.revision, reading: true, commandId: null }
      this.pendingRequests.set(String(payload.requestId), request)
      const sending = rowVideoLoad ? this.postVideoResume(request) : this.postControl(path, payload)
      sending.then(response => {
        request.lastRevision = response.revision
        this.completeRequest(request, response.requestResult)
      }).catch(error => {
        const status = (error as { response?: { status?: number } }).response?.status
        if (status && status >= 400 && status < 500) this.pendingRequests.delete(String(payload.requestId))
        this.rejectControlRequest(request, error)
      }).finally(() => {
        request.reading = false
        this.refreshRequests()
      })
    })
  }

  /** The server explains playback refusals in the response body; prefer its reason over the transport status text. */
  private refusal(error: unknown, fallback: string): Error {
    if (error instanceof Error) {
      const reason = (error as { response?: { data?: { error?: { message?: unknown } } } }).response?.data?.error?.message
      if (typeof reason === 'string' && reason !== '') return new Error(reason)
      return error
    }
    return new Error(fallback)
  }

  private rejectControlRequest(request: PendingRequest, error: unknown): void {
    const isConflict = (error as { response?: { status?: number } } | null)?.response?.status === 409
    const refusal = isConflict && this.isRunnerLost()
      ? new Error(UNCONFIRMED_PLAYBACK_REFUSAL)
      : this.refusal(error, 'The playback result could not be confirmed.')
    request.reject(refusal)
    this.fail(refusal)
  }

  private completeRequest(request: PendingRequest, result: RequestResult | null | undefined): void {
    if (!result || result.requestId !== request.payload.requestId) {
      request.reject(new Error('The server did not return this playback request’s result.'))
      return
    }
    if (request.commandId && request.commandId !== result.commandId) {
      request.reject(new Error('The server changed the playback command identity.'))
      return
    }
    request.commandId = result.commandId
    if (result.outcome === null) return
    this.pendingRequests.delete(result.requestId)
    if (['retained', 'applied', 'playing', 'paused', 'stopped'].includes(result.outcome)) {
      request.resolve()
      this.publish(this.ready, null)
    } else {
      const error = result.outcome === 'rejected' && result.rejectionReason
        ? new MediaCompatibilityError(result.rejectionReason)
        : new Error(result.outcome === 'superseded' ? 'The playback request was superseded.'
          : result.outcome === 'never_effective' ? 'The destination did not answer the playback request. Nothing changed there; try again.'
            : 'The destination rejected the playback request.')
      request.reject(error)
      this.fail(error)
    }
  }

  private refreshRequests(force = false): void {
    if (!this.current() || !this.ready || !this.snapshot) return
    if (this.isRunnerLost()) this.giveUpUnanswered()
    for (const request of this.pendingRequests.values()) {
      if (request.reading || (!force && request.lastRevision >= this.snapshot.revision)) continue
      request.reading = true
      request.lastRevision = this.snapshot.revision
      this.postControl(request.path, request.payload).then(response => {
        this.completeRequest(request, response.requestResult)
      }).catch(error => {
        if (request.commandId === null && isStaleControl(error)) {
          this.pendingRequests.delete(String(request.payload.requestId))
        }
        this.rejectControlRequest(request, error)
      }).finally(() => {
        request.reading = false
        this.refreshRequests()
      })
    }
  }

  private restoreQueue({ tracks, currentTrackIndex, playback }: Extract<PlaybackQueueOperation, { type: 'restore' }>): PlaybackIntent {
    const { media, desiredState } = this.snapshot!
    const isOtherOpen = isBesideQueue(media) && desiredState !== 'stopped'
    if (!playback || isOtherOpen || playsOutsideSession() || partyPlaysHere()) {
      return { action: 'queue', queue: tracks, currentTrackIndex }
    }
    return { action: 'load', media: { kind: 'song', publicId: tracks[currentTrackIndex] }, queue: tracks, currentTrackIndex, ...playback }
  }

  /** Whether another device plays, and cannot play this kind of media. */
  private isActiveDeviceWithout(kind: PlaybackMediaKind): boolean {
    const { activeIncarnationId, destinations } = this.snapshot!
    const active = destinations.find(({ incarnationId }) => incarnationId !== null && incarnationId === activeIncarnationId)

    return active !== undefined && activeIncarnationId !== this.endpoint?.incarnationId && !active.capabilities.includes(kind)
  }

  /**
   * The music player shows the song beside a film, and beside a book that has a player of its own.
   * The session still names the last film when no device has it open any more, and a plain play would
   * start that one.
   */
  private playSong(song: { publicId: string; position: number }): PlaybackIntent {
    const { media, desiredState, activeIncarnationId, transfer } = this.snapshot!
    const isFilmOpen = media?.kind === 'video' && desiredState !== 'stopped' && (activeIncarnationId !== null || transfer !== null)
    if (media?.kind === 'song' || isFilmOpen) return { action: 'play' }
    return { action: 'load', media: { kind: 'song', publicId: song.publicId }, position: song.position, desiredState: 'playing' }
  }

  private editQueue(operation: PlaybackQueueOperation): PlaybackIntent {
    const snapshot = this.snapshot!
    const queue = [...snapshot.queue]
    if (operation.type === 'clear') return { action: 'queue', queue: [], currentTrackIndex: 0 }
    let current = snapshot.currentTrackIndex
    if (operation.type === 'append') queue.push(...operation.tracks.filter(id => !queue.includes(id)))
    if (operation.type === 'insert') {
      const previous = indexOfCopy(queue, operation.afterPublicId, operation.afterOccurrence)
      if (operation.afterPublicId !== null && previous < 0) throw new Error('The insertion point is no longer in the queue.')
      const at = operation.afterPublicId === null ? queue.length : previous + 1
      queue.splice(at, 0, ...operation.tracks)
      if (at <= current) current += operation.tracks.length
    }
    if (operation.type === 'remove' || operation.type === 'reorder') {
      const from = indexOfCopy(queue, operation.publicId, operation.occurrence)
      if (from < 0) throw new Error('The selected queue item is no longer available.')
      const currentWasMoved = from === current
      const [item] = queue.splice(from, 1)
      if (from < current) current--
      if (operation.type === 'reorder') {
        const target = indexOfCopy(queue, operation.beforePublicId, operation.beforeOccurrence)
        const to = target < 0 ? queue.length : target
        queue.splice(to, 0, item)
        current = currentWasMoved ? to : current + (to <= current ? 1 : 0)
      } else if (currentWasMoved && queue.length > 0) {
        current = Math.min(from, queue.length - 1)
        return { action: 'load', media: { kind: 'song', publicId: queue[current] }, queue, currentTrackIndex: current, position: 0, desiredState: snapshot.desiredState }
      }
    }
    return { action: 'queue', queue, currentTrackIndex: queue.length ? Math.max(0, current) : 0 }
  }

  private navigate(intent: Extract<PlaybackIntent, { action: 'next' | 'previous' }>): PlaybackIntent {
    const snapshot = this.snapshot!
    if (intent.action === 'previous' && snapshot.media?.kind === 'song' && snapshot.position > RESTART_AFTER_SECONDS) return { action: 'seek', position: 0 }
    const unavailable = new Set(intent.navigation?.unavailablePublicIds)
    const playable = (index: number) => snapshot.queue[index] !== undefined && !unavailable.has(snapshot.queue[index])
    let index: number | undefined
    if (intent.action === 'previous') {
      for (let offset = 1; offset <= snapshot.queue.length; offset++) {
        const previous = (snapshot.currentTrackIndex - offset + snapshot.queue.length) % snapshot.queue.length
        if (playable(previous)) { index = previous; break }
      }
    } else {
      const order = intent.navigation?.shuffle ? intent.navigation.shuffleBag : snapshot.queue.map((_, position) => position)
      const position = order.indexOf(snapshot.currentTrackIndex)
      const following = order.slice(position + 1)
      const candidates = intent.navigation?.repeat === 'all' ? [...following, ...order.slice(0, position + 1)] : following
      index = candidates.find(playable)
    }
    if (index === undefined) return { action: 'stop' }
    return { action: 'load', media: { kind: 'song', publicId: snapshot.queue[index] }, queue: snapshot.queue,
      currentTrackIndex: index, position: 0, desiredState: 'playing' }
  }

  transfer(incarnationId: string): Promise<void> {
    const local = incarnationId === this.endpoint?.incarnationId
    const result = this.intentTail.then(async () => {
      if (local) {
        if (hasUnconfirmedPlayback(this.snapshot) && this.snapshot?.activeIncarnationId !== this.endpoint?.incarnationId) {
          this.refused = null
          throw new Error(UNCONFIRMED_PLAYBACK_REFUSAL)
        }
        incarnationId = (await this.ensureLocalEndpoint()).incarnationId
      }
      await this.performTransfer(incarnationId)
    })
    this.intentTail = result.catch(() => {})
    return result
  }

  private async performTransfer(incarnationId: string, abandon?: AbortSignal, media?: TransferredMedia): Promise<void> {
    if (!this.current() || !this.ready || !this.snapshot) throw new Error('Playback connection is unavailable.')
    const wantsPlayingHere = this.snapshot.desiredState === 'playing' && incarnationId === this.endpoint?.incarnationId
    try {
      const payload = { requestId: crypto.randomUUID(), expectedRevision: this.snapshot.revision, targetIncarnationId: incarnationId, ...media }
      await new Promise<void>((resolve, reject) => {
        const transfer: PendingTransfer = { payload, attemptId: null, resolve, reject, reading: false, lastRevision: -1, unansweredSince: null, abandon }
        this.transfers.add(transfer)
        abandon?.addEventListener('abort', () => this.abandonPreparation(transfer), { once: true })
        this.refreshTransfers(true)
      })
    } catch (error) {
      if (error instanceof PlaybackPreparationAbandoned) throw error
      if (!this.isRunnerLost()) {
        this.fail(error)
        throw error
      }
      // The runner before did not answer that it has stopped.
      if (wantsPlayingHere) this.rememberWish({ action: 'play' })
      const refusal = new Error(UNCONFIRMED_PLAYBACK_REFUSAL)
      this.fail(refusal)
      throw refusal
    }
  }

  /**
   * Gives up the preparation of a transfer to this tab whose request the listener abandoned. The
   * tab refuses the prepare, which fails the transfer: a target that never answered its prepare
   * cannot be playing. A prepare that has not arrived yet is refused when it does.
   */
  private abandonPreparation(transfer: PendingTransfer): void {
    if (transfer.attemptId && this.transfers.has(transfer)) this.runner.refusePreparation(transfer.attemptId)
  }

  /** Whether the prepare belongs to a transfer whose request the listener has abandoned. */
  private abandonedPreparation(command: PlaybackCommandResource): boolean {
    return command.type === 'prepare'
      && [...this.transfers].some(transfer => transfer.attemptId === command.attemptId && transfer.abandon?.aborted === true)
  }

  private completeTransfer(transfer: PendingTransfer, result: TransferResult | null | undefined): void {
    if (!result || result.requestId !== transfer.payload.requestId
      || (transfer.attemptId && result.attemptId !== transfer.attemptId)) {
      transfer.reject(new Error('The server did not return this playback transfer’s result.'))
      this.transfers.delete(transfer)
      return
    }
    const learned = transfer.attemptId === null
    transfer.attemptId = result.attemptId
    if (!['committed', 'failed', 'uncertain'].includes(result.state)) {
      if (learned && transfer.abandon?.aborted) this.abandonPreparation(transfer)
      return
    }
    this.transfers.delete(transfer)
    if (result.state === 'committed') transfer.resolve()
    else if (result.state === 'failed' && transfer.abandon?.aborted) {
      transfer.reject(new PlaybackPreparationAbandoned('The playback was given up before it started.'))
    } else transfer.reject(result.state === 'failed' && result.rejectionReason
      ? new MediaCompatibilityError(result.rejectionReason)
      : new Error(result.state === 'uncertain'
        ? 'Playback at the destination is uncertain. Confirm it stopped before resuming here.'
        : 'The playback transfer failed or was superseded.'))
  }

  private refreshTransfers(force = false): void {
    if (!this.current() || !this.ready || !this.snapshot) return
    for (const transfer of this.transfers) {
      if (transfer.reading || (!force && transfer.lastRevision >= this.snapshot.revision)) continue
      transfer.reading = true
      transfer.lastRevision = this.snapshot.revision
      const sentAt = Date.now()
      this.post('/api/session/transfer', transfer.payload).then(response => {
        transfer.unansweredSince = null
        transfer.lastRevision = Math.max(transfer.lastRevision, response.revision)
        this.completeTransfer(transfer, response.transferResult)
      }).catch(error => {
        if (this.readTransferAgain(transfer, sentAt, error)) return
        const refusal = this.refusal(error, 'The playback transfer result could not be confirmed.')
        transfer.reject(refusal)
        const status = (error as { response?: { status?: number } })?.response?.status
        if (status && status >= 400 && status < 500) this.transfers.delete(transfer)
        this.fail(refusal)
      }).finally(() => {
        transfer.reading = false
        this.refreshTransfers()
      })
    }
  }

  /**
   * A read the server never answered says nothing about the transfer it read, which the server
   * may still carry out: failing it then would leave a target that starts playing with nobody
   * waiting for it. The transfer stays pending and is read again shortly, until a read is answered
   * or none sent in the last TRANSFER_UNANSWERED_LIMIT_MS has been. A read cut off because the page
   * disconnected or changed account fails the transfer at once; one waiting to be read again when
   * the page disconnects is read after the page has registered again.
   */
  private readTransferAgain(transfer: PendingTransfer, sentAt: number, error: unknown): boolean {
    if (answered(error) || !this.current() || !this.ready) return false
    transfer.unansweredSince ??= sentAt
    if (Date.now() - transfer.unansweredSince >= TRANSFER_UNANSWERED_LIMIT_MS) return false
    this.transferReread ??= setTimeout(() => {
      this.transferReread = undefined
      this.refreshTransfers(true)
    }, TRANSFER_REREAD_MS)
    return true
  }

  /**
   * Ends the hold of a destination that is no longer registered and never confirmed that it
   * stopped, because the listener chose to play here anyway. The server decides whether that
   * destination is really gone. The tab then starts what it was last refused, when that was a
   * Play or a song selection and recent enough to still be what the listener wants.
   */
  override(): Promise<void> {
    const result = this.intentTail.then(() => this.performOverride())
    this.intentTail = result.catch(() => {})
    return result
  }

  private async performOverride(): Promise<void> {
    try {
      // The server takes an override only from a tab whose own registration holds.
      const endpoint = await this.ensureLocalEndpoint()
      if (!this.snapshot) throw new Error('Playback connection is unavailable.')
      const refused = this.refused
      const payload: OverridePlaybackRequest = { requestId: crypto.randomUUID(), expectedRevision: this.snapshot.revision, incarnationId: endpoint.incarnationId }
      let answer: ControlSnapshot
      try { answer = await this.post(OVERRIDE_PATH, payload, endpoint) }
      catch (error) { throw this.refusal(error, 'The override could not be confirmed.') }
      if (answer.requestResult?.requestId !== payload.requestId || answer.requestResult.outcome !== 'overridden') {
        throw new Error('The server did not confirm the override.')
      }
      this.refused = null
      this.publish(this.ready, null)
      // Without a fresh refusal, the override only takes over and starts nothing.
      const intent = refused?.freshIntent(Date.now())
      if (intent && !answer.activeIncarnationId && !answer.transfer) {
        await this.executeIntent(intent)
      }
    } catch (error) { this.fail(error); throw error }
  }

  async reconcile(): Promise<void> {
    if (!this.snapshot) return
    try { await this.post('/api/session/reconcile', { expectedRevision: this.snapshot.revision }) }
    catch (error) { this.fail(error); throw error }
  }

  dispose(): void {
    if (this.disposed) return
    this.disconnect()
    if (this.ownership.principal === null || captureOwnership().principal !== this.ownership.principal) retirement = null
    this.disposed = true
    for (const waiter of this.identityWaiters) waiter.reject(new Error('Playback account or runtime changed.'))
    for (const request of this.pendingRequests.values()) request.reject(new Error('Playback account or runtime changed.'))
    this.pendingRequests.clear()
    for (const transfer of this.transfers) transfer.reject(new Error('Playback account or runtime changed.'))
    this.transfers.clear()
    clearTimeout(this.transferReread)
    clearInterval(this.interval)
    this.cleanup.splice(0).forEach(stop => stop())
  }
}

let activeCoordinator: PlaybackSessionCoordinator | undefined

export function registerPlaybackCoordinator(coordinator: PlaybackSessionCoordinator): () => void {
  activeCoordinator = coordinator
  return () => { if (activeCoordinator === coordinator) activeCoordinator = undefined }
}

export function getPlaybackClientRequestId(signal: AbortSignal): Promise<string> {
  return activeCoordinator ? activeCoordinator.getClientRequestId(signal) : Promise.reject(new Error('Playback connection is unavailable.'))
}

export function transferPlayback(incarnationId: string): Promise<void> {
  return activeCoordinator ? activeCoordinator.transfer(incarnationId) : Promise.reject(new Error('Playback connection is unavailable.'))
}

export function overridePlayback(): Promise<void> {
  return activeCoordinator ? activeCoordinator.override() : Promise.reject(new Error('Playback connection is unavailable.'))
}

export function reconcilePlayback(): Promise<void> {
  return activeCoordinator ? activeCoordinator.reconcile() : Promise.reject(new Error('Playback connection is unavailable.'))
}

export function retryPlaybackConnection(): Promise<void> {
  return activeCoordinator ? activeCoordinator.retry() : Promise.reject(new Error('Playback connection is unavailable.'))
}

export function untilPlaybackRegistrationAnswered(): Promise<void> {
  return activeCoordinator ? activeCoordinator.untilRegistrationAnswered() : Promise.resolve()
}

export function pausePlaybackForRadio(): Promise<void> {
  announceListenerAction('pause')
  return activeCoordinator ? activeCoordinator.pauseForRadio() : Promise.resolve()
}
