import { apiPath } from '@/shared/api-client/api-path'
import { authenticatedTransport, type LiveTransportListener } from '@/shared/live/transport'
import { getPlaybackClientRequestId } from '@/features/session/services/playback-session-coordinator'
import {
  closeDiscMenu,
  createDiscMenu,
  discMenuOpenErrorMessage,
  discMenuOverlayPath,
  discMenuPresentationPath,
  discMenuRequestRetriable,
  discMenuSessionGone,
  pushedDiscMenuSession,
  readDiscMenu,
  readDiscMenuMedia,
  refusedDiscMenuWatch,
  sendDiscMenuInput,
  type DiscMenuButton,
  type DiscMenuInput,
  type DiscMenuKey,
  type DiscMenuOverlay,
  type DiscMenuPresentation,
  type DiscMenuSession,
  type DiscMenuTitle
} from '../api/disc-menu-api'

/** How often a session is read while nothing pushes its changes. */
export const DISC_MENU_POLL_MS = 250
/** While the server pushes the session, a slow read only keeps it alive and catches a lost push. */
export const DISC_MENU_PUSHED_POLL_MS = 5_000
/** While a title plays, the session changes only after this player's own input. */
export const DISC_MENU_CONTENT_POLL_MS = 2_000
/**
 * How long reads may keep failing, counted from the last one that succeeded, before the session
 * counts as lost. The server ends a session a minute after its last read.
 */
export const DISC_MENU_LOST_AFTER_MS = 45_000
/**
 * How long a page keeps the session of a disc title after the viewer closes its player, so Disc
 * menu returns to the menu from there. The session's reads keep it alive on the server meanwhile.
 */
export const DISC_MENU_PARKED_MS = 5 * 60_000
/** The longest title position a menu call may name, one day. */
const MAX_TITLE_SECONDS = 86_400

export const DISC_MENU_LOST = 'The disc menu stopped responding. Close it and open it again.'
export const DISC_MENU_FAILED = 'The disc menu stopped working. Close it and open it again.'
export const DISC_MENU_CLOSED = 'The disc menu was closed by the server. Open it again to continue.'
export const DISC_MENU_MEDIA_FAILED = 'The disc menu video could not be loaded. Close it and open it again.'
export const DISC_MENU_PLAYBACK_FAILED = 'The disc menu video could not be played. Close it and open it again.'
export const DISC_MENU_INPUT_FAILED = 'That choice did not reach the disc menu. Try again.'

/** The presentation on screen and its MP4 bytes. */
export interface DiscMenuPicture {
  presentation: DiscMenuPresentation
  blob: Blob
}

/** The latest loaded highlight image, its activated variant when it has one, and the overlay state they draw. */
export interface DiscMenuHighlight {
  overlay: DiscMenuOverlay
  blob: Blob
  action: Blob | null
}

export interface DiscMenuView {
  session: DiscMenuSession | null
  picture: DiscMenuPicture | null
  highlight: DiscMenuHighlight | null
  /** The overlay revision whose button was just activated; its action image shows until the next overlay. */
  activated: number | null
  canSkip: boolean
  /** A menu call from the playing title went out and the disc has not answered it yet. */
  callingMenu: boolean
  failure: string | null
  notice: string | null
}

export const INITIAL_DISC_MENU_VIEW: DiscMenuView = {
  session: null,
  picture: null,
  highlight: null,
  activated: null,
  canSkip: false,
  callingMenu: false,
  failure: null,
  notice: null
}

/** The shared WebSocket as the controller uses it: frames in, a watch out. */
export interface DiscMenuPushChannel {
  retain: () => () => void
  subscribe: (listener: LiveTransportListener) => () => void
  send: (message: object) => void
  isConnected: () => boolean
}

export interface DiscMenuControllerOptions {
  publish: (view: DiscMenuView) => void
  /** A title the disc started; called once for each new start. */
  onTitle: (title: DiscMenuTitle) => void
  /** The disc shows a menu again after a title, by a menu call or by the title's end. */
  onMenu?: () => void
  /** The playback client identity that keys the session to this player. */
  clientId?: (signal: AbortSignal) => Promise<string>
  /** Where pushed session states arrive; null reads the session over HTTP only. */
  push?: DiscMenuPushChannel | null
}

interface Cursor {
  sequence: number
  ended: boolean
}

interface MediaLoad {
  key: number
  abort: AbortController
}

export function buttonAt(
  buttons: readonly DiscMenuButton[],
  x: number,
  y: number
): DiscMenuButton | undefined {
  return buttons.find(button => x >= button.x1 && x <= button.x2 && y >= button.y1 && y <= button.y2)
}

/** Whether a presentation gives way to the next one once it has played: a once, or a still the disc times itself. */
function passes(presentation: DiscMenuPresentation): boolean {
  return presentation.mode === 'once' || (presentation.mode === 'still' && presentation.stillSeconds !== null)
}

/**
 * The presentation to show for a cursor. Sequences are unique within a session, so a cursor whose
 * sequence has left the list belongs to a list that restarted, which begins again at its first
 * entry. A finished `once` entry, or a finished still that the disc times itself, gives way to
 * the next entry as soon as that entry is ready; a still held until input stays.
 */
function targetPresentation(
  presentations: readonly DiscMenuPresentation[],
  cursor: Cursor | null
): DiscMenuPresentation | undefined {
  const current = cursor && presentations.find(item => item.sequence === cursor.sequence)

  if (!cursor || !current) {
    return presentations[0]
  }

  if (cursor.ended && passes(current)) {
    const next = presentations.find(item => item.sequence > current.sequence)

    if (next?.ready) {
      return next
    }
  }

  return current
}

/** Whether a presentation other than the one the cursor points at is ready to skip to. */
function skippable(view: DiscMenuView, cursor: Cursor | null): boolean {
  const presentations = view.session?.presentations ?? []
  const last = presentations.findLast(item => item.ready)
  const target = targetPresentation(presentations, cursor)

  return !view.failure && last !== undefined && last.sequence !== target?.sequence
}

/** Whether a pop-up menu is open over the playing title. */
export function popupOpen(session: DiscMenuSession | null | undefined): boolean {
  return session?.status === 'content' && session.overlay?.popup === true
}

/**
 * Whether the session takes an input now: menu input while a menu or a pop-up shows, a menu
 * call also during a title, the end of a title and a pop-up call only during one.
 */
function takes(input: DiscMenuInput, session: DiscMenuSession | null): boolean {
  const status = session?.status

  switch (input.kind) {
    case 'menu':
      return status === 'menu' || status === 'content'
    case 'ended':
    case 'popup':
      return status === 'content'
    default:
      return status === 'menu' || popupOpen(session)
  }
}

/**
 * One server-side menu session of this player, from create to release. The session stays open
 * while a title it started plays, so the player can call the menu or a Blu-ray pop-up menu over
 * the title, or report the title's end. The server pushes each change on the shared WebSocket; HTTP reads keep the session alive
 * and take over at the fast interval while the push is down. A failed read is tried again at
 * the fast interval; the session counts as lost when the server answers that it is gone or when
 * no read has succeeded for most of the server's silence limit. One read is in flight at a time,
 * and inputs go out one at a time in the order they were given, so the server sees key presses
 * in order. A session state replaces the applied one only when its revision is higher.
 */
export class DiscMenuController {
  private readonly videoPublicId: string
  private readonly options: DiscMenuControllerOptions
  private readonly push: DiscMenuPushChannel | null
  private readonly reads = new AbortController()
  private readonly inputs: DiscMenuInput[] = []
  private view = INITIAL_DISC_MENU_VIEW
  private requestId: string | null = null
  private cursor: Cursor | null = null
  private pollTimer: ReturnType<typeof setTimeout> | undefined
  private polling = false
  private pollAgain = false
  /** When the last read, or the create, answered; reads in a row that fail are measured from it. */
  private lastRead = 0
  private readFailing = false
  private sending = false
  private pointer: { revision: number; button: number } | null = null
  private pictureLoad: MediaLoad | null = null
  private highlightLoad: MediaLoad | null = null
  private pushLive = false
  private stopPush: (() => void) | null = null
  private closed = false
  private released = false
  private handedOff = 0
  private endedTitle = 0
  /** The end of `endedTitle` did not reach the server and goes out again after the next read. */
  private endUnsent = false

  constructor(videoPublicId: string, options: DiscMenuControllerOptions) {
    this.videoPublicId = videoPublicId
    this.options = options
    this.push = options.push === undefined ? authenticatedTransport : options.push
  }

  start(): void {
    const clientId = this.options.clientId ?? getPlaybackClientRequestId

    clientId(this.reads.signal)
      .then(async requestId => {
        this.requestId = requestId

        return createDiscMenu(this.videoPublicId, requestId)
      })
      .then(
        session => {
          if (this.closed) {
            this.release(session.id)
            return
          }

          this.lastRead = Date.now()
          this.apply(session)
          this.watch()
          this.schedulePoll()
        },
        error => {
          if (!this.closed) {
            this.publish({ failure: discMenuOpenErrorMessage(error) })
          }
        }
      )
  }

  /** Stops all reads and releases the server session unless the server already ended it. */
  close(): void {
    if (this.closed) {
      return
    }

    this.closed = true
    this.halt()

    if (this.view.session) {
      this.release(this.view.session.id)
    }
  }

  key(key: DiscMenuKey): void {
    if (key === 'enter') {
      this.flash()
    }

    this.enqueue({ kind: 'key', key })
  }

  activate(x: number, y: number): void {
    this.flash()
    this.enqueue({ kind: 'activate', x, y })
  }

  /**
   * Selects the button under a coded frame point. Only a move onto a button other than the one
   * the menu will have selected sends input: the last pointer selection sent at the current
   * overlay revision, or the overlay's own selection.
   */
  pointTo(x: number, y: number): void {
    const overlay = this.view.session?.overlay

    if (!overlay || !this.accepting()) {
      return
    }

    const button = buttonAt(overlay.buttons, x, y)
    const expected = this.pointer?.revision === overlay.revision ? this.pointer.button : overlay.button

    if (!button || button.number === expected) {
      return
    }

    this.pointer = { revision: overlay.revision, button: button.number }
    this.enqueue({ kind: 'pointer', x, y })
  }

  /** Jumps to the last ready presentation, past authored intros and warnings. */
  skipToMenu(): void {
    const presentations = this.view.session?.presentations ?? []
    const last = presentations.findLast(item => item.ready)

    if (!this.live() || !last) {
      return
    }

    this.cursor = { sequence: last.sequence, ended: false }
    this.present()
    this.publish({})
  }

  /**
   * Records that the presentation on screen played to its end. A presentation that is still on
   * screen while a skip or a restarted list loads its replacement no longer moves the cursor.
   */
  ended(sequence: number): void {
    const target = targetPresentation(this.view.session?.presentations ?? [], this.cursor)

    if (
      !this.live() ||
      this.view.picture?.presentation.sequence !== sequence ||
      target?.sequence !== sequence
    ) {
      return
    }

    this.cursor = { sequence, ended: true }
    this.present()
    this.publish({})
  }

  /**
   * Calls the disc's root menu from the playing title at the viewer's position, so an authored
   * resume returns there. Answers whether the call went out; the view marks it outstanding until
   * the disc answers or the call fails.
   */
  returnToMenu(seconds: number): boolean {
    const title = this.playingTitle()

    if (!title) {
      return false
    }

    const position = Math.min(MAX_TITLE_SECONDS, Math.max(0, Math.round(seconds * 1000) / 1000))
    this.enqueue({ kind: 'menu', menu: 'root', title: title.number, seconds: position })
    this.publish({ callingMenu: true })

    return true
  }

  /**
   * Opens the Blu-ray pop-up menu of the playing title at the viewer's position, or closes the
   * open one. Answers whether the call went out.
   */
  togglePopup(seconds: number): boolean {
    const title = this.playingTitle()

    if (!title) {
      return false
    }

    this.enqueue({ kind: 'popup', title: title.number, seconds: Math.min(MAX_TITLE_SECONDS, Math.max(0, Math.round(seconds * 1000) / 1000)) })

    return true
  }

  /**
   * Reports once per started title that its playback reached the end; the disc then runs what
   * follows it. A report that fails without a refusal goes out again after the next read that
   * still shows the title playing.
   */
  titleEnded(): void {
    const title = this.playingTitle()

    if (!title || title.sequence === this.endedTitle) {
      return
    }

    this.endedTitle = title.sequence
    this.endUnsent = false
    this.enqueue({ kind: 'ended', title: title.number })
  }

  failPlayback(): void {
    this.fail(DISC_MENU_PLAYBACK_FAILED)
  }

  private playingTitle(): DiscMenuTitle | null {
    const session = this.view.session

    return this.live() && session?.status === 'content' ? session.title : null
  }

  private apply(next: DiscMenuSession): void {
    const current = this.view.session

    if (this.closed || this.view.failure || (current && next.revision <= current.revision)) {
      return
    }

    // The disc answers a menu call by leaving the title, or by starting it again where it refuses the call.
    const callingMenu =
      this.view.callingMenu && next.status === 'content' && next.title?.sequence === current?.title?.sequence
    this.view = { ...this.view, session: next, callingMenu }

    if (next.status === 'failed') {
      this.fail(next.error ?? DISC_MENU_FAILED)
      return
    }

    if (next.status === 'closed') {
      this.released = true
      this.halt()
      // A title the disc started just before navigation ended still plays.
      this.handOff(next.title)
      this.publish({ failure: DISC_MENU_CLOSED })
      return
    }

    if (next.status === 'content') {
      this.showTitle(next)
      return
    }

    if (current?.status === 'content') {
      this.schedulePoll()
      this.options.onMenu?.()
    }

    this.present()
    this.loadHighlight()
    this.publish({})
  }

  /**
   * The menu left the screen for a title: its pictures go, and a new start goes to the player. A
   * pop-up menu over the title keeps its overlay image.
   */
  private showTitle(session: DiscMenuSession): void {
    this.cursor = null
    this.abortPicture()

    if (popupOpen(session)) {
      this.publish({ picture: null })
      this.loadHighlight()
    } else {
      this.pointer = null
      this.abortMedia()
      this.publish({ picture: null, highlight: null, activated: null })
    }

    this.schedulePoll()
    this.handOff(session.title)
  }

  private handOff(title: DiscMenuTitle | null): void {
    if (title && title.sequence > this.handedOff) {
      this.handedOff = title.sequence
      this.options.onTitle(title)
    }
  }

  private fail(message: string): void {
    if (this.closed || this.view.failure) {
      return
    }

    this.halt()

    if (this.view.session) {
      this.release(this.view.session.id)
    }

    this.publish({ failure: message })
  }

  private halt(): void {
    clearTimeout(this.pollTimer)
    this.reads.abort()
    this.inputs.length = 0
    this.abortMedia()
    this.unwatch()
  }

  private abortMedia(): void {
    this.abortPicture()
    this.highlightLoad?.abort.abort()
    this.highlightLoad = null
  }

  private abortPicture(): void {
    this.pictureLoad?.abort.abort()
    this.pictureLoad = null
  }

  private release(id: string): void {
    if (this.released || !this.requestId) {
      return
    }

    this.released = true
    // The server closes a session a minute after its last read, so a lost close needs no retry.
    closeDiscMenu(id, this.requestId).catch(() => undefined)
  }

  /** Whether the session still runs: not closed, not failed and not ended by the server. */
  private live(): boolean {
    const status = this.view.session?.status

    return !this.closed && !this.view.failure && (status === 'preparing' || status === 'menu' || status === 'content')
  }

  private accepting(): boolean {
    return this.live() && (this.view.session?.status === 'menu' || popupOpen(this.view.session))
  }

  /** Asks the server to push this session's changes on the shared WebSocket, now and after every reconnect. */
  private watch(): void {
    const push = this.push

    if (!push || this.stopPush) {
      return
    }

    const releaseTransport = push.retain()
    const unsubscribe = push.subscribe({
      onOpen: () => this.sendWatch(),
      onMessage: message => this.receive(message),
      onClose: () => this.pushDown()
    })
    this.stopPush = () => {
      unsubscribe()
      releaseTransport()
    }
    this.sendWatch()
  }

  private sendWatch(): void {
    const session = this.view.session

    if (session && this.requestId && this.live() && this.push?.isConnected()) {
      this.push.send({ type: 'disc_menu.watch', sessionId: session.id, requestId: this.requestId })
    }
  }

  private unwatch(): void {
    const session = this.view.session

    if (this.stopPush && session && this.push?.isConnected()) {
      this.push.send({ type: 'disc_menu.unwatch', sessionId: session.id })
    }

    this.stopPush?.()
    this.stopPush = null
    this.pushLive = false
  }

  private receive(message: unknown): void {
    const session = this.view.session

    if (!session || !this.live()) {
      return
    }

    const pushed = pushedDiscMenuSession(message, session.id)

    if (pushed) {
      const wasLive = this.pushLive
      this.pushLive = true
      this.apply(pushed)

      if (!wasLive) {
        this.schedulePoll()
      }

      return
    }

    if (refusedDiscMenuWatch(message, session.id)) {
      this.pushDown()
    }
  }

  /** The push stopped: read now and keep reading at the fast interval until a push arrives again. */
  private pushDown(): void {
    if (!this.pushLive) {
      return
    }

    this.pushLive = false
    this.poll()
  }

  private pollInterval(): number {
    if (this.readFailing) {
      return DISC_MENU_POLL_MS
    }

    if (this.pushLive) {
      return DISC_MENU_PUSHED_POLL_MS
    }

    return this.view.session?.status === 'content' ? DISC_MENU_CONTENT_POLL_MS : DISC_MENU_POLL_MS
  }

  private schedulePoll(): void {
    clearTimeout(this.pollTimer)

    if (this.live()) {
      this.pollTimer = setTimeout(() => this.poll(), this.pollInterval())
    }
  }

  private poll(): void {
    const session = this.view.session

    if (!session || !this.requestId || !this.live()) {
      return
    }

    if (this.polling) {
      this.pollAgain = true
      return
    }

    clearTimeout(this.pollTimer)
    this.polling = true
    readDiscMenu(session.id, this.requestId, this.reads.signal).then(
      next => {
        this.polling = false
        this.readFailing = false
        this.lastRead = Date.now()
        this.apply(next)
        this.resendEnd()

        if (this.pollAgain) {
          this.pollAgain = false
          this.poll()
        } else {
          this.schedulePoll()
        }
      },
      error => {
        this.polling = false
        this.pollAgain = false

        if (this.reads.signal.aborted) {
          return
        }

        if (discMenuSessionGone(error)) {
          // Nothing is left on the server to release.
          this.released = true
          this.fail(DISC_MENU_CLOSED)
        } else if (Date.now() - this.lastRead >= DISC_MENU_LOST_AFTER_MS) {
          this.fail(DISC_MENU_LOST)
        } else {
          this.readFailing = true
          this.schedulePoll()
        }
      }
    )
  }

  /** Sends a title's end again that did not reach the server while the disc still plays that title. */
  private resendEnd(): void {
    if (!this.endUnsent) {
      return
    }

    const title = this.playingTitle()
    this.endUnsent = false

    if (title?.sequence === this.endedTitle) {
      this.enqueue({ kind: 'ended', title: title.number })
    }
  }

  private enqueue(input: DiscMenuInput): void {
    if (!this.live() || !takes(input, this.view.session)) {
      return
    }

    const last = this.inputs.at(-1)

    if (input.kind === 'pointer' && last?.kind === 'pointer') {
      this.inputs[this.inputs.length - 1] = input
    } else {
      this.inputs.push(input)
    }

    this.drain()
  }

  private drain(): void {
    const session = this.view.session

    if (this.sending || !session || !this.requestId) {
      return
    }

    const input = this.inputs.shift()

    if (!input) {
      return
    }

    if (!this.live() || !takes(input, session)) {
      this.drain()
      return
    }

    this.sending = true
    sendDiscMenuInput(session.id, this.requestId, input, this.reads.signal).then(
      next => {
        this.sending = false

        if (input.kind === 'ended') {
          this.endUnsent = false
        }

        if (this.view.notice) {
          this.publish({ notice: null })
        }

        this.apply(next)

        // A pushed session arrives by itself; without the push the change is read at once.
        if (!this.pushLive) {
          this.poll()
        }

        this.drain()
      },
      error => {
        this.sending = false

        if (this.reads.signal.aborted) {
          return
        }

        if (input.kind === 'ended') {
          // The viewer made no choice here, so nothing is shown; the next read resends it.
          if (discMenuRequestRetriable(error)) {
            this.endUnsent = true
          }
        } else {
          const callingMenu = input.kind === 'menu' ? false : this.view.callingMenu
          this.publish({ notice: DISC_MENU_INPUT_FAILED, callingMenu })
          this.poll()
        }

        this.drain()
      }
    )
  }

  /** Shows the selected button in its activated colours until the next overlay replaces it. */
  private flash(): void {
    const highlight = this.view.highlight

    if (
      !this.accepting() ||
      !highlight?.action ||
      highlight.overlay.revision !== this.view.session?.overlay?.revision ||
      this.view.activated === highlight.overlay.revision
    ) {
      return
    }

    this.publish({ activated: highlight.overlay.revision })
  }

  private present(): void {
    const session = this.view.session
    const requestId = this.requestId
    const target = targetPresentation(session?.presentations ?? [], this.cursor)

    if (this.pictureLoad && this.pictureLoad.key !== target?.sequence) {
      this.pictureLoad.abort.abort()
      this.pictureLoad = null
    }

    if (
      !session ||
      !requestId ||
      !this.live() ||
      !target?.ready ||
      this.pictureLoad ||
      this.view.picture?.presentation.sequence === target.sequence
    ) {
      return
    }

    const load = { key: target.sequence, abort: new AbortController() }
    this.pictureLoad = load
    readDiscMenuMedia(discMenuPresentationPath(session.id, target.sequence), requestId, load.abort.signal).then(
      blob => {
        if (this.pictureLoad !== load) {
          return
        }

        this.pictureLoad = null
        this.publish({ picture: { presentation: target, blob }, activated: null })
      },
      () => {
        if (!load.abort.signal.aborted) {
          this.pictureLoad = null
          this.fail(DISC_MENU_MEDIA_FAILED)
        }
      }
    )
  }

  private loadHighlight(): void {
    const session = this.view.session
    const requestId = this.requestId
    const overlay = session?.overlay

    if (this.highlightLoad && this.highlightLoad.key !== overlay?.revision) {
      this.highlightLoad.abort.abort()
      this.highlightLoad = null
    }

    if (
      !session ||
      !requestId ||
      !overlay ||
      !this.live() ||
      this.highlightLoad ||
      this.view.highlight?.overlay.revision === overlay.revision
    ) {
      return
    }

    const load = { key: overlay.revision, abort: new AbortController() }
    // Only the server's statement that an action image exists is taken from it; the path is built here.
    const actionPath = overlay.actionUrl === null
      ? null
      : apiPath`/api/disc-menus/${session.id}/overlays/${overlay.revision}/action`
    this.highlightLoad = load
    Promise.all([
      readDiscMenuMedia(discMenuOverlayPath(session.id, overlay.revision), requestId, load.abort.signal),
      actionPath === null ? null : readDiscMenuMedia(actionPath, requestId, load.abort.signal)
    ]).then(
      ([blob, action]) => {
        if (this.highlightLoad !== load) {
          return
        }

        this.highlightLoad = null
        this.publish({ highlight: { overlay, blob, action }, activated: null })
      },
      () => {
        if (!load.abort.signal.aborted) {
          this.highlightLoad = null
          this.fail(DISC_MENU_MEDIA_FAILED)
        }
      }
    )
  }

  private publish(change: Partial<DiscMenuView>): void {
    const view = { ...this.view, ...change }
    this.view = { ...view, canSkip: skippable(view, this.cursor) }

    if (!this.closed) {
      this.options.publish(this.view)
    }
  }
}
