import { vi } from 'vitest'
import { FakeIndexedDb, FakeLockManager, installLocks } from '../auth/auth-fakes'

/** A call of the browser that never answers, as Playwright's WebKit does for `getSubscription()`. */
export const never = () => new Promise<never>(() => {})

/** The bytes of a public key, which all are `seed`, and the same key as the server names it. */
export const keyBytes = (seed: number) => new Uint8Array(65).fill(seed)
export const serverKey = (seed: number) => btoa(String.fromCharCode(...keyBytes(seed)))
  .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')

export class FakeSubscription {
  readonly endpoint: string
  readonly options: { applicationServerKey: ArrayBuffer }
  readonly unsubscribe = vi.fn(async () => {
    this.push.subscription = null
    return true
  })

  private readonly push: FakePush

  constructor(push: FakePush, endpoint: string, key: Uint8Array<ArrayBuffer>) {
    this.push = push
    this.endpoint = endpoint
    this.options = { applicationServerKey: key.slice().buffer }
  }

  toJSON() {
    return { endpoint: this.endpoint, keys: { p256dh: 'p256dh', auth: 'auth' } }
  }
}

/** The push part of a browser: one subscription at a time, the permission, and where the worker reads its account. */
export class FakePush {
  subscription: FakeSubscription | null = null
  permission: NotificationPermission = 'granted'
  /** What the member answers when the browser asks. */
  answer: NotificationPermission = 'granted'
  readonly stored = new FakeIndexedDb()
  /** What the browser still shows. */
  readonly shown: { close: ReturnType<typeof vi.fn> }[] = []
  readonly getNotifications = vi.fn(async () => this.shown)
  readonly permissionStatus = new EventTarget()
  readonly locks = new FakeLockManager()
  private count = 0

  readonly requestPermission = vi.fn(async () => {
    this.permission = this.answer
    return this.permission
  })

  readonly getSubscription = vi.fn(async (): Promise<FakeSubscription | null> => this.subscription)

  readonly subscribe = vi.fn(async ({ applicationServerKey }: { applicationServerKey: Uint8Array<ArrayBuffer> }) => {
    this.subscription ??= new FakeSubscription(this, `https://push.baander.app/${++this.count}`, applicationServerKey)
    return this.subscription
  })

  /** Leaves the browser with a subscription of an earlier page. */
  seed(account: string | null, key = 1): FakeSubscription {
    this.subscription = new FakeSubscription(this, `https://push.baander.app/${++this.count}`, keyBytes(key))
    if (account !== null) this.stored.seed('push', { id: 'subscribed-account', account })
    return this.subscription
  }

  /** Changes the permission as a member does in the settings of the browser. */
  setPermission(permission: NotificationPermission) {
    this.permission = permission
    this.permissionStatus.dispatchEvent(new Event('change'))
  }

  get account(): unknown {
    return this.stored.records('push').get('subscribed-account')?.account ?? null
  }
}

/** Gives the page a browser with push messages. The returned function takes it away again. */
export function installPush(push: FakePush): () => void {
  const registration = { pushManager: push, getNotifications: push.getNotifications }
  const restoreLocks = installLocks(push.locks)
  Object.defineProperty(navigator, 'serviceWorker', {
    configurable: true,
    value: { ready: Promise.resolve(registration), getRegistration: async () => registration },
  })
  Object.defineProperty(navigator, 'permissions', { configurable: true, value: { query: async () => push.permissionStatus } })
  Object.defineProperty(window, 'isSecureContext', { configurable: true, value: true })
  vi.stubGlobal('PushManager', class {})
  vi.stubGlobal('Notification', {
    get permission() { return push.permission },
    requestPermission: push.requestPermission,
  })
  vi.stubGlobal('indexedDB', { open: () => push.stored.open() })

  return () => {
    restoreLocks()
    vi.unstubAllGlobals()
    Reflect.deleteProperty(navigator, 'serviceWorker')
    Reflect.deleteProperty(navigator, 'permissions')
    Reflect.deleteProperty(window, 'isSecureContext')
  }
}
