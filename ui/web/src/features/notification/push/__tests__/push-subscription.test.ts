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
