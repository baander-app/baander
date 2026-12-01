import {
  closeDiscMenu,
  createDiscMenu,
  discMenuOpenErrorMessage,
  discMenuOverlayPath,
  discMenuPresentationPath,
  readDiscMenu,
  readDiscMenuMedia,
  sendDiscMenuInput,
  type DiscMenuButton,
  type DiscMenuInput,
  type DiscMenuKey,
  type DiscMenuOverlay,
  type DiscMenuPresentation,
  type DiscMenuSession,
  type DiscMenuTitle
} from '../api/disc-menu-api'

export const DISC_MENU_POLL_MS = 250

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

/** The latest loaded highlight image and the overlay state it draws. */
export interface DiscMenuHighlight {
  overlay: DiscMenuOverlay
  blob: Blob
}

export interface DiscMenuView {
  session: DiscMenuSession | null
  picture: DiscMenuPicture | null
  highlight: DiscMenuHighlight | null
  canSkip: boolean
  failure: string | null
  notice: string | null
}

export const INITIAL_DISC_MENU_VIEW: DiscMenuView = {
  session: null,
  picture: null,
  highlight: null,
  canSkip: false,
  failure: null,
  notice: null
}

export interface DiscMenuControllerOptions {
  publish: (view: DiscMenuView) => void
  onTitle: (title: DiscMenuTitle) => void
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

/**
 * The presentation to show for a cursor. Sequences are unique within a session, so a cursor whose
 * sequence has left the list belongs to a list that restarted, which begins again at its first
 * entry. A finished `once` entry gives way to the next entry as soon as that entry is ready.
 */
function targetPresentation(
  presentations: readonly DiscMenuPresentation[],
  cursor: Cursor | null
): DiscMenuPresentation | undefined {
  const current = cursor && presentations.find(item => item.sequence === cursor.sequence)

  if (!cursor || !current) {
    return presentations[0]
  }

  if (cursor.ended && current.mode === 'once') {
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

/**
 * One server-side menu session from create to release. One poll is in flight at a time, and
 * inputs go out one at a time in the order they were given, so the server sees key presses in
 * order. A session state replaces the applied one only when its revision is higher.
 */
export class DiscMenuController {
  private readonly videoPublicId: string
  private readonly options: DiscMenuControllerOptions
  private readonly reads = new AbortController()
  private readonly inputs: DiscMenuInput[] = []
  private view = INITIAL_DISC_MENU_VIEW
  private cursor: Cursor | null = null
  private pollTimer: ReturnType<typeof setTimeout> | undefined
  private polling = false
  private pollAgain = false
  private sending = false
  private pointer: { revision: number; button: number } | null = null
  private pictureLoad: MediaLoad | null = null
  private highlightLoad: MediaLoad | null = null
  private closed = false
  private released = false
  private handedOff = false

  constructor(videoPublicId: string, options: DiscMenuControllerOptions) {
    this.videoPublicId = videoPublicId
    this.options = options
  }

  start(): void {
    createDiscMenu(this.videoPublicId).then(
      session => {
        if (this.closed) {
          this.release(session.id)
          return
        }

        this.apply(session)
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
    this.enqueue({ kind: 'key', key })
  }

  activate(x: number, y: number): void {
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

  failPlayback(): void {
    this.fail(DISC_MENU_PLAYBACK_FAILED)
  }

  private apply(next: DiscMenuSession): void {
    const current = this.view.session

    if (this.closed || this.view.failure || (current && next.revision <= current.revision)) {
      return
    }

    this.view = { ...this.view, session: next }

    if (next.status === 'failed') {
      this.fail(next.error ?? DISC_MENU_FAILED)
      return
    }

    if (next.status === 'content' || next.status === 'closed') {
      this.released = true
      this.halt()
    }

    if (next.status === 'closed') {
      this.publish({ failure: DISC_MENU_CLOSED })
      return
    }

    this.present()
    this.loadHighlight()
    this.publish({})

    if (next.title && !this.handedOff) {
      this.handedOff = true
      this.options.onTitle(next.title)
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
    this.pictureLoad?.abort.abort()
    this.pictureLoad = null
    this.highlightLoad?.abort.abort()
    this.highlightLoad = null
  }

  private release(id: string): void {
    if (this.released) {
      return
    }

    this.released = true
    // The server closes a session a minute after its last read, so a lost close needs no retry.
    closeDiscMenu(id).catch(() => undefined)
  }

  /** Whether the session still runs: not closed, not failed and not ended by the server. */
  private live(): boolean {
    const status = this.view.session?.status

    return !this.closed && !this.view.failure && (status === 'preparing' || status === 'menu')
  }

  private accepting(): boolean {
    return this.live() && this.view.session?.status === 'menu'
  }

  private schedulePoll(): void {
    clearTimeout(this.pollTimer)

    if (this.live()) {
      this.pollTimer = setTimeout(() => this.poll(), DISC_MENU_POLL_MS)
    }
  }

  private poll(): void {
    const session = this.view.session

    if (!session || !this.live()) {
      return
    }

    if (this.polling) {
      this.pollAgain = true
      return
    }

    clearTimeout(this.pollTimer)
    this.polling = true
    readDiscMenu(session.id, this.reads.signal).then(
      next => {
        this.polling = false
        this.apply(next)

        if (this.pollAgain) {
          this.pollAgain = false
          this.poll()
        } else {
          this.schedulePoll()
        }
      },
      () => {
        this.polling = false

        if (!this.reads.signal.aborted) {
          this.fail(DISC_MENU_LOST)
        }
      }
    )
  }

  private enqueue(input: DiscMenuInput): void {
    if (!this.accepting()) {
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

    if (this.sending || !session) {
      return
    }

    if (!this.accepting()) {
      this.inputs.length = 0
      return
    }

    const input = this.inputs.shift()

    if (!input) {
      return
    }

    this.sending = true
    sendDiscMenuInput(session.id, input, this.reads.signal).then(
      next => {
        this.sending = false

        if (this.view.notice) {
          this.publish({ notice: null })
        }

        this.apply(next)
        this.poll()
        this.drain()
      },
      () => {
        this.sending = false

        if (this.reads.signal.aborted) {
          return
        }

        this.publish({ notice: DISC_MENU_INPUT_FAILED })
        this.poll()
        this.drain()
      }
    )
  }

  private present(): void {
    const session = this.view.session
    const target = targetPresentation(session?.presentations ?? [], this.cursor)

    if (this.pictureLoad && this.pictureLoad.key !== target?.sequence) {
      this.pictureLoad.abort.abort()
      this.pictureLoad = null
    }

    if (
      !session ||
      !this.live() ||
      !target?.ready ||
      this.pictureLoad ||
      this.view.picture?.presentation.sequence === target.sequence
    ) {
      return
    }

    const load = { key: target.sequence, abort: new AbortController() }
    this.pictureLoad = load
    readDiscMenuMedia(discMenuPresentationPath(session.id, target.sequence), load.abort.signal).then(
      blob => {
        if (this.pictureLoad !== load) {
          return
        }

        this.pictureLoad = null
        this.publish({ picture: { presentation: target, blob } })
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
    const overlay = session?.overlay

    if (this.highlightLoad && this.highlightLoad.key !== overlay?.revision) {
      this.highlightLoad.abort.abort()
      this.highlightLoad = null
    }

    if (
      !session ||
      !overlay ||
      !this.live() ||
      this.highlightLoad ||
      this.view.highlight?.overlay.revision === overlay.revision
    ) {
      return
    }

    const load = { key: overlay.revision, abort: new AbortController() }
    this.highlightLoad = load
    readDiscMenuMedia(discMenuOverlayPath(session.id, overlay.revision), load.abort.signal).then(
      blob => {
        if (this.highlightLoad !== load) {
          return
        }

        this.highlightLoad = null
        this.publish({ highlight: { overlay, blob } })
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
