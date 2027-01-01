/**
 * Stand-ins that keep the browsers of this suite away from a push service and from the desktop. Both are source text:
 * the page gets the first one before its own scripts, and the service worker has both in front of its code.
 */

/**
 * One subscription for page and worker, kept in IndexedDB, so that it works without a connection as the real one does.
 * A page sets `window.pushStandIn.hangs` to make the browser leave its calls without an answer.
 */
export const PUSH_STAND_IN = `{
  const inStore = (mode, work) => new Promise((resolve, reject) => {
    const open = indexedDB.open('push-stand-in', 1)
    open.onupgradeneeded = () => open.result.createObjectStore('push')
    open.onerror = () => reject(open.error)
    open.onsuccess = () => {
      const transaction = open.result.transaction('push', mode)
      const request = work(transaction.objectStore('push'))
      transaction.oncomplete = () => { open.result.close(); resolve(request.result) }
      transaction.onerror = () => { open.result.close(); reject(transaction.error) }
    }
  })
  const standIn = globalThis.pushStandIn = { hangs: false, asked: 0 }
  const answer = work => standIn.hangs ? new Promise(() => {}) : work()
  const subscriptionFrom = ({ endpoint, key }) => ({
    endpoint,
    options: { applicationServerKey: key.buffer, userVisibleOnly: true },
    toJSON: () => ({ endpoint, expirationTime: null, keys: { p256dh: 'p256dh', auth: 'auth' } }),
    unsubscribe: () => answer(async () => {
      await inStore('readwrite', store => store.delete('subscription'))
      return true
    }),
  })
  const pushManager = {
    getSubscription: () => answer(async () => {
      const stored = await inStore('readonly', store => store.get('subscription'))
      return stored ? subscriptionFrom(stored) : null
    }),
    subscribe: ({ applicationServerKey }) => answer(async () => {
      const stored = { endpoint: 'https://push.baander.app/' + crypto.randomUUID(), key: new Uint8Array(applicationServerKey) }
      await inStore('readwrite', store => store.put(stored, 'subscription'))
      return subscriptionFrom(stored)
    }),
  }
  // Playwright's WebKit has no push messages on every system, so nothing of the browser is assumed here.
  globalThis.PushManager ??= class PushManager {}
  Object.defineProperty(ServiceWorkerRegistration.prototype, 'pushManager', { configurable: true, get: () => pushManager })
}`

/** The permission as the page reads it. What the member answers stands in the storage of the page. */
export const PERMISSION_STAND_IN = `{
  const read = (name, missing) => localStorage.getItem(name) ?? missing
  class StandInNotification {
    static get permission() { return read('permission', 'default') }
    static async requestPermission() {
      pushStandIn.asked++
      localStorage.setItem('permission', read('answer', 'granted'))
      return StandInNotification.permission
    }
  }
  Object.defineProperty(globalThis, 'Notification', { configurable: true, value: StandInNotification })
  Object.defineProperty(navigator, 'permissions', { configurable: true, value: undefined })
}`

/**
 * Tells the fixture's server what the worker shows, and what it does with windows, for which a browser wants a real
 * press. A page sends `FIXTURE_PUSH` or `FIXTURE_PRESS` in the place of an arrival or a press.
 */
export const WORKER_STAND_IN = `{
  const tell = (path, body) => fetch('/fixture/' + path, { method: 'POST', body: JSON.stringify(body) })
  const { showNotification } = ServiceWorkerRegistration.prototype
  ServiceWorkerRegistration.prototype.showNotification = async function (title, options) {
    // Without the permission of the browser itself, which not every browser of the suite can give.
    await showNotification.call(this, title, options).catch(() => {})
    await tell('shown', { title, options })
  }
  WindowClient.prototype.focus = async function () {
    await tell('windows', { action: 'focus', address: new URL(this.url).pathname })
    return this
  }
  Clients.prototype.openWindow = async address => {
    await tell('windows', { action: 'open', address })
    return null
  }
  const raise = (type, details, cause) => {
    self.dispatchEvent(Object.assign(new Event(type), details, { waitUntil: work => cause.waitUntil(work) }))
  }
  self.addEventListener('message', event => {
    if (event.data?.type === 'FIXTURE_PUSH') {
      raise('push', { data: { json: () => JSON.parse(event.data.data) } }, event)
    }
    if (event.data?.type === 'FIXTURE_PRESS') {
      raise('notificationclick', { notification: { data: event.data.data, close() {} } }, event)
    }
  })
}`
