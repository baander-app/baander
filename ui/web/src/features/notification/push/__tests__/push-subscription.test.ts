import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { FakePush, installPush, never } from '../../../../../tests/shared/push/push-fakes'
import { endPushOnSignOut, SIGN_OUT_LIMIT_MS } from '../push-subscription'
import { setPushWish, wantsPush } from '../push-wish'

vi.mock('@/shared/lib/logger', () => ({ createLogger: () => ({ warn: vi.fn() }) }))

let push: FakePush
let uninstall: () => void

beforeEach(() => {
  push = new FakePush()
  uninstall = installPush(push)
  setPushWish('ghita', true)
})

afterEach(() => {
  vi.useRealTimers()
  uninstall()
  localStorage.clear()
})

describe('signing out', () => {
  it('drops the subscription and forgets whom it was for, and keeps the wish for the next sign-in', async () => {
    const subscription = push.seed('ghita')
    await endPushOnSignOut('ghita')

    expect(subscription.unsubscribe).toHaveBeenCalledOnce()
    expect(push.subscription).toBeNull()
    expect(push.account).toBeNull()
    expect(wantsPush('ghita')).toBe(true)
  })

  it.each([
    ['does not say what it has', () => { push.getSubscription.mockImplementation(never) }],
    ['does not finish dropping it', () => { push.subscription!.unsubscribe.mockImplementation(never) }],
    ['is changing the subscription in another tab', () => { push.locks.hold('baander-push') }],
  ])('goes on after a second when the browser %s', async (_, hang) => {
    push.seed('ghita')
    hang()
    vi.useFakeTimers()
    let isOver = false
    endPushOnSignOut('ghita').then(() => { isOver = true })

    await vi.advanceTimersByTimeAsync(SIGN_OUT_LIMIT_MS - 1)
    expect(isOver).toBe(false)
    await vi.advanceTimersByTimeAsync(1)
    expect(isOver).toBe(true)
  })

  it('does not fail when the browser refuses, and remembers that something is left', async () => {
    push.seed('ghita').unsubscribe.mockRejectedValue(new Error('Refused'))

    await expect(endPushOnSignOut('ghita')).resolves.toBeUndefined()
    expect(push.account).toBe('ghita')
  })

  it('drops the subscription although the record of its account cannot be read', async () => {
    const subscription = push.seed('ghita')
    vi.stubGlobal('indexedDB', { open: () => { throw new Error('No storage') } })

    await expect(endPushOnSignOut('ghita')).resolves.toBeUndefined()
    expect(subscription.unsubscribe).toHaveBeenCalledOnce()
  })

  it('leaves the push part of a browser alone that never had a subscription', async () => {
    await endPushOnSignOut('ghita')

    expect(push.getSubscription).not.toHaveBeenCalled()
  })

  it('closes what the browser still shows, before the next person sits there', async () => {
    push.seed('ghita')
    push.shown.push({ close: vi.fn() }, { close: vi.fn() })
    await endPushOnSignOut('ghita')

    push.shown.forEach(({ close }) => expect(close).toHaveBeenCalledOnce())
  })

  it.each([
    ['fails', async () => { throw new Error('No notifications') }],
    ['never answers', never],
  ])('drops the subscription and comes to its end when the search for them %s', async (_, search) => {
    vi.useFakeTimers()
    const subscription = push.seed('ghita')
    push.getNotifications.mockImplementation(search)
    const over = vi.fn()
    endPushOnSignOut('ghita').then(over)
    await vi.advanceTimersByTimeAsync(SIGN_OUT_LIMIT_MS)

    expect(over).toHaveBeenCalledOnce()
    expect(subscription.unsubscribe).toHaveBeenCalledOnce()
  })

  it('gives the lock back when the database never answers', async () => {
    vi.useFakeTimers()
    vi.stubGlobal('indexedDB', { open: () => ({}) })
    push.seed('ghita')
    endPushOnSignOut('ghita')
    await vi.advanceTimersByTimeAsync(SIGN_OUT_LIMIT_MS)
    expect(push.locks.isHeld()).toBe(true)

    await vi.advanceTimersByTimeAsync(10_000)
    expect(push.locks.isHeld()).toBe(false)
  })

  it('does not wait for an account that never asked for push messages here, but tidies up behind it', async () => {
    const left = push.seed('ove')
    const release = push.locks.hold('baander-push')
    await endPushOnSignOut('mette')
    expect(left.unsubscribe).not.toHaveBeenCalled()

    release()
    await vi.waitFor(() => expect(left.unsubscribe).toHaveBeenCalledOnce())
  })

  it('does nothing in a browser without push messages', async () => {
    Reflect.deleteProperty(globalThis, 'PushManager')
    await endPushOnSignOut('ghita')

    expect(push.getSubscription).not.toHaveBeenCalled()
  })
})
