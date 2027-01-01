import { afterEach, expect, it, vi } from 'vitest'
import { FakePush, installPush } from '../../../../../tests/shared/push/push-fakes'
import { pushSupport } from '../push-support'

let uninstall = () => {}

afterEach(() => {
  uninstall()
  vi.unstubAllGlobals()
  Reflect.deleteProperty(navigator, 'standalone')
})

function onAppleDevice(standalone: boolean) {
  Object.defineProperty(navigator, 'standalone', { configurable: true, value: standalone })
}

it('is there in a browser with push messages', () => {
  uninstall = installPush(new FakePush())

  expect(pushSupport()).toBe('supported')
})

it.each([
  ['a browser without push messages', () => {}, 'unsupported'],
  ['Safari on an iPhone', () => onAppleDevice(false), 'needs-home-screen'],
  ['an old iPhone with the app on the Home Screen', () => onAppleDevice(true), 'unsupported'],
])('is missing in %s', (_, set, support) => {
  uninstall = installPush(new FakePush())
  Reflect.deleteProperty(globalThis, 'PushManager')
  set()

  expect(pushSupport()).toBe(support)
})

it('is missing at an address without encryption, where no step helps', () => {
  uninstall = installPush(new FakePush())
  Object.defineProperty(window, 'isSecureContext', { configurable: true, value: false })
  onAppleDevice(false)

  expect(pushSupport()).toBe('unsupported')
})
