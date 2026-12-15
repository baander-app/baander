import { expect, test, type Page, type Response } from '@playwright/test'
import { PartyRun } from '../party/party-fixtures'

const PASSKEY_BUTTON = 'Sign in with a passkey'

/**
 * Adds a platform authenticator to the page's browser through the DevTools protocol. It keeps the
 * passkeys it creates and confirms every prompt at once, as a user who touches the sensor would.
 */
async function addPlatformAuthenticator(page: Page): Promise<void> {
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
  await admin.goto('/admin/users')
  await admin.getByRole('button', { name: 'Create guest', exact: true }).click()
  const dialog = admin.getByRole('dialog', { name: 'Create guest account' })
  await dialog.getByLabel('Name', { exact: true }).fill(name)
  await dialog.getByRole('button', { name: 'Create guest', exact: true }).click()
  const created = admin.getByRole('dialog', { name: 'Guest account created' })
  const link = await created.getByRole('textbox', { name: 'Setup link', exact: true }).inputValue()
  await created.getByRole('button', { name: 'Done', exact: true }).click()
  return link
}

function passkeySignIn(response: Response): boolean {
  return new URL(response.url()).pathname === '/api/auth/login/passkey' && response.request().method() === 'POST'
}

test.describe('passkey sign-in', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', 'The virtual authenticator runs through the Chromium DevTools protocol.')

  test('a guest who set up a passkey signs in with it and lands on the return path', async ({ playwright, headless, baseURL }, testInfo) => {
    test.setTimeout(180_000)
    const run = await PartyRun.start(playwright.chromium, headless, baseURL, { people: [], superAdmin: true })
    try {
      const admin = await run.open({ ...run.manifest.observer, name: 'Admin' })
      const guestName = `Pia ${run.run}`
      const setupLink = await createGuest(admin.page, guestName)
      const guest = (await run.request<{ guest: boolean }>({ op: 'party-adopt', name: guestName })).receipt
      expect(guest.guest).toBe(true)

      const { page } = await run.openSignedOut('Pia')
      await addPlatformAuthenticator(page)
      await page.goto(setupLink)
      await page.getByRole('button', { name: 'Set up a passkey', exact: true }).click()
      await expect(page.getByRole('heading', { name: 'Party invitations', exact: true })).toBeVisible({ timeout: 30_000 })

      await page.goto('/settings')
      await page.getByRole('button', { name: 'Sign out', exact: true }).click()
      await expect(page).toHaveURL(/\/login$/)

      // A signed-out visit to a guarded page keeps it as the return path.
      await page.goto('/party/invitations')
      await expect(page).toHaveURL(/\/login$/)
      const signedIn = page.waitForResponse(
        (response) => passkeySignIn(response) && response.status() === 200,
        { timeout: 30_000 },
      )
      await page.getByRole('button', { name: PASSKEY_BUTTON, exact: true }).click()

      await signedIn
      await expect(page).toHaveURL(/\/party\/invitations$/, { timeout: 30_000 })
      await expect(page.getByRole('heading', { name: 'Party invitations', exact: true })).toBeVisible()
    } finally {
      await run.close(testInfo)
    }
  })

  test('a prompt that ends without a passkey leaves the login form usable', async ({ playwright, headless, baseURL }, testInfo) => {
    test.setTimeout(120_000)
    const run = await PartyRun.start(playwright.chromium, headless, baseURL, { people: [{ name: 'Ola' }] })
    try {
      const user = run.person(0)
      const { page } = await run.openSignedOut('Ola')
      // The authenticator holds no passkey for this installation, so the browser ends the prompt
      // with the NotAllowedError a closed prompt gives.
      await addPlatformAuthenticator(page)
      const passkeySignIns: Response[] = []
      page.on('response', (response) => {
        if (passkeySignIn(response)) passkeySignIns.push(response)
      })
      await page.goto('/login')

      await page.getByRole('button', { name: PASSKEY_BUTTON, exact: true }).click()

      await expect(page.getByRole('button', { name: PASSKEY_BUTTON, exact: true })).toBeEnabled({ timeout: 30_000 })
      await expect(page.getByRole('alert')).toHaveCount(0)
      expect(passkeySignIns).toEqual([])

      await page.getByLabel('Email', { exact: true }).fill(user.email)
      await page.getByLabel('Password', { exact: true }).fill(user.password)
      await page.getByRole('button', { name: 'Log in', exact: true }).click()
      await expect(page).not.toHaveURL(/\/login$/, { timeout: 30_000 })
    } finally {
      await run.close(testInfo)
    }
  })
})
