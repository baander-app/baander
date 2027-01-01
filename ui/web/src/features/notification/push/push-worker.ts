/// <reference lib="webworker" />

import { isClearedRecord, loadStoredAuth } from '@/shared/crypto/auth-db'
import { within } from '@/shared/utils/time-limit'
import { messagePath } from './message-address'
import { readSubscribedAccount } from './subscribed-account'
import type { OpenMessageReply, OpenMessageRequest } from './worker-messages'

declare const self: ServiceWorkerGlobalScope

const ICON = '/icons/notification.png'
const LANGUAGE = 'en'
const TITLE_WITHOUT_TEXT = 'New notification in Bånder'
const READ_LIMIT_MS = 3_000
const DROP_LIMIT_MS = 5_000
/** Firefox lets a pressed message open a window for one second, so the answer has to come before that. */
const CONFIRM_LIMIT_MS = 700

interface Message {
  title: string
  body: string
  path: string | null
}

/** What the browser read itself from a message in the declarative form. Such an event has no `data`. */
interface DeclaredMessage {
  title: string
  body: string
  navigate?: string
}

type PushEventOfMessage = PushEvent & { readonly notification?: DeclaredMessage | null }

function messageFrom(title: unknown, body: unknown, address: unknown): Message | null {
  if (typeof title !== 'string' || title === '') return null

  return {
    title,
    body: typeof body === 'string' ? body : '',
    path: messagePath(address, self.location.origin),
  }
}

function readMessage({ data, notification }: PushEventOfMessage): Message | null {
  if (!data) return notification ? messageFrom(notification.title, notification.body, notification.navigate) : null
  try {
    const { title, body, url } = data.json() as Record<string, unknown>

    return messageFrom(title, body, url)
  } catch {
    return null
  }
}

type Reader = 'subscriber' | 'somebody-else' | 'unknown'

/** Who is signed in now, compared with the account that asked for push messages in this browser. */
async function currentReader(): Promise<Reader> {
  try {
    const [signIn, account] = await within(READ_LIMIT_MS, Promise.all([loadStoredAuth(), readSubscribedAccount()]))
    if (signIn === null || isClearedRecord(signIn)) return 'somebody-else'

    return signIn.user.publicId === account ? 'subscriber' : 'somebody-else'
  } catch {
    return 'unknown'
  }
}

function showMessage(message: Message | null): Promise<void> {
  if (message === null) {
    return self.registration.showNotification(TITLE_WITHOUT_TEXT, { icon: ICON, lang: LANGUAGE, tag: 'baander' })
  }
  const { title, body, path } = message

  return self.registration.showNotification(title, {
    body,
    icon: ICON,
    lang: LANGUAGE,
    data: { path },
    // A message that arrives twice replaces itself.
    ...(path === null ? {} : { tag: path }),
  })
}

async function dropSubscription(): Promise<void> {
  const subscription = await self.registration.pushManager.getSubscription()
  await subscription?.unsubscribe()
}

/** Shows something for every event: Safari takes the permission from a site that stays silent. */
async function receive(event: PushEventOfMessage): Promise<void> {
  const reader = await currentReader()
  await showMessage(reader === 'subscriber' ? readMessage(event) : null)
  if (reader === 'somebody-else') await within(DROP_LIMIT_MS, dropSubscription()).catch(() => {})
}

async function nearestWindow(): Promise<WindowClient | undefined> {
  const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
  // The pages of a book are windows of this origin too, inside the reader.
  const pages = windows.filter(({ frameType }) => frameType !== 'nested')

  return pages.find(({ visibilityState }) => visibilityState === 'visible') ?? pages[0]
}

function opensMessage(page: WindowClient, path: string): Promise<boolean> {
  return new Promise(resolve => {
    const { port1: answers, port2: replyPort } = new MessageChannel()
    const finish = (isOpened: boolean) => {
      clearTimeout(timer)
      answers.close()
      resolve(isOpened)
    }
    const timer = setTimeout(() => finish(false), CONFIRM_LIMIT_MS)
    answers.onmessage = ({ data }: MessageEvent<OpenMessageReply>) => finish(data?.type === 'SW_MESSAGE_OPENED')
    const request: OpenMessageRequest = { type: 'SW_OPEN_MESSAGE', path, until: Date.now() + CONFIRM_LIMIT_MS }
    page.postMessage(request, [replyPort])
  })
}

/** Chromium allows one `focus()` or one `openWindow()` for a press, so a window is focused only once it has answered. */
async function openMessage(path: string | null): Promise<void> {
  const page = await nearestWindow()
  if (page && (path === null || await opensMessage(page, path))) {
    await page.focus()
    return
  }
  await self.clients.openWindow(path ?? '/')
}

self.addEventListener('push', event => {
  event.waitUntil(receive(event))
})

self.addEventListener('notificationclick', event => {
  event.notification.close()
  const { path } = (event.notification.data ?? {}) as { path?: unknown }
  event.waitUntil(openMessage(messagePath(path, self.location.origin)))
})
