import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { LegacyStoredRecord } from '@/shared/crypto/auth-db'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { refusedWith } from '../../../../../tests/pages'
import { FakePush, installPush, keyBytes, serverKey } from '../../../../../tests/shared/push/push-fakes'

interface SignIn {
  isAuthenticated: boolean
  principalSessionId: string | null
  user: { publicId: string; emailVerifiedAt?: string | null } | null
}

const SIGNED_OUT: SignIn = { isAuthenticated: false, principalSessionId: null, user: null }

vi.mock('@/features/auth/stores/auth-store', async () => {
  const { create } = await import('zustand')
  return { useAuthStore: create(() => ({ isAuthenticated: false, principalSessionId: null, user: null })) }
})
const record = vi.hoisted(() => ({ stored: null as LegacyStoredRecord | null }))
vi.mock('@/shared/crypto/auth-db', () => ({
  loadStoredAuth: async () => record.stored,
  isClearedRecord: (stored: LegacyStoredRecord) => 'cleared' in stored,
}))
vi.mock('@/shared/api-client/gen/endpoints', () => ({
  getPushKey: vi.fn(),
  postPushSubscribe: vi.fn(),
  deletePushUnsubscribe: vi.fn(),
}))
vi.mock('@/shared/lib/logger', () => ({ createLogger: () => ({ warn: vi.fn() }) }))

import { useAuthStore } from '@/features/auth/stores/auth-store'
import { deletePushUnsubscribe, getPushKey, postPushSubscribe } from '@/shared/api-client/gen/endpoints'
import { startPushMessages, turnOffPushMessages, turnOnPushMessages, UnknownPushServiceError } from '../push-messages'
import { setPushWish, wantsPush } from '../push-wish'

const readKey = vi.mocked(getPushKey)
const register = vi.mocked(postPushSubscribe)
const unregister = vi.mocked(deletePushUnsubscribe)

let push: FakePush
let uninstall: () => void
let stop = () => {}
let signIns = 0

function signIn(publicId: string, user: Partial<NonNullable<SignIn['user']>> = {}) {
  const principalSessionId = `principal:${++signIns}`
  synchronizeOwnership(principalSessionId)
  useAuthStore.setState({ isAuthenticated: true, principalSessionId, user: { publicId, ...user } } as never)
}

function signOut() {
  synchronizeOwnership(null)
  useAuthStore.setState(SIGNED_OUT as never)
}

/** Starts the app, and waits until its first comparison is over. */
async function startApp() {
  stop = startPushMessages()
  await settled()
}

async function settled() {
  await vi.waitFor(() => expect(push.locks.requests.every(({ outcome }) => outcome !== 'pending')).toBe(true))
  await vi.waitFor(() => expect(push.locks.isHeld()).toBe(false))
}

const registered = () => register.mock.calls.map(([{ endpoint }]) => endpoint)

beforeEach(() => {
  vi.clearAllMocks()
  record.stored = null
  push = new FakePush()
  uninstall = installPush(push)
  readKey.mockResolvedValue({ data: { publicKey: serverKey(1) } })
  register.mockResolvedValue({ status: 'subscribed' })
  unregister.mockResolvedValue(undefined)
  signIn('ghita')
})

afterEach(() => {
  stop()
  stop = () => {}
  vi.useRealTimers()
  uninstall()
  signOut()
  localStorage.clear()
})

describe('turning push messages on', () => {
  it('subscribes with the key of the server and registers', async () => {
    await turnOnPushMessages('ghita')

    expect(push.subscribe).toHaveBeenCalledExactlyOnceWith({ userVisibleOnly: true, applicationServerKey: keyBytes(1) })
    expect(register).toHaveBeenCalledExactlyOnceWith({
      endpoint: push.subscription!.endpoint,
      keys: { p256dh: 'p256dh', auth: 'auth' },
      contentEncoding: 'aes128gcm',
      applicationServerKey: serverKey(1),
    })
    expect(push.account).toBe('ghita')
    expect(wantsPush('ghita')).toBe(true)
  })

  it('does nothing for an account that has signed out while the question for the permission was open', async () => {
    signIn('ove')
    await turnOnPushMessages('ghita')

    expect(wantsPush('ghita')).toBe(false)
    expect(readKey).not.toHaveBeenCalled()
  })

  it('fails at once without a connection', async () => {
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValueOnce(false)

    await expect(turnOnPushMessages('ghita')).rejects.toThrow('There is no connection')
    expect(wantsPush('ghita')).toBe(false)
    expect(push.subscribe).not.toHaveBeenCalled()
  })

  it('drops what another account has left before the worker takes messages for this one', async () => {
    const left = push.seed('ove')
    left.unsubscribe.mockImplementation(async () => {
      expect(push.account).toBe('ove')
      push.subscription = null
      return true
    })
    push.subscribe.mockImplementationOnce(async () => {
      expect(push.account).toBe('ghita')
      return push.seed(null)
    })
    await turnOnPushMessages('ghita')

    expect(left.unsubscribe).toHaveBeenCalledOnce()
    expect(registered()).toEqual([push.subscription!.endpoint])
  })

  it('takes a new subscription, with the key that the server has by then, when it refuses the first as outdated', async () => {
    register.mockImplementationOnce(async () => {
      readKey.mockResolvedValue({ data: { publicKey: serverKey(2) } })
      throw refusedWith(409, 'Subscription could not be registered.')
    })
    await turnOnPushMessages('ghita')

    expect(register.mock.calls.map(([{ applicationServerKey }]) => applicationServerKey)).toEqual([serverKey(1), serverKey(2)])
    expect(new Set(registered())).toHaveProperty('size', 2)
    expect(push.subscribe).toHaveBeenLastCalledWith({ userVisibleOnly: true, applicationServerKey: keyBytes(2) })
    expect(registered().at(-1)).toBe(push.subscription!.endpoint)
    expect(wantsPush('ghita')).toBe(true)
  })

  it.each([
    ['the server does not know the push service', refusedWith(422, 'Endpoint domain is not a known push service.'), true],
    ['the server fails', refusedWith(503, 'Not now'), false],
  ])('leaves nothing behind when %s', async (_, refusal, isUnknownService) => {
    register.mockRejectedValue(refusal)
    const failure = await turnOnPushMessages('ghita').catch((error: unknown) => error)

    expect(failure instanceof UnknownPushServiceError).toBe(isUnknownService)
    expect(failure).toBeInstanceOf(Error)
    expect(wantsPush('ghita')).toBe(false)
    expect(push.subscription).toBeNull()
    expect(push.account).toBeNull()
  })

  it('takes a 422 that names fields for a failure, not for an unknown service', async () => {
    const refusal = refusedWith(422, 'Invalid subscription data.')
    Object.assign(refusal.response!.data as object, { error: { details: { endpoint: 'Too long' } } })
    register.mockRejectedValue(refusal)

    await expect(turnOnPushMessages('ghita')).rejects.toBe(refusal)
  })

  it.each([
    ['its key', () => readKey.mockReturnValue(new Promise(() => {}))],
    ['a registration', () => register.mockReturnValue(new Promise(() => {}))],
  ])('does not keep the other tabs waiting for a server that never answers %s', async (_, hang) => {
    vi.useFakeTimers()
    hang()
    const failure = turnOnPushMessages('ghita').catch((error: unknown) => error)
    await vi.advanceTimersByTimeAsync(30_000)

    expect(await failure).toBeInstanceOf(Error)
    expect(push.locks.isHeld()).toBe(false)
  })

  it('does not keep them waiting for a database that no longer takes the account', async () => {
    vi.useFakeTimers()
    const open = vi.fn(() => ({})).mockImplementationOnce(() => push.stored.open())
    vi.stubGlobal('indexedDB', { open })
    const failure = turnOnPushMessages('ghita').catch((error: unknown) => error)
    await vi.advanceTimersByTimeAsync(3_000)
    expect(push.subscribe).not.toHaveBeenCalled()
    // Giving the wish up reads the record once more, which has its own time.
    await vi.advanceTimersByTimeAsync(3_000)

    expect(await failure).toBeInstanceOf(Error)
    expect(push.locks.isHeld()).toBe(false)
  })

  it('fails when the second subscription is refused as well', async () => {
    register.mockRejectedValue(refusedWith(409, 'Subscription could not be registered.'))

    await expect(turnOnPushMessages('ghita')).rejects.toThrow()
    expect(register).toHaveBeenCalledTimes(2)
    expect(push.subscription).toBeNull()
  })
})

describe('turning push messages off', () => {
  beforeEach(async () => {
    await turnOnPushMessages('ghita')
  })

  it('ends them in the browser and on the server', async () => {
    const { endpoint } = push.subscription!
    await turnOffPushMessages('ghita')

    expect(push.subscription).toBeNull()
    expect(push.account).toBeNull()
    expect(unregister).toHaveBeenCalledExactlyOnceWith({ endpoint })
    expect(wantsPush('ghita')).toBe(false)
  })

  it.each([
    ['the server', () => unregister.mockRejectedValue(refusedWith(503, 'Not now'))],
    ['the browser', () => push.subscription!.unsubscribe.mockRejectedValue(new Error('Refused'))],
  ])('is done when %s alone fails', async (_, fail) => {
    fail()
    await expect(turnOffPushMessages('ghita')).resolves.toBeUndefined()

    expect(wantsPush('ghita')).toBe(false)
  })

  it('leaves them on when both fail', async () => {
    unregister.mockRejectedValue(refusedWith(503, 'Not now'))
    push.subscription!.unsubscribe.mockRejectedValue(new Error('Refused'))

    await expect(turnOffPushMessages('ghita')).rejects.toThrow()
    expect(wantsPush('ghita')).toBe(true)
  })
})

describe('the comparison', () => {
  it('registers the same subscription at the start, because it belongs to the present sign-in', async () => {
    setPushWish('ghita', true)
    const { endpoint } = push.seed('ghita')
    await startApp()

    expect(registered()).toEqual([endpoint])
    expect(push.subscribe).not.toHaveBeenCalled()
  })

  it('asks neither the server nor the push part of the browser for an account without the wish', async () => {
    await startApp()

    expect(readKey).not.toHaveBeenCalled()
    expect(push.getSubscription).not.toHaveBeenCalled()
    expect(push.requestPermission).not.toHaveBeenCalled()
  })

  it.each(['default', 'denied'] as const)('never asks for a permission that is "%s"', async permission => {
    setPushWish('ghita', true)
    push.permission = permission
    await startApp()

    expect(push.requestPermission).not.toHaveBeenCalled()
    expect(push.subscribe).not.toHaveBeenCalled()
    expect(wantsPush('ghita')).toBe(true)
  })

  it('subscribes again when the server has another key', async () => {
    setPushWish('ghita', true)
    const old = push.seed('ghita', 7)
    await startApp()

    expect(old.unsubscribe).toHaveBeenCalledOnce()
    expect(push.subscribe).toHaveBeenCalledExactlyOnceWith({ userVisibleOnly: true, applicationServerKey: keyBytes(1) })
    expect(registered()).toEqual([push.subscription!.endpoint])
  })

  it('subscribes again when the browser has lost the subscription', async () => {
    setPushWish('ghita', true)
    await startApp()

    expect(registered()).toEqual([push.subscription!.endpoint])
  })

  it('leaves the subscription alone while the server sends no push messages', async () => {
    setPushWish('ghita', true)
    const kept = push.seed('ghita')
    readKey.mockResolvedValue({ data: { publicKey: null } })
    await startApp()

    expect(kept.unsubscribe).not.toHaveBeenCalled()
    expect(register).not.toHaveBeenCalled()
    expect(wantsPush('ghita')).toBe(true)
  })

  it('gives the wish up when the server no longer knows the push service', async () => {
    setPushWish('ghita', true)
    register.mockRejectedValue(refusedWith(422, 'Endpoint domain is not a known push service.'))
    await startApp()

    await vi.waitFor(() => expect(wantsPush('ghita')).toBe(false))
    await vi.waitFor(() => expect(push.subscription).toBeNull())
  })

  it('subscribes again after the same account has signed in again, without a press', async () => {
    setPushWish('ghita', true)
    await startApp()
    signOut()
    push.subscription = null
    signIn('ghita')
    await vi.waitFor(() => expect(register).toHaveBeenCalledTimes(2))

    expect(push.requestPermission).not.toHaveBeenCalled()
    expect(registered().at(-1)).toBe(push.subscription!.endpoint)
  })

  it('drops the subscription of another account, and takes a new one for an account that wants it', async () => {
    const ofOve = push.seed('ove')
    await startApp()
    expect(ofOve.unsubscribe).toHaveBeenCalledOnce()
    expect(push.subscription).toBeNull()
    expect(register).not.toHaveBeenCalled()

    setPushWish('mette', true)
    const left = push.seed('ove')
    signIn('mette')
    await vi.waitFor(() => expect(register).toHaveBeenCalledOnce())
    expect(left.unsubscribe).toHaveBeenCalledOnce()
    expect(registered()).not.toContain(left.endpoint)
    expect(push.account).toBe('mette')
  })

  it('registers no address for a sign-in that ended while the browser subscribed, and drops it with the next comparison', async () => {
    setPushWish('ghita', true)
    push.subscribe.mockImplementationOnce(async () => {
      signOut()
      return push.seed(null)
    })
    await startApp()
    const left = push.subscription!
    expect(register).not.toHaveBeenCalled()

    signIn('ove')
    await vi.waitFor(() => expect(left.unsubscribe).toHaveBeenCalledOnce())
    await vi.waitFor(() => expect(push.account).toBeNull())
  })

  it('takes no address for a sign-in that ended before the browser subscribed', async () => {
    setPushWish('ghita', true)
    readKey.mockImplementation(async () => {
      signOut()
      return { data: { publicKey: serverKey(1) } }
    })
    await startApp()

    expect(push.subscribe).not.toHaveBeenCalled()
    expect(push.account).toBeNull()
  })

  it.each([
    ['tells it', (permission: NotificationPermission) => push.setPermission(permission)],
    ['tells it only when the page is seen again', (permission: NotificationPermission) => {
      push.permission = permission
      document.dispatchEvent(new Event('visibilitychange'))
    }],
  ])('subscribes again once a blocked permission is given back, when the browser %s', async (_, change) => {
    setPushWish('ghita', true)
    await startApp()
    expect(register).toHaveBeenCalledOnce()
    change('denied')
    push.subscription = null
    await settled()
    expect(register).toHaveBeenCalledOnce()

    change('granted')
    await vi.waitFor(() => expect(register).toHaveBeenCalledTimes(2))
    expect(registered().at(-1)).toBe(push.subscription!.endpoint)
    change('granted')
    await settled()
    expect(register).toHaveBeenCalledTimes(2)
  })

  it('no longer watches the permission once it is stopped', async () => {
    setPushWish('ghita', true)
    push.permission = 'denied'
    await startApp()
    stop()
    push.setPermission('granted')
    await settled()

    expect(register).not.toHaveBeenCalled()
  })

  it('drops what a sign-in that ended elsewhere has left, unless another tab is signed in', async () => {
    signOut()
    record.stored = { epoch: 3 } as LegacyStoredRecord
    const left = push.seed('ghita')
    await startApp()
    expect(left.unsubscribe).not.toHaveBeenCalled()
    stop()

    record.stored = { epoch: 4, cleared: true }
    await startApp()
    expect(left.unsubscribe).toHaveBeenCalledOnce()
  })

  it('waits until the account has confirmed its address', async () => {
    setPushWish('ghita', true)
    const kept = push.seed('ghita')
    signIn('ghita', { emailVerifiedAt: null })
    await startApp()
    expect(readKey).not.toHaveBeenCalled()
    expect(kept.unsubscribe).not.toHaveBeenCalled()

    useAuthStore.setState({ user: { publicId: 'ghita', emailVerifiedAt: '2027-01-01T12:00:00Z' } } as never)
    await vi.waitFor(() => expect(registered()).toEqual([kept.endpoint]))
  })

  it('comes again when the page is seen an hour later, and sooner after a failure', async () => {
    vi.useFakeTimers()
    const seen = async (minutes: number) => {
      await vi.advanceTimersByTimeAsync(minutes * 60_000)
      document.dispatchEvent(new Event('visibilitychange'))
      await vi.advanceTimersByTimeAsync(0)
      return register.mock.calls.length
    }
    setPushWish('ghita', true)
    stop = startPushMessages()
    await vi.advanceTimersByTimeAsync(0)
    expect(register).toHaveBeenCalledTimes(1)

    expect(await seen(59)).toBe(1)
    register.mockRejectedValueOnce(refusedWith(503, 'Not now'))
    expect(await seen(1)).toBe(2)
    expect(await seen(1)).toBe(3)
    expect(await seen(1)).toBe(3)
  })
})
