// @vitest-environment node
import { runInNewContext } from 'node:vm'
import { build } from 'esbuild'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { FakeIndexedDb, FakeLockManager } from '../../shared/auth/auth-fakes'

const ORIGIN = 'https://web.baander.app'
const PATH = '/notifications/abcdefghijklmnopqrstu'
const MESSAGE = { title: 'Tea with Ghita Nørby', body: 'The old pier', url: ORIGIN + PATH }
const WITHOUT_TEXT = 'New notification in Bånder'

interface FakeWindow {
  isControlled: boolean
  visibilityState: 'visible' | 'hidden'
  frameType: 'top-level' | 'nested'
  focus: ReturnType<typeof vi.fn>
  postMessage: ReturnType<typeof vi.fn>
}

let code: string
let handlers: Record<string, (event: unknown) => void>
let signIn: FakeIndexedDb
let subscribed: FakeIndexedDb
let storage: 'works' | 'broken' | 'silent'
let locks: FakeLockManager
let windows: FakeWindow[]
const showNotification = vi.fn(async () => {})
const openWindow = vi.fn(async () => {})
const unsubscribe = vi.fn(async () => true)

beforeAll(async () => {
  const { outputFiles } = await build({
    entryPoints: ['src/features/notification/push/push-worker.ts'],
    tsconfig: 'tsconfig.worker.json',
    bundle: true,
    write: false,
    format: 'iife',
  })
  code = outputFiles[0]!.text
})

function signedInAs(publicId: string) {
  signIn.seed('auth', {
    id: 'current',
    epoch: 3,
    cleared: false,
    cryptoKeyPair: {},
    user: { publicId },
  })
}

beforeEach(() => {
  vi.clearAllMocks()
  unsubscribe.mockResolvedValue(true)
  handlers = {}
  windows = []
  storage = 'works'
  locks = new FakeLockManager()
  signIn = new FakeIndexedDb()
  subscribed = new FakeIndexedDb()
  signedInAs('ghita')
  subscribed.seed('push', { id: 'subscribed-account', account: 'ghita' })
  const indexedDB = {
    open: (name: string) => {
      if (storage === 'broken') throw new DOMException('The storage is broken', 'UnknownError')
      // The record of the account has a time limit of its own.
      if (storage === 'silent' && name === 'baander-auth') return {}
      return (name === 'baander-push' ? subscribed : signIn).open()
    },
  }
  const self = {
    addEventListener: (type: string, handler: (event: unknown) => void) => { handlers[type] = handler },
    location: { origin: ORIGIN },
    registration: { showNotification, pushManager: { getSubscription: async () => ({ unsubscribe }) } },
    clients: {
      matchAll: async ({ includeUncontrolled = false }) => windows.filter(({ isControlled }) => isControlled || includeUncontrolled),
      openWindow,
    },
  }
  runInNewContext(code, {
    self,
    indexedDB,
    navigator: { locks },
    URL,
    MessageChannel,
    setTimeout: (work: () => void, ms: number) => setTimeout(work, ms),
    clearTimeout: (timer: ReturnType<typeof setTimeout>) => clearTimeout(timer),
  })
})

afterEach(() => vi.useRealTimers())

/** Sends an event to the worker, and waits for all that it keeps the worker alive for. */
async function dispatch(type: string, event: object): Promise<void> {
  const work: Promise<unknown>[] = []
  handlers[type]!({ ...event, waitUntil: (promise: Promise<unknown>) => { work.push(promise) } })
  await Promise.all(work)
}

const arrives = (payload: unknown) => dispatch('push', { data: { json: () => structuredClone(payload) } })
const close = vi.fn()
const pressed = (data: unknown = { path: PATH }) => dispatch('notificationclick', { notification: { close, data } })

describe('a push message', () => {
  it('shows its text to the account that asked for it', async () => {
    await arrives(MESSAGE)

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(MESSAGE.title, {
      body: MESSAGE.body,
      icon: '/icons/notification.png',
      lang: 'en',
      data: { path: PATH },
      tag: PATH,
    })
    expect(unsubscribe).not.toHaveBeenCalled()
  })

  it('opens at the address of this browser, when the server has several', async () => {
    await arrives({ ...MESSAGE, url: `https://music.baander.app${PATH}` })

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(MESSAGE.title, expect.objectContaining({ data: { path: PATH } }))
  })

  it.each([
    ['another page', `${ORIGIN}/admin/security`],
    ['a page beside the messages', `${ORIGIN}/notifications/../settings`],
    ['a script', 'javascript:alert(1)'],
    ['nothing', undefined],
  ])('keeps no address of %s', async (_, url) => {
    await arrives({ ...MESSAGE, url })

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(MESSAGE.title, {
      body: MESSAGE.body,
      icon: '/icons/notification.png',
      lang: 'en',
      data: { path: null },
    })
  })

  it.each([
    ['is no JSON', { data: { json: () => JSON.parse('{') } }],
    ['has no title', { data: { json: () => ({ body: 'The old pier' }) } }],
    ['is null', { data: { json: () => null } }],
    ['is empty', { data: null }],
  ])('says only that there is one when it %s, and stays subscribed', async (_, event) => {
    await dispatch('push', event)

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(WITHOUT_TEXT, expect.not.objectContaining({ body: expect.anything() }))
    expect(unsubscribe).not.toHaveBeenCalled()
  })

  it.each([
    ['the sign-in was cleared', () => signIn.seed('auth', { id: 'current', epoch: 4, cleared: true })],
    ['there is no sign-in', () => { signIn = new FakeIndexedDb() }],
    ['another account is signed in', () => signedInAs('ove')],
    ['nobody knows who asked for it', () => { subscribed = new FakeIndexedDb() }],
  ])('keeps its text to itself when %s, and drops the subscription', async (_, change) => {
    change()
    await arrives(MESSAGE)

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(WITHOUT_TEXT, { icon: '/icons/notification.png', lang: 'en', tag: 'baander' })
    expect(unsubscribe).toHaveBeenCalledOnce()
    // Safari wants to see something, whatever becomes of the subscription.
    expect(showNotification.mock.invocationCallOrder[0]).toBeLessThan(unsubscribe.mock.invocationCallOrder[0]!)
    expect(locks.requests).toEqual([{ name: 'baander-push', outcome: 'granted' }])
  })

  it('leaves the subscription to a page that is changing it', async () => {
    signedInAs('ove')
    locks.hold('baander-push')
    await arrives(MESSAGE)

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(WITHOUT_TEXT, expect.anything())
    expect(unsubscribe).not.toHaveBeenCalled()
  })

  it('leaves the subscription of a sign-in that came while the message was shown', async () => {
    signIn.seed('auth', { id: 'current', epoch: 4, cleared: true })
    showNotification.mockImplementationOnce(async () => signedInAs('ghita'))
    await arrives(MESSAGE)

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(WITHOUT_TEXT, expect.anything())
    expect(unsubscribe).not.toHaveBeenCalled()
  })

  it('is shown without its text when the sign-in does not come in time', async () => {
    vi.useFakeTimers()
    storage = 'silent'
    const arrival = arrives(MESSAGE)
    await vi.advanceTimersByTimeAsync(3_000)
    await arrival

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(WITHOUT_TEXT, expect.anything())
    expect(unsubscribe).not.toHaveBeenCalled()
  })

  it('keeps its text to itself while the sign-in cannot be read, and stays subscribed', async () => {
    storage = 'broken'
    await arrives(MESSAGE)

    expect(showNotification).toHaveBeenCalledExactlyOnceWith(WITHOUT_TEXT, expect.anything())
    expect(unsubscribe).not.toHaveBeenCalled()
  })

  it('is shown although the browser does not drop the subscription', async () => {
    signedInAs('ove')
    unsubscribe.mockRejectedValue(new Error('Not now'))

    await expect(arrives(MESSAGE)).resolves.toBeUndefined()
    expect(showNotification).toHaveBeenCalledOnce()
  })
})

function addWindow(changes: Partial<FakeWindow> & { answers?: boolean } = {}): FakeWindow {
  const { answers = true, ...state } = changes
  const added: FakeWindow = {
    isControlled: true,
    visibilityState: 'visible',
    frameType: 'top-level',
    focus: vi.fn(async () => {}),
    postMessage: vi.fn((_: unknown, [port]: [MessagePort]) => {
      if (answers) port.postMessage({ type: 'SW_MESSAGE_OPENED' })
    }),
    ...state,
  }
  windows.push(added)
  return added
}

describe('a press on a push message', () => {
  it('goes to the message in the window that is seen, and focuses it once it has answered', async () => {
    const hidden = addWindow({ visibilityState: 'hidden' })
    const seen = addWindow()
    await pressed()

    expect(seen.postMessage).toHaveBeenCalledExactlyOnceWith(
      { type: 'SW_OPEN_MESSAGE', path: PATH, until: expect.any(Number) },
      [expect.anything()],
    )
    expect(seen.focus).toHaveBeenCalledOnce()
    expect(seen.postMessage.mock.invocationCallOrder[0]).toBeLessThan(seen.focus.mock.invocationCallOrder[0]!)
    expect(hidden.postMessage).not.toHaveBeenCalled()
    expect(openWindow).not.toHaveBeenCalled()
    expect(close).toHaveBeenCalledOnce()
  })

  it('finds a window that was loaded before the worker took the pages over', async () => {
    const early = addWindow({ isControlled: false })
    await pressed()

    expect(early.focus).toHaveBeenCalledOnce()
    expect(openWindow).not.toHaveBeenCalled()
  })

  it('takes a hidden window when there is no other', async () => {
    const hidden = addWindow({ visibilityState: 'hidden' })
    await pressed()

    expect(hidden.focus).toHaveBeenCalledOnce()
    expect(openWindow).not.toHaveBeenCalled()
  })

  it('leaves the pages of a book inside the reader alone', async () => {
    const page = addWindow({ frameType: 'nested' })
    const reader = addWindow({ visibilityState: 'hidden' })
    await pressed()

    expect(page.postMessage).not.toHaveBeenCalled()
    expect(reader.focus).toHaveBeenCalledOnce()
  })

  it('opens a window when none answers in time, and uses the one permission of the press for it', async () => {
    const silent = addWindow({ answers: false })
    const startedAt = Date.now()
    await pressed()

    expect(openWindow).toHaveBeenCalledExactlyOnceWith(PATH)
    expect(silent.focus).not.toHaveBeenCalled()
    // Firefox takes that permission away one second after the press.
    expect(Date.now() - startedAt).toBeLessThan(950)
    const [{ until }] = silent.postMessage.mock.calls[0] as [{ until: number }]
    // A timer can fire within the last millisecond that the clock has not counted yet.
    expect(until).toBeLessThanOrEqual(Date.now() + 1)
  })

  it('opens a window when there is none', async () => {
    await pressed()

    expect(openWindow).toHaveBeenCalledExactlyOnceWith(PATH)
  })

  it.each([[{ path: null }], [{ path: '/admin/security' }], [null]])('brings the app alone to the front for %j', async data => {
    await pressed(data)
    expect(openWindow).toHaveBeenCalledExactlyOnceWith('/')

    const open = addWindow()
    await pressed(data)
    expect(open.focus).toHaveBeenCalledOnce()
    expect(open.postMessage).not.toHaveBeenCalled()
    expect(openWindow).toHaveBeenCalledOnce()
  })
})
