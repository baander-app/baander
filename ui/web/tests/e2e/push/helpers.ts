import { test as base, expect, type APIRequestContext, type Page } from '@playwright/test'
import type { FixtureState } from './fixture-state'
import { PERMISSION_STAND_IN, PUSH_STAND_IN } from './stand-in'

interface PushStandIn {
  hangs: boolean
  asked: number
}

/** What the scripts of `stand-in.ts` add to the page. */
type StandInWindow = Window & { pushStandIn: PushStandIn }

export const test = base.extend({
  context: async ({ context, request }, provide) => {
    await request.post('/fixture/reset')
    await context.addInitScript(PUSH_STAND_IN)
    await context.addInitScript(PERMISSION_STAND_IN)
    await provide(context)
  },
})

export { expect }

export const stateOf = async (request: APIRequestContext) => await (await request.get('/fixture/state')).json() as FixtureState
export const setState = (request: APIRequestContext, change: Partial<FixtureState>) => request.post('/fixture/state', { data: change })

/**
 * Chromium cancels every open request when a network of the host changes, as with each container that starts or stops.
 * A page that loses one of its modules that way stays empty, so it is loaded once more.
 */
export async function open(page: Page, address: string) {
  await page.goto(address)
  const isStarted = await page.waitForFunction(() => document.querySelector('#root > *') !== null, null, { timeout: 15_000 })
    .then(() => true, () => false)
  if (!isStarted) await page.reload()
}

/** Signs in on the page that is open, or on `address`, and waits until the service worker has the page. */
export async function signIn(page: Page, name: 'ghita' | 'ove', address?: string) {
  if (address !== undefined) await open(page, address)
  await page.getByLabel('Email').fill(`${name}@baander.app`)
  await page.getByLabel('Password', { exact: true }).fill('correct-horse-battery-staple')
  await page.keyboard.press('Enter')
  await expect(page).not.toHaveURL(/\/login$/)
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready
  })
}

export const pushSwitch = (page: Page) => page.getByRole('switch', { name: 'Push notifications in this browser' })

/** Turns push notifications on by keyboard, and waits until the server has the subscription. */
export async function turnOnPush(page: Page, request: APIRequestContext) {
  await pushSwitch(page).focus()
  await page.keyboard.press('Space')
  await expect.poll(async () => (await stateOf(request)).registrations).toHaveLength(1)
  await expect(pushSwitch(page)).toBeChecked()
}

export const hang = (page: Page) => page.evaluate(() => {
  (window as unknown as StandInWindow).pushStandIn.hangs = true
})

/** Changes the permission as a member does in the settings of the browser, which drops the subscription of a blocked page. */
export const changePermission = (page: Page, permission: NotificationPermission) => page.evaluate(async next => {
  const registration = await navigator.serviceWorker.ready
  if (next === 'denied') await (await registration.pushManager.getSubscription())?.unsubscribe()
  localStorage.setItem('permission', next)
  document.dispatchEvent(new Event('visibilitychange'))
}, permission)

export const timesAsked = (page: Page) => page.evaluate(() => (window as unknown as StandInWindow).pushStandIn.asked)

/** The address of the browser's subscription, or null without one. */
export const subscribedEndpoint = (page: Page) => page.evaluate(async () => {
  const registration = await navigator.serviceWorker.getRegistration()

  return (await registration?.pushManager.getSubscription())?.endpoint ?? null
})

/** By keyboard, because the settings above the button move it while they load, and a mouse would press beside it. */
export async function signOut(page: Page) {
  await page.getByRole('button', { name: 'Sign out' }).focus()
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(/\/login$/)
}

/** Sends the worker what a press on a notification brings. */
export const pressNotification = (page: Page, path: string | null) => page.evaluate(async target => {
  const registration = await navigator.serviceWorker.ready
  registration.active!.postMessage({ type: 'FIXTURE_PRESS', data: { path: target } })
}, path)
