import type { APIRequestContext, Page } from '@playwright/test'
import { EPISODE_MESSAGE } from './fixture-state'
import { expect, hang, signIn, signOut, stateOf, subscribedEndpoint, test, turnOnPush } from './helpers'

const ORIGIN = 'http://localhost:5191'
const PATH = `/notifications/${EPISODE_MESSAGE.publicId}`
/** As the server writes it, with its first address, which need not be the one that the browser uses. */
const PAYLOAD = JSON.stringify({
  title: EPISODE_MESSAGE.title,
  body: EPISODE_MESSAGE.body,
  icon: '/icons/notification.png',
  url: `https://music.baander.app${PATH}`,
})
const WITHOUT_TEXT = 'New notification in Bånder'

/**
 * Hands a message to the service worker. Chromium does it itself through its debugging interface, as when one comes
 * from its push service; the other browsers have no such interface, so their worker raises the event.
 */
async function deliver(page: Page, data: string) {
  if (page.context().browser()!.browserType().name() !== 'chromium') {
    await page.evaluate(async message => {
      const registration = await navigator.serviceWorker.ready
      registration.active!.postMessage({ type: 'FIXTURE_PUSH', data: message })
    }, data)
    return
  }
  const session = await page.context().newCDPSession(page)
  const registrationId = new Promise<string>(resolve => {
    session.on('ServiceWorker.workerRegistrationUpdated', ({ registrations }) => {
      const own = registrations.find(({ scopeURL, isDeleted }) => scopeURL === `${ORIGIN}/` && !isDeleted)
      if (own) resolve(own.registrationId)
    })
  })
  await session.send('ServiceWorker.enable')
  await session.send('ServiceWorker.deliverPushMessage', { origin: ORIGIN, registrationId: await registrationId, data })
  await session.detach()
}

const shownTexts = async (request: APIRequestContext) => (await stateOf(request)).shown
  .map(({ title, options }) => ({ title, body: options.body }))

/** The titles of the notifications that the browser shows now. Chromium loses one that is asked for while it appears. */
const titlesInBrowser = (page: Page) => page.evaluate(async () => {
  const registration = await navigator.serviceWorker.ready

  return (await registration.getNotifications()).map(({ title }) => title).sort()
})

test.beforeEach(async ({ browserName, context, page, request }) => {
  if (browserName === 'chromium') await context.grantPermissions(['notifications'], { origin: ORIGIN })
  await signIn(page, 'ghita', '/settings')
  await turnOnPush(page, request)
})

test('a message shows its text, a second time in place of the first, and is gone after the sign-out', async ({ page, request, browserName }) => {
  const shown = {
    title: EPISODE_MESSAGE.title,
    options: { body: EPISODE_MESSAGE.body, icon: '/icons/notification.png', lang: 'en', tag: PATH, data: { path: PATH } },
  }
  await deliver(page, PAYLOAD)
  await expect.poll(async () => (await stateOf(request)).shown).toEqual([shown])
  await deliver(page, PAYLOAD)
  await expect.poll(async () => (await stateOf(request)).shown).toEqual([shown, shown])

  await deliver(page, 'no JSON')
  await expect.poll(async () => (await shownTexts(request)).at(-1)).toEqual({ title: WITHOUT_TEXT, body: undefined })
  expect(await subscribedEndpoint(page)).not.toBeNull()
  if (browserName !== 'chromium') return
  expect(await titlesInBrowser(page)).toEqual([WITHOUT_TEXT, EPISODE_MESSAGE.title])
  await signOut(page)
  await expect.poll(() => titlesInBrowser(page)).toEqual([])
})

test('a message keeps its text to itself once another tab has signed out, and ends the subscription', async ({ page, context, request }) => {
  const other = await context.newPage()
  await other.goto('/fixture/silent')
  // The browser does not drop the subscription, and the page gives up on it after a while.
  await hang(page)
  await signOut(page)
  await expect.poll(() => other.evaluate(async () => (await navigator.locks.query()).held?.length)).toBe(0)
  expect(await subscribedEndpoint(other)).not.toBeNull()
  await deliver(other, PAYLOAD)

  await expect.poll(() => shownTexts(request)).toEqual([{ title: WITHOUT_TEXT, body: undefined }])
  await expect.poll(() => subscribedEndpoint(other)).toBeNull()
})

test('a message for the account before shows no text to the next one', async ({ page, request }) => {
  await page.evaluate(() => new Promise<void>((resolve, reject) => {
    const open = indexedDB.open('baander-push')
    open.onsuccess = () => {
      const transaction = open.result.transaction('push', 'readwrite')
      transaction.objectStore('push').put({ id: 'subscribed-account', account: 'ove' })
      transaction.oncomplete = () => {
        open.result.close()
        resolve()
      }
      transaction.onerror = () => reject(transaction.error)
    }
  }))
  await deliver(page, PAYLOAD)

  await expect.poll(() => shownTexts(request)).toEqual([{ title: WITHOUT_TEXT, body: undefined }])
  await expect.poll(() => subscribedEndpoint(page)).toBeNull()
})
