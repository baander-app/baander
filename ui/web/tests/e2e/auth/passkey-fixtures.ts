import { expect, type Locator, type Page } from '@playwright/test'
import type { PartyRun } from '../party/party-fixtures'

const LOAD_ATTEMPTS = 3
const LOAD_MS = 15_000
const READY_MS = 15_000
const BLANK_MS = 5_000

/**
 * Loads a page and waits for `ready`. On a loaded preview host a full load now and then ends blank,
 * its dev-server module requests aborted with `net::ERR_NETWORK_CHANGED`; the load then starts over
 * from `about:blank`, so a link that differs only in its fragment loads again. Three attempts of at
 * most 15 s to load and 15 s to show `ready`, with 5 s for each of the two `about:blank` loads
 * between them, end within 3 × 30 s + 2 × 5 s = 100 s, so a page that never loads fails here and not
 * on the 180 s timeout of the spec that called it.
 */
export async function loadPage(page: Page, url: string, ready: Locator): Promise<void> {
  for (let attempt = 1; ; attempt += 1) {
    try {
      if (attempt > 1) await page.goto('about:blank', { timeout: BLANK_MS })
      await page.goto(url, { timeout: LOAD_MS })
      await ready.waitFor({ timeout: READY_MS })
      return
    } catch (error) {
      if (attempt === LOAD_ATTEMPTS || !(error instanceof Error) || error.name !== 'TimeoutError') throw error
    }
  }
}

/**
 * Adds a platform authenticator to the page's browser through the DevTools protocol, so Chromium
 * only. It keeps the passkeys it creates and confirms every prompt at once, with user verification,
 * as a user who touches the sensor would.
 */
export async function addPlatformAuthenticator(page: Page): Promise<void> {
  const devtools = await page.context().newCDPSession(page)
  await devtools.send('WebAuthn.enable')
  await devtools.send('WebAuthn.addVirtualAuthenticator', {
    options: {
      protocol: 'ctap2',
      transport: 'internal',
      hasResidentKey: true,
      hasUserVerification: true,
      isUserVerified: true,
      automaticPresenceSimulation: true,
    },
  })
}

/** Creates a guest account in the admin users page, as a super admin does; answers its setup link. */
async function createGuest(admin: Page, name: string): Promise<string> {
  const create = admin.getByRole('button', { name: 'Create guest', exact: true })
  await loadPage(admin, '/admin/users', create)
  await create.click()
  const dialog = admin.getByRole('dialog', { name: 'Create guest account' })
  await dialog.getByLabel('Name', { exact: true }).fill(name)
  await dialog.getByRole('button', { name: 'Create guest', exact: true }).click()
  const created = admin.getByRole('dialog', { name: 'Guest account created' })
  const link = await created.getByRole('textbox', { name: 'Setup link', exact: true }).inputValue()
  await created.getByRole('button', { name: 'Done', exact: true }).click()
  return link
}

/**
 * Creates a guest as the run's super admin, which the run must have been started with, and sets it
 * up with a passkey on a platform authenticator in a signed-out context. Answers the guest's page,
 * signed in on Party invitations. The run takes the guest in, so its cleanup deletes the account.
 */
export async function setUpPasskeyGuest(run: PartyRun, name: string): Promise<Page> {
  const admin = await run.open({ ...run.manifest.observer, name: 'Admin' })
  const guestName = `${name} ${run.run}`
  const setupLink = await createGuest(admin.page, guestName)
  const guest = (await run.request<{ guest: boolean }>({ op: 'party-adopt', name: guestName })).receipt
  expect(guest.guest).toBe(true)

  const { page } = await run.openSignedOut(name)
  await addPlatformAuthenticator(page)
  const setUp = page.getByRole('button', { name: 'Set up a passkey', exact: true })
  await loadPage(page, setupLink, setUp)
  await setUp.click()
  await expect(page.getByRole('heading', { name: 'Party invitations', exact: true })).toBeVisible({ timeout: 30_000 })
  return page
}
