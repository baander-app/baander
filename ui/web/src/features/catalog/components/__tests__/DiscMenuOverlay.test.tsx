import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, fireEvent, screen, within } from '@testing-library/react'
import MockAdapter from 'axios-mock-adapter'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../tests/test-utils'
import type { LiveTransportListener } from '@/shared/live/transport'
import type {
  DiscMenuOverlay as DiscMenuOverlayState,
  DiscMenuPresentation,
  DiscMenuSession,
  DiscMenuTitle
} from '../../api/disc-menu-api'
import { useDiscMenuSession, type DiscMenuHandlers } from '../../hooks/use-disc-menu-session'
import {
  DISC_MENU_CONTENT_POLL_MS,
  DISC_MENU_PARKED_MS,
  type DiscMenuView
} from '../../services/disc-menu-session'
import { DiscMenuOverlay } from '../DiscMenuOverlay'

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: { getState: () => ({ accessToken: null, refreshToken: null }) }
}))
vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: () => null,
  getDpopNonce: () => null,
  setDpopNonce: vi.fn()
}))
vi.mock('@/shared/crypto/dpop-proof', () => ({ createDpopProof: vi.fn() }))
vi.mock('@/features/session/services/playback-session-coordinator', () => ({
  getPlaybackClientRequestId: () => Promise.resolve(PLAYER)
}))
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: socket }))

/** The shared WebSocket as the disc menu sees it: frames go out to `sent`, `push` delivers one in. */
const socket = vi.hoisted(() => {
  const listeners = new Set<LiveTransportListener>()
  const state = {
    connected: false,
    retained: 0,
    sent: [] as object[],
    retain: () => {
      state.retained++

      return () => {
        state.retained--
      }
    },
    subscribe: (listener: LiveTransportListener) => {
      listeners.add(listener)

      return () => listeners.delete(listener)
    },
    send: (message: object) => {
      state.sent.push(message)
    },
    isConnected: () => state.connected,
    open: () => {
      state.connected = true
      listeners.forEach(listener => listener.onOpen?.())
    },
    close: () => {
      state.connected = false
      listeners.forEach(listener => listener.onClose?.())
    },
    push: (message: unknown) => listeners.forEach(listener => listener.onMessage?.(message)),
    reset: () => {
      listeners.clear()
      state.connected = false
      state.retained = 0
      state.sent = []
    }
  }

  return state
})

const PLAYER = vi.hoisted(() => '0190a4e2-7c1d-7000-8000-00000000d15c')
const SESSION_PATH = '/api/disc-menus/menu-1'
const INPUT_PATH = '/api/disc-menus/menu-1/input'
const MEDIA_PATH = /^\/api\/disc-menus\/menu-1\/(presentations\/\d+|overlays\/\d+(\/action)?)$/

const BUTTONS = [
  { number: 1, x1: 100, y1: 100, x2: 299, y2: 199 },
  { number: 2, x1: 400, y1: 100, x2: 599, y2: 199 }
]

const TITLE: DiscMenuTitle = {
  videoPublicId: 'feature-video',
  number: 2,
  sequence: 1,
  chapter: 3,
  startSeconds: 912.5,
  audioStream: 1,
  audioLanguage: 'en',
  subtitleStream: null,
  subtitleLanguage: null
}

type Reply = [number, unknown]

let api: MockAdapter
let server: DiscMenuSession
let revokedUrls: string[]
let play: ReturnType<typeof vi.fn<() => Promise<void>>>
let heldMedia: Map<string, Promise<void>>
const blobSources = new WeakMap<Blob, string>()

function presentation(
  sequence: number,
  mode: DiscMenuPresentation['mode'],
  ready = true,
  stillSeconds: number | null = null
): DiscMenuPresentation {
  return { sequence, mode, aspect: '4:3', width: 720, height: 480, ready, stillSeconds }
}

function overlay(changes: Partial<DiscMenuOverlayState> = {}): DiscMenuOverlayState {
  return {
    revision: 1,
    presentation: 1,
    button: 1,
    buttons: BUTTONS,
    width: 720,
    height: 480,
    popup: false,
    actionUrl: null,
    ...changes
  }
}

function menuSession(changes: Partial<DiscMenuSession> = {}): DiscMenuSession {
  return {
    id: 'menu-1',
    status: 'menu',
    revision: 1,
    presentations: [presentation(1, 'loop')],
    overlay: null,
    title: null,
    error: null,
    ...changes
  }
}

function deferred(): { reply: Promise<Reply>; resolve: (reply: Reply) => void } {
  let resolve: (reply: Reply) => void = () => undefined
  const reply = new Promise<Reply>(settle => {
    resolve = settle
  })

  return { reply, resolve }
}

function hold(path: string): () => void {
  let release: () => void = () => undefined
  heldMedia.set(path, new Promise<void>(open => {
    release = open
  }))

  return release
}

function serve(initial: DiscMenuSession) {
  server = initial
  api.onPost('/api/disc-menus').reply(() => [201, { data: server }])
  api.onGet(SESSION_PATH).reply(() => [200, { data: server }])
  api.onPost(INPUT_PATH).reply(() => [202, { data: server }])
  api.onDelete(SESSION_PATH).reply(204)
}

interface MenuPageProps extends DiscMenuHandlers {
  active?: boolean
  opening?: number
  open?: boolean
  onClose: () => void
  onPlayFeature?: () => void
  titleSeconds?: number
  /** Receives the session's controls and view, as the page's player uses them. */
  onControls?: (controls: ReturnType<typeof useDiscMenuSession>['controls'], view: DiscMenuView) => void
}

/** The page side of a disc menu: the session lives while active, the overlay shows while open. */
function MenuPage({
  active = true,
  opening = 0,
  open = true,
  onClose,
  onPlayFeature,
  titleSeconds,
  onControls,
  ...handlers
}: MenuPageProps) {
  const { view, controls } = useDiscMenuSession(active ? 'disc-video' : null, handlers, opening)
  onControls?.(controls, view)

  return (
    <DiscMenuOverlay
      open={open}
      title="Fixture movie"
      view={view}
      controls={controls}
      onClose={onClose}
      onPlayFeature={onPlayFeature}
      titleSeconds={titleSeconds}
    />
  )
}

function renderMenu(props: Partial<MenuPageProps> = {}) {
  const onClose = vi.fn()
  const onTitle = vi.fn()
  const onMenu = vi.fn()
  let controls: ReturnType<typeof useDiscMenuSession>['controls'] | null = null
  let menuView: DiscMenuView | null = null
  const page = (changes: Partial<MenuPageProps> = {}) => (
    <MenuPage
      onClose={onClose}
      onTitle={onTitle}
      onMenu={onMenu}
      onControls={(current, shown) => {
        controls = current
        menuView = shown
      }}
      {...props}
      {...changes}
    />
  )
  const view = render(page())

  return {
    ...view,
    onClose,
    onTitle,
    onMenu,
    controls: () => controls,
    menuView: () => menuView,
    rerenderPage: (changes: Partial<MenuPageProps>) => view.rerender(page(changes))
  }
}

async function flush() {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(0)
  })
}

async function nextPoll() {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(250)
  })
}

async function wait(milliseconds: number) {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(milliseconds)
  })
}

function sessionReads() {
  return api.history.get.filter(request => request.url === SESSION_PATH).length
}

function sentInputs() {
  return api.history.post
    .filter(request => request.url === INPUT_PATH)
    .map(request => JSON.parse(request.data))
}

function deletes() {
  return api.history.delete.filter(request => request.url === SESSION_PATH).length
}

function video() {
  const element = document.querySelector('video')

  if (!element) {
    throw new Error('No disc menu video is shown')
  }

  return element
}

/** The media path behind the shown video, such as `/api/disc-menus/menu-1/presentations/2`. */
function shownSource(element: HTMLElement | null) {
  return element?.getAttribute('src')?.replace(/^blob:/, '').replace(/#\d+$/, '') ?? null
}

function highlight() {
  return document.querySelector('img')
}

function frameAt(left: number, top: number, width: number, height: number) {
  const frame = video().parentElement as HTMLElement
  vi.spyOn(frame, 'getBoundingClientRect').mockReturnValue({
    x: left,
    y: top,
    left,
    top,
    width,
    height,
    right: left + width,
    bottom: top + height,
    toJSON: () => ({})
  })

  return frame
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })

  api = new MockAdapter(AXIOS_INSTANCE, { onNoMatch: 'throwException' })
  heldMedia = new Map()
  api.onGet(MEDIA_PATH).reply(async config => {
    const path = config.url ?? ''
    await heldMedia.get(path)
    const blob = new Blob([path])
    blobSources.set(blob, path)

    return [200, blob]
  })

  revokedUrls = []
  let count = 0
  Object.defineProperty(URL, 'createObjectURL', {
    configurable: true,
    value: (blob: Blob) => `blob:${blobSources.get(blob) ?? 'unknown'}#${++count}`
  })
  Object.defineProperty(URL, 'revokeObjectURL', {
    configurable: true,
    value: (url: string) => {
      revokedUrls.push(url)
    }
  })

  play = vi.fn<() => Promise<void>>().mockResolvedValue(undefined)
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(play)
})

afterEach(() => {
  cleanup()
  api.restore()
  socket.reset()
  vi.restoreAllMocks()
  vi.useRealTimers()
  Reflect.deleteProperty(URL, 'createObjectURL')
  Reflect.deleteProperty(URL, 'revokeObjectURL')
})

describe('DiscMenuOverlay session', () => {
  it('creates a session for the source and applies only newer polled revisions', async () => {
    serve(menuSession({ status: 'preparing', presentations: [] }))
    renderMenu()
    await flush()

    expect(JSON.parse(api.history.post[0].data)).toEqual({ videoPublicId: 'disc-video', requestId: PLAYER })
    expect(screen.getByRole('status')).toHaveTextContent('Preparing the disc menu…')

    server = menuSession({ revision: 3 })
    await nextPoll()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/1')
    expect(screen.getByRole('button', { name: 'Up', hidden: true })).toBeEnabled()

    server = menuSession({ status: 'preparing', revision: 2, presentations: [] })
    await nextPoll()

    expect(sessionReads()).toBe(2)
    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/1')
    expect(screen.getByRole('button', { name: 'Up', hidden: true })).toBeEnabled()
    expect(api.history.get.every(request => request.params?.requestId === PLAYER)).toBe(true)
  })

  it('hands each started title to the player once and keeps the session for the way back', async () => {
    serve(menuSession())
    const { onClose, onTitle, onMenu, controls, unmount } = renderMenu()
    await flush()

    server = menuSession({ status: 'content', revision: 2, presentations: [], title: TITLE })
    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Enter' })
    await flush()
    await wait(2_000)
    server = menuSession({ status: 'content', revision: 3, presentations: [], title: TITLE })
    await wait(2_000)

    expect(onClose).not.toHaveBeenCalled()
    expect(onTitle).toHaveBeenCalledTimes(1)
    expect(onTitle).toHaveBeenCalledWith(TITLE)
    expect(document.querySelector('video')).toBeNull()
    expect(deletes()).toBe(0)

    expect(controls()?.returnToMenu(3825.2004)).toBe(true)
    await flush()
    controls()?.titleEnded()
    controls()?.titleEnded()
    await flush()

    expect(sentInputs().slice(-2)).toEqual([
      { kind: 'menu', menu: 'root', title: 2, seconds: 3825.2 },
      { kind: 'ended', title: 2 }
    ])

    server = menuSession({ revision: 4, presentations: [presentation(5, 'loop')] })
    await wait(2_000)

    expect(onMenu).toHaveBeenCalledTimes(1)
    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/5')

    server = menuSession({ status: 'content', revision: 5, presentations: [], title: { ...TITLE, sequence: 2, startSeconds: 3825.2 } })
    await nextPoll()

    expect(onTitle).toHaveBeenCalledTimes(2)
    expect(onTitle).toHaveBeenLastCalledWith({ ...TITLE, sequence: 2, startSeconds: 3825.2 })

    unmount()
    await flush()

    expect(deletes()).toBe(1)
  })

  it('hands off a refused menu call as the same title started again where the viewer left it', async () => {
    serve(menuSession({ status: 'content', presentations: [], title: TITLE }))
    const { onTitle, onMenu, controls } = renderMenu()
    await flush()

    controls()?.returnToMenu(120)
    await flush()
    server = menuSession({ status: 'content', revision: 2, presentations: [], title: { ...TITLE, sequence: 2, startSeconds: 120 } })
    await wait(2_000)

    expect(onMenu).not.toHaveBeenCalled()
    expect(onTitle).toHaveBeenCalledTimes(2)
    expect(onTitle).toHaveBeenLastCalledWith({ ...TITLE, sequence: 2, startSeconds: 120 })
  })

  it('offers a return to the menu when it opens on a title the disc is still on', async () => {
    serve(menuSession({ status: 'content', presentations: [], title: TITLE }))
    const { onClose } = renderMenu({ titleSeconds: 3825.2 })
    await flush()

    const panel = screen.getByRole('region', { name: 'Disc title' })
    expect(panel).toHaveTextContent('The disc is on a title, not its menu.')
    expect(screen.queryByText('Preparing the disc menu…')).toBeNull()

    fireEvent.click(screen.getByRole('button', { name: 'Return to menu' }))
    await flush()

    expect(sentInputs()).toEqual([{ kind: 'menu', menu: 'root', title: 2, seconds: 3825.2 }])
    expect(screen.queryByRole('region', { name: 'Disc title' })).toBeNull()
    expect(screen.getByRole('status')).toHaveTextContent('Preparing the disc menu…')

    server = menuSession({ revision: 2 })
    await wait(2_000)

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/1')
    expect(onClose).not.toHaveBeenCalled()
  })

  it('offers the return again from where the title started when a menu call does not reach the disc', async () => {
    serve(menuSession({ status: 'content', presentations: [], title: TITLE }))
    api.onPost(INPUT_PATH).reply(503)
    const { controls, onClose } = renderMenu()
    await flush()

    act(() => {
      controls()?.returnToMenu(600)
    })

    expect(screen.getByText('Preparing the disc menu…')).toBeInTheDocument()

    await flush()

    expect(screen.getByText('That choice did not reach the disc menu. Try again.')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Return to menu' }))
    await flush()

    expect(sentInputs()).toEqual([
      { kind: 'menu', menu: 'root', title: 2, seconds: 600 },
      { kind: 'menu', menu: 'root', title: 2, seconds: 912.5 }
    ])

    fireEvent.click(within(screen.getByRole('region', { name: 'Disc title' })).getByRole('button', { name: 'Close' }))
    await flush()

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(deletes()).toBe(1)
  })

  it('opens a Blu-ray pop-up over the playing title and sends it menu input until it closes', async () => {
    const popup = overlay({ revision: 4, presentation: 0, popup: true, width: 1920, height: 1080, buttons: [] })
    serve(menuSession({ status: 'content', presentations: [], title: TITLE }))
    const { menuView, controls } = renderMenu({ open: false })
    await flush()

    fireEvent.keyDown(document.body, { key: 'ArrowDown' })
    expect(controls()?.togglePopup(301.25)).toBe(true)
    await flush()
    server = menuSession({ status: 'content', revision: 2, presentations: [], title: TITLE, overlay: popup })
    await wait(2_000)

    expect(menuView()?.highlight?.overlay.revision).toBe(4)
    expect(api.history.get.map(request => request.url)).toContain('/api/disc-menus/menu-1/overlays/4')

    controls()?.key('down')
    controls()?.activate(960, 540)
    await flush()

    expect(sentInputs()).toEqual([
      { kind: 'popup', title: 2, seconds: 301.25 },
      { kind: 'key', key: 'down' },
      { kind: 'activate', x: 960, y: 540 }
    ])

    server = menuSession({ status: 'content', revision: 3, presentations: [], title: TITLE })
    await wait(2_000)
    controls()?.key('down')
    await flush()

    expect(menuView()?.highlight).toBeNull()
    expect(sentInputs()).toHaveLength(3)
  })

  it('shows a menu plane without a presentation over black at its own size', async () => {
    serve(menuSession({ presentations: [], overlay: overlay({ presentation: 0, width: 1920, height: 1080 }) }))
    renderMenu()
    await flush()

    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/1')
    const plane = highlight()?.parentElement as HTMLElement
    vi.spyOn(plane, 'getBoundingClientRect').mockReturnValue({
      x: 0, y: 0, left: 0, top: 0, width: 960, height: 540, right: 960, bottom: 540, toJSON: () => ({})
    })

    fireEvent.click(plane, { clientX: 480, clientY: 270 })
    await flush()

    expect(sentInputs()).toEqual([{ kind: 'activate', x: 960, y: 540 }])
  })

  it('hands off a title the disc started right before its navigation ended', async () => {
    serve(menuSession())
    const { onTitle } = renderMenu()
    await flush()

    server = menuSession({ status: 'closed', revision: 2, presentations: [], title: TITLE })
    await nextPoll()

    expect(onTitle).toHaveBeenCalledExactlyOnceWith(TITLE)
  })

  it('stops polling, releases the session once and revokes object URLs when closed', async () => {
    serve(menuSession({ overlay: overlay() }))
    const { onClose, rerenderPage } = renderMenu()
    await flush()
    const shown = [video().getAttribute('src'), highlight()?.getAttribute('src')]

    fireEvent.click(screen.getByRole('button', { name: 'Close disc menu' }))
    await flush()

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(deletes()).toBe(1)

    rerenderPage({ active: false, open: false })
    const reads = sessionReads()
    await nextPoll()
    await nextPoll()

    expect(sessionReads()).toBe(reads)
    expect(deletes()).toBe(1)
    expect(revokedUrls).toEqual(expect.arrayContaining(shown))
    expect(document.querySelector('video')).toBeNull()
  })

  it('closes on Escape', async () => {
    serve(menuSession())
    const { onClose } = renderMenu()
    await flush()

    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' })
    await flush()

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(deletes()).toBe(1)
  })

  it('keeps reading a title\'s session with the overlay closed until the page lets it go', async () => {
    serve(menuSession())
    const { rerenderPage } = renderMenu()
    await flush()

    server = menuSession({ status: 'content', revision: 2, presentations: [], title: TITLE })
    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Enter' })
    await flush()
    rerenderPage({ open: false })
    const reads = sessionReads()
    await wait(DISC_MENU_PARKED_MS)

    expect(sessionReads() - reads).toBeGreaterThanOrEqual(DISC_MENU_PARKED_MS / DISC_MENU_CONTENT_POLL_MS - 1)
    expect(deletes()).toBe(0)

    rerenderPage({ active: false, open: false })
    await flush()

    expect(deletes()).toBe(1)
  })

  it('starts a new session for a new opening of the same source and releases the old one', async () => {
    serve(menuSession())
    const { rerenderPage } = renderMenu()
    await flush()

    rerenderPage({ opening: 1 })
    await flush()

    expect(deletes()).toBe(1)
    expect(api.history.post.filter(request => request.url === '/api/disc-menus')).toHaveLength(2)
  })

  it('releases a session whose create answers after the overlay closed', async () => {
    const create = deferred()
    serve(menuSession())
    api.onPost('/api/disc-menus').reply(() => create.reply)
    const { unmount } = renderMenu()
    await flush()

    unmount()
    create.resolve([201, { data: menuSession() }])
    await flush()
    await nextPoll()

    expect(deletes()).toBe(1)
    expect(sessionReads()).toBe(0)
  })
})

describe('DiscMenuOverlay presentations', () => {
  it('plays a once presentation and holds its last frame until the next one is ready', async () => {
    serve(menuSession({ presentations: [presentation(1, 'once')] }))
    renderMenu()
    await flush()
    const first = video().getAttribute('src')

    expect(video().loop).toBe(false)
    expect(play).toHaveBeenCalled()

    fireEvent.ended(video())
    await flush()

    expect(video().getAttribute('src')).toBe(first)

    server = menuSession({
      revision: 2,
      presentations: [presentation(1, 'once'), presentation(2, 'loop', false)]
    })
    await nextPoll()

    expect(video().getAttribute('src')).toBe(first)

    server = menuSession({
      revision: 3,
      presentations: [presentation(1, 'once'), presentation(2, 'loop')]
    })
    await nextPoll()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/2')
    expect(video().loop).toBe(true)
    expect(revokedUrls).toContain(first)
  })

  it('skips to the last ready presentation and holds a still at its end', async () => {
    serve(menuSession({
      presentations: [presentation(1, 'once'), presentation(2, 'once'), presentation(3, 'still')]
    }))
    renderMenu()
    await flush()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/1')

    fireEvent.click(screen.getByRole('button', { name: 'Skip to menu' }))
    await flush()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/3')
    expect(video().loop).toBe(false)
    expect(screen.queryByRole('button', { name: 'Skip to menu' })).toBeNull()

    const still = video().getAttribute('src')
    fireEvent.ended(video())
    await flush()

    expect(video().getAttribute('src')).toBe(still)
  })

  it('keeps a skip when the intro on screen ends while the menu video loads', async () => {
    serve(menuSession({
      presentations: [presentation(1, 'once'), presentation(2, 'once'), presentation(3, 'still')]
    }))
    renderMenu()
    await flush()
    const release = hold('/api/disc-menus/menu-1/presentations/3')

    fireEvent.click(screen.getByRole('button', { name: 'Skip to menu' }))
    await flush()
    fireEvent.ended(video())
    await flush()
    release()
    await flush()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/3')
    expect(api.history.get.map(request => request.url)).not.toContain(
      '/api/disc-menus/menu-1/presentations/2'
    )
  })

  it('holds a still presentation at its end even when another one is ready', async () => {
    serve(menuSession({ presentations: [presentation(1, 'still'), presentation(2, 'loop')] }))
    renderMenu()
    await flush()
    const still = video().getAttribute('src')

    expect(video().loop).toBe(false)

    fireEvent.ended(video())
    await flush()

    expect(video().getAttribute('src')).toBe(still)
  })

  it('switches to the new first presentation when the list restarts', async () => {
    serve(menuSession({ presentations: [presentation(1, 'once'), presentation(2, 'loop')] }))
    renderMenu()
    await flush()
    fireEvent.ended(video())
    await flush()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/2')

    server = menuSession({
      revision: 2,
      presentations: [presentation(7, 'once'), presentation(8, 'loop')]
    })
    await nextPoll()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/7')
  })

  it('draws the overlay only while its presentation is shown', async () => {
    serve(menuSession({
      presentations: [presentation(1, 'once'), presentation(2, 'loop')],
      overlay: overlay({ presentation: 2 })
    }))
    renderMenu()
    await flush()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/1')
    expect(highlight()).toBeNull()

    fireEvent.ended(video())
    await flush()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/2')
    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/1')
  })

  it('keeps the previous presentation highlight off the next presentation while its own image loads', async () => {
    serve(menuSession({ overlay: overlay() }))
    renderMenu()
    await flush()

    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/1')

    const release = hold('/api/disc-menus/menu-1/overlays/2')
    server = menuSession({
      revision: 2,
      presentations: [presentation(2, 'loop')],
      overlay: overlay({ revision: 2, presentation: 2 })
    })
    await nextPoll()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/2')
    expect(highlight()).toBeNull()

    release()
    await flush()

    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/2')
  })

  it('starts muted when autoplay with sound is refused and offers Unmute', async () => {
    play.mockRejectedValueOnce(new DOMException('Autoplay refused', 'NotAllowedError'))
    serve(menuSession())
    renderMenu()
    await flush()

    expect(video().muted).toBe(true)
    expect(play).toHaveBeenCalledTimes(2)

    fireEvent.click(screen.getByRole('button', { name: 'Unmute' }))

    expect(video().muted).toBe(false)
    expect(screen.queryByRole('button', { name: 'Unmute' })).toBeNull()
  })
})

describe('DiscMenuOverlay input', () => {
  it('sends keys in order, one at a time, and refreshes after each answer', async () => {
    const answers: ((reply: Reply) => void)[] = []
    serve(menuSession())
    api.onPost(INPUT_PATH).reply(() => {
      const answer = deferred()
      answers.push(answer.resolve)

      return answer.reply
    })
    renderMenu()
    await flush()
    const target = document.activeElement ?? document.body

    fireEvent.keyDown(target, { key: 'ArrowDown' })
    fireEvent.keyDown(target, { key: 'ArrowRight' })
    fireEvent.keyDown(target, { key: ' ' })
    await flush()

    expect(sentInputs()).toEqual([{ kind: 'key', key: 'down' }])

    const reads = sessionReads()
    answers[0]([202, { data: menuSession({ revision: 2 }) }])
    await flush()

    expect(sessionReads()).toBe(reads + 1)
    expect(sentInputs()).toHaveLength(2)

    answers[1]([202, { data: menuSession({ revision: 3 }) }])
    await flush()
    answers[2]([202, { data: menuSession({ revision: 4 }) }])
    await flush()

    expect(sentInputs()).toEqual([
      { kind: 'key', key: 'down' },
      { kind: 'key', key: 'right' },
      { kind: 'key', key: 'enter' }
    ])
  })

  it('leaves Enter and Space to a focused button while arrows still reach the disc', async () => {
    serve(menuSession())
    renderMenu()
    await flush()
    const close = screen.getByRole('button', { name: 'Close disc menu' })

    fireEvent.keyDown(close, { key: 'Enter' })
    fireEvent.keyDown(close, { key: ' ' })
    fireEvent.keyDown(close, { key: 'ArrowLeft' })
    await flush()

    expect(sentInputs()).toEqual([{ kind: 'key', key: 'left' }])
  })

  it('sends the on-screen direction and select controls', async () => {
    serve(menuSession())
    renderMenu()
    await flush()

    fireEvent.click(screen.getByRole('button', { name: 'Up', hidden: true }))
    await flush()
    fireEvent.click(screen.getByRole('button', { name: 'Select', hidden: true }))
    await flush()

    expect(sentInputs()).toEqual([
      { kind: 'key', key: 'up' },
      { kind: 'key', key: 'enter' }
    ])
  })

  it('ignores input while the menu is not accepting it', async () => {
    serve(menuSession({ status: 'preparing', overlay: overlay() }))
    renderMenu()
    await flush()

    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'ArrowDown' })
    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Enter' })
    const frame = frameAt(10, 20, 360, 240)
    fireEvent.pointerMove(frame, { clientX: 260, clientY: 95 })
    fireEvent.click(frame, { clientX: 260, clientY: 95 })
    await flush()

    expect(sentInputs()).toEqual([])
    expect(screen.getByRole('button', { name: 'Up', hidden: true })).toBeDisabled()
  })

  it('selects buttons under the pointer in coded frame coordinates once per button and activates on click', async () => {
    serve(menuSession({ overlay: overlay() }))
    renderMenu()
    await flush()
    const frame = frameAt(10, 20, 360, 240)

    fireEvent.pointerMove(frame, { clientX: 110, clientY: 95 })
    await flush()

    expect(sentInputs()).toEqual([])

    fireEvent.pointerMove(frame, { clientX: 260, clientY: 95 })
    fireEvent.pointerMove(frame, { clientX: 270, clientY: 100 })
    await flush()

    expect(sentInputs()).toEqual([{ kind: 'pointer', x: 500, y: 150 }])

    fireEvent.click(frame, { clientX: 270, clientY: 100 })
    await flush()

    expect(sentInputs()).toEqual([
      { kind: 'pointer', x: 500, y: 150 },
      { kind: 'activate', x: 520, y: 160 }
    ])
  })
})

describe('DiscMenuOverlay failures', () => {
  it.each([
    [404, {}, 'This disc backup could not be found. Return to the movie and try again.'],
    [
      409,
      { error: { code: 'disc_menu_unavailable', message: 'This disc has no menu.' } },
      'This disc has no menu.'
    ],
    [409, {}, 'The disc menu is not available for this source.'],
    [503, {}, 'The server has no room to open a disc menu right now. Try again in a few minutes.']
  ])('explains a %i create answer and offers Play', async (status, body, message) => {
    const onPlayFeature = vi.fn()
    api.onPost('/api/disc-menus').reply(status, body)
    const { onClose } = renderMenu({ onPlayFeature })
    await flush()

    expect(screen.getByRole('alert')).toHaveTextContent(message)

    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(onPlayFeature).toHaveBeenCalledTimes(1)
    expect(onClose.mock.invocationCallOrder[0]).toBeLessThan(onPlayFeature.mock.invocationCallOrder[0])
    expect(deletes()).toBe(0)
  })

  it('offers only Close when the page has no feature to play', async () => {
    api.onPost('/api/disc-menus').reply(503)
    const { onClose } = renderMenu()
    await flush()

    expect(screen.queryByRole('button', { name: 'Play' })).toBeNull()

    fireEvent.click(screen.getByRole('button', { name: 'Close' }))

    expect(onClose).toHaveBeenCalledTimes(1)
  })

  it('shows a failed session with its error, stops polling and releases it', async () => {
    serve(menuSession())
    renderMenu({ onPlayFeature: vi.fn() })
    await flush()

    server = menuSession({
      status: 'failed',
      revision: 2,
      error: 'The menu runtime stopped. Play the movie instead.'
    })
    await nextPoll()
    const reads = sessionReads()
    await nextPoll()

    expect(screen.getByRole('alert')).toHaveTextContent('The menu runtime stopped. Play the movie instead.')
    expect(screen.getByRole('button', { name: 'Play' })).toBeInTheDocument()
    expect(sessionReads()).toBe(reads)
    expect(deletes()).toBe(1)
  })
})

describe('DiscMenuOverlay push', () => {
  it('watches the session on the socket, applies pushed states in revision order and reads only to stay alive', async () => {
    socket.connected = true
    serve(menuSession({ overlay: overlay() }))
    renderMenu()
    await flush()

    expect(socket.sent).toEqual([{ type: 'disc_menu.watch', sessionId: 'menu-1', requestId: PLAYER }])
    expect(socket.retained).toBe(1)

    socket.push({ type: 'disc_menu.state', data: menuSession({ overlay: overlay() }) })
    const reads = sessionReads()
    socket.push({ type: 'disc_menu.state', data: menuSession({ revision: 3, overlay: overlay({ revision: 3, button: 2 }) }) })
    socket.push({ type: 'disc_menu.state', data: menuSession({ revision: 2, overlay: overlay({ revision: 2 }) }) })
    socket.push({ type: 'disc_menu.state', data: { ...menuSession({ revision: 9 }), id: 'menu-2' } })
    await flush()

    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/3')

    await wait(4_900)

    expect(sessionReads()).toBe(reads)

    await wait(100)

    expect(sessionReads()).toBe(reads + 1)
  })

  it('falls back to reading at the fast interval while the socket is down and watches again when it reopens', async () => {
    socket.connected = true
    serve(menuSession())
    renderMenu()
    await flush()
    socket.push({ type: 'disc_menu.state', data: menuSession() })
    const reads = sessionReads()

    socket.close()
    await flush()

    expect(sessionReads()).toBe(reads + 1)

    await nextPoll()

    expect(sessionReads()).toBe(reads + 2)

    socket.open()
    socket.push({ type: 'disc_menu.state', data: menuSession({ revision: 2 }) })
    await nextPoll()

    expect(sessionReads()).toBe(reads + 2)
    expect(socket.sent.filter(message => 'type' in message && message.type === 'disc_menu.watch')).toHaveLength(2)
  })

  it('keeps reading at the fast interval when the server refuses the watch', async () => {
    socket.connected = true
    serve(menuSession())
    renderMenu()
    await flush()
    socket.push({ type: 'disc_menu.state', data: menuSession() })
    socket.push({ type: 'disc_menu.watch_refused', sessionId: 'menu-1' })
    await flush()
    const reads = sessionReads()

    await nextPoll()

    expect(sessionReads()).toBe(reads + 1)
  })

  it('stops watching when the session closes', async () => {
    socket.connected = true
    serve(menuSession())
    const { unmount } = renderMenu()
    await flush()

    unmount()
    await flush()

    expect(socket.sent.at(-1)).toEqual({ type: 'disc_menu.unwatch', sessionId: 'menu-1' })
    expect(socket.retained).toBe(0)
  })
})

describe('DiscMenuOverlay activation and stills', () => {
  it('shows the activated button image from activation until the next overlay', async () => {
    serve(menuSession({ overlay: overlay({ actionUrl: '/api/disc-menus/menu-1/overlays/1/action' }) }))
    renderMenu()
    await flush()

    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/1')

    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Enter' })
    await flush()

    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/1/action')

    server = menuSession({ revision: 2, overlay: overlay({ revision: 2, button: 2 }) })
    await nextPoll()

    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/2')
  })

  it('keeps the selected image on activation when the button has no activated colours', async () => {
    serve(menuSession({ overlay: overlay() }))
    renderMenu()
    await flush()

    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Enter' })
    await flush()

    expect(shownSource(highlight())).toBe('/api/disc-menus/menu-1/overlays/1')
    expect(api.history.get.map(request => request.url)).not.toContain('/api/disc-menus/menu-1/overlays/1/action')
  })

  it('moves on from a still the disc times once the next presentation is ready', async () => {
    serve(menuSession({ presentations: [presentation(1, 'still', true, 4.5), presentation(2, 'loop')] }))
    renderMenu()
    await flush()

    expect(video().loop).toBe(false)

    fireEvent.ended(video())
    await flush()

    expect(shownSource(video())).toBe('/api/disc-menus/menu-1/presentations/2')
  })
})
