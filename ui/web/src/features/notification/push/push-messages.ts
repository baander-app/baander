import { selectAwaitsVerification } from '@/features/auth/stores/auth-selectors'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { deletePushUnsubscribe, getPushKey } from '@/shared/api-client/gen/endpoints'
import { isClearedRecord, loadStoredAuth } from '@/shared/crypto/auth-db'
import { createLogger } from '@/shared/lib/logger'
import { within } from '@/shared/utils/time-limit'
import { assertCurrentOwnership, capturePrincipal, type OwnershipStamp } from '@/shared/live/ownership'
import { registerSubscription, type RegistrationRefusal } from '../api/push-api'
import { currentPermission, subscribeToPermission } from './push-permission'
import { currentSubscription, drop, endSubscription, subscribe, withPushLock } from './push-subscription'
import { pushSupport } from './push-support'
import { setPushWish, wantsPush } from './push-wish'
import { forgetSubscribedAccount, readSubscribedAccount, rememberSubscribedAccount } from './subscribed-account'

const COMPARE_AFTER_MS = 60 * 60 * 1_000
/** A request without an end would keep the lock, and with it every other change in this browser. */
const SERVER_LIMIT_MS = 30_000
const STORE_LIMIT_MS = 3_000

const logger = createLogger('PushMessages')

/** The server does not send to the push service of this browser. */
export class UnknownPushServiceError extends Error {
  constructor() {
    super('The server does not know the push service of this browser')
    this.name = 'UnknownPushServiceError'
  }
}

/** Push messages are turned off on the server. */
export class PushTurnedOffError extends Error {
  constructor() {
    super('The server sends no push messages')
    this.name = 'PushTurnedOffError'
  }
}

function decodeKey(key: string): Uint8Array<ArrayBuffer> {
  return Uint8Array.from(atob(key.replace(/-/g, '+').replace(/_/g, '/')), character => character.charCodeAt(0))
}

function usesKey(subscription: PushSubscription, key: Uint8Array): boolean {
  const { applicationServerKey } = subscription.options
  if (!applicationServerKey) return false
  const used = new Uint8Array(applicationServerKey)

  return used.length === key.length && used.every((byte, index) => byte === key[index])
}

function signedInAccount(): string | null {
  const { isAuthenticated, user } = useAuthStore.getState()

  return isAuthenticated ? user?.publicId ?? null : null
}

/** Whether any tab is signed in: this one learns of another's sign-in a moment later. */
async function isBrowserSignedIn(): Promise<boolean> {
  const record = await within(STORE_LIMIT_MS, loadStoredAuth())

  return record !== null && !isClearedRecord(record)
}

/**
 * Registers `account` under the present sign-in, with the browser's subscription when `mayKeep` allows it and it has the
 * server's present key, and otherwise with a new one.
 */
async function registerAccount(account: string, mayKeep: boolean, owner: OwnershipStamp): Promise<RegistrationRefusal | null> {
  const { data: { publicKey } } = await within(SERVER_LIMIT_MS, getPushKey())
  if (publicKey === null) throw new PushTurnedOffError()
  const key = decodeKey(publicKey)
  let subscription = await currentSubscription()
  if (subscription && !(mayKeep && usesKey(subscription, key))) {
    await drop(subscription)
    subscription = null
  }
  if (!subscription) {
    assertCurrentOwnership(owner)
    // Before anything can arrive: the worker shows a text only to the account in this record.
    await rememberSubscribedAccount(account)
    subscription = await subscribe(key)
    assertCurrentOwnership(owner)
  }

  return within(SERVER_LIMIT_MS, registerSubscription(subscription, publicKey))
}

/** Subscribes `account`. The caller holds the lock. */
async function subscribeAccount(account: string, isOwn: boolean): Promise<void> {
  const owner = capturePrincipal()
  let refusal = await registerAccount(account, isOwn, owner)
  // The server holds the address for another account, or has replaced its key meanwhile. Once is enough for either.
  if (refusal === 'outdated') refusal = await registerAccount(account, false, owner)
  if (refusal === 'unknown-service') throw new UnknownPushServiceError()
  if (refusal !== null) throw new Error('The server refused a new subscription as well')
}

/**
 * Brings the browser's subscription in line with the wish of the signed-in account. It registers the subscription
 * also when nothing has changed, because a subscription belongs to the sign-in that registered it last.
 */
export function alignPushMessages(): Promise<void> {
  return withPushLock(async () => {
    const account = signedInAccount()
    const subscribed = await readSubscribedAccount()
    // `subscribe()` would ask for a permission that nobody has given yet.
    const isWanted = account !== null && wantsPush(account) && currentPermission() === 'granted'
    // The server refuses an account that has to confirm its address. What it has here waits with it.
    if (isWanted && !selectAwaitsVerification(useAuthStore.getState())) {
      await subscribeAccount(account, subscribed === account)
      return
    }
    if (subscribed === null || (isWanted && subscribed === account)) return
    if (account === null && await isBrowserSignedIn()) return
    await endSubscription()
  })
}

/** Forgets a wish that could not be met, with what the attempt left in the browser. */
async function giveUp(account: string): Promise<void> {
  setPushWish(account, false)
  await alignPushMessages().catch(error => {
    logger.warn('The subscription of a failed attempt stays in the browser:', error)
  })
}

/** Turns push messages on for the signed-in `account`, once the member has given the permission. */
export async function turnOnPushMessages(account: string): Promise<void> {
  // The question for the permission can stand longer than the sign-in.
  if (signedInAccount() !== account) return
  // Requests wait for a lost connection, and the member would wait with them.
  if (!navigator.onLine) throw new Error('There is no connection')
  setPushWish(account, true)
  try {
    await alignPushMessages()
  } catch (error) {
    await giveUp(account)
    throw error
  }
}

/** Turns them off. Either the browser or the server is enough to end the messages, so it fails only when both do. */
export async function turnOffPushMessages(account: string): Promise<void> {
  setPushWish(account, false)
  try {
    await withPushLock(async () => {
      const subscription = await currentSubscription()
      if (subscription === null) return forgetSubscribedAccount()
      const removal = within(SERVER_LIMIT_MS, deletePushUnsubscribe({ endpoint: subscription.endpoint }))
      removal.catch(error => {
        logger.warn('The server still has the subscription, and removes it with the next message:', error)
      })
      await drop(subscription).catch(() => removal)
      await forgetSubscribedAccount()
    })
  } catch (error) {
    setPushWish(account, true)
    throw error
  }
}

/**
 * Compares wish, permission, key and subscription when the app starts, after each sign-in, once the account has
 * confirmed its address or the member has given the permission again, and when the page is seen again an hour after the
 * last time. The returned function ends that.
 */
export function startPushMessages(): () => void {
  if (pushSupport() !== 'supported') return () => {}
  let comparedAt = Number.NEGATIVE_INFINITY

  const compare = () => {
    const account = signedInAccount()
    alignPushMessages()
      .catch(error => {
        if (error instanceof PushTurnedOffError) return
        if (error instanceof UnknownPushServiceError && account !== null) return giveUp(account)
        throw error
      })
      .then(() => {
        comparedAt = Date.now()
      }, error => {
        logger.warn('The push subscription could not be compared:', error)
      })
  }
  const unsubscribe = useAuthStore.subscribe((state, previous) => {
    const isNewSignIn = state.principalSessionId !== null && state.principalSessionId !== previous.principalSessionId
    const isConfirmed = selectAwaitsVerification(previous) && state.isAuthenticated && !selectAwaitsVerification(state)
    if (isNewSignIn || isConfirmed) compare()
  })
  const onVisibilityChange = () => {
    if (document.visibilityState === 'visible' && Date.now() - comparedAt >= COMPARE_AFTER_MS) compare()
  }
  document.addEventListener('visibilitychange', onVisibilityChange)
  let permission = currentPermission()
  const unsubscribePermission = subscribeToPermission(() => {
    const before = permission
    permission = currentPermission()
    if (permission === 'granted' && before !== 'granted') compare()
  })
  compare()

  return () => {
    unsubscribe()
    unsubscribePermission()
    document.removeEventListener('visibilitychange', onVisibilityChange)
  }
}
