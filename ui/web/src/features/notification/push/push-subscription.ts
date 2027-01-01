/**
 * The browser's side of push messages: its one subscription, and the account that it is for.
 *
 * Some browsers never answer `getSubscription()`, `subscribe()` or `unsubscribe()`, so each has a time limit.
 * Playwright's WebKit even breaks at the first of them, so the app calls none before a member has asked for push
 * messages here. This module talks to no server; signing out uses it, also without a connection.
 */

import { createLogger } from '@/shared/lib/logger'
import { within } from '@/shared/utils/time-limit'
import { PUSH_LOCK } from './push-lock'
import { pushSupport } from './push-support'
import { wantsPush } from './push-wish'
import { forgetSubscribedAccount, readSubscribedAccount } from './subscribed-account'

const ANSWER_LIMIT_MS = 5_000
/** The browser asks its push service, and after a start it first connects to it. */
const SUBSCRIBE_LIMIT_MS = 20_000
/** How long signing out waits at most for the browser. */
export const SIGN_OUT_LIMIT_MS = 1_000

const logger = createLogger('PushSubscription')

/** One change at a time in all tabs: `unsubscribe()` ends whatever subscription the browser has by then. */
export function withPushLock<T>(work: () => Promise<T>): Promise<T> {
  return navigator.locks ? navigator.locks.request(PUSH_LOCK, work) : work()
}

export async function currentSubscription(): Promise<PushSubscription | null> {
  const registration = await within(ANSWER_LIMIT_MS, navigator.serviceWorker.getRegistration())

  return registration ? within(ANSWER_LIMIT_MS, registration.pushManager.getSubscription()) : null
}

export async function subscribe(serverKey: Uint8Array<ArrayBuffer>): Promise<PushSubscription> {
  // Chromium refuses to subscribe until the worker is active.
  const { pushManager } = await within(ANSWER_LIMIT_MS, navigator.serviceWorker.ready)

  return within(SUBSCRIBE_LIMIT_MS, pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: serverKey }))
}

export async function drop(subscription: PushSubscription): Promise<void> {
  await within(ANSWER_LIMIT_MS, subscription.unsubscribe())
}

/** Drops the subscription, and then forgets whom it was for: a later comparison ends what this one could not. */
export async function endSubscription(): Promise<void> {
  const subscription = await currentSubscription()
  if (subscription) await drop(subscription)
  await forgetSubscribedAccount()
}

/** Whether this browser may have a subscription: unless it says that it never had any. */
function mayBeSubscribed(): Promise<boolean> {
  return readSubscribedAccount().then(account => account !== null, () => true)
}

/** Takes back what the browser still shows, which names shows and hosts to whoever sits there next. */
async function closeShownMessages(): Promise<void> {
  const registration = await within(ANSWER_LIMIT_MS, navigator.serviceWorker.getRegistration())
  const shown = registration ? await within(ANSWER_LIMIT_MS, registration.getNotifications()) : []
  shown.forEach(message => message.close())
}

/**
 * Ends the subscription of a browser whose sign-in is over, and closes the messages that it still shows. Settles within
 * SIGN_OUT_LIMIT_MS, and at once for an account that wants no push messages here; the work goes on behind it. Never
 * rejects.
 */
export async function endPushOnSignOut(account: string | null): Promise<void> {
  if (pushSupport() !== 'supported') return
  const closed = closeShownMessages().catch(error => {
    logger.warn('The messages on the screen were not closed while signing out:', error)
  })
  const ended = withPushLock(async () => {
    if (await mayBeSubscribed()) await endSubscription()
  }).catch(error => {
    logger.warn('The push subscription was not dropped while signing out:', error)
  })
  if (!wantsPush(account)) return
  await within(SIGN_OUT_LIMIT_MS, Promise.all([closed, ended])).catch(() => {
    logger.warn('The browser has not ended its push messages yet; signing out goes on')
  })
}
