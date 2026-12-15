import { expect, test, type Response } from '@playwright/test'
import { PartyRun } from '../party/party-fixtures'
import { addPlatformAuthenticator, loadPage, setUpPasskeyGuest } from './passkey-fixtures'

const PASSKEY_BUTTON = 'Sign in with a passkey'

function passkeySignIn(response: Response): boolean {
  return new URL(response.url()).pathname === '/api/auth/login/passkey' && response.request().method() === 'POST'
}

function authenticationOptions(response: Response): boolean {
  return new URL(response.url()).pathname === '/api/auth/passkey/authenticate/options' && response.request().method() === 'POST'
}

test.describe('passkey sign-in', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', 'The virtual authenticator runs through the Chromium DevTools protocol.')

  test('a guest who set up a passkey signs in with it and lands on the return path', async ({ playwright, headless, baseURL }, testInfo) => {
    test.setTimeout(180_000)
    const run = await PartyRun.start(playwright.chromium, headless, baseURL, { people: [], superAdmin: true })
    try {
      const page = await setUpPasskeyGuest(run, 'Pia')

      const signOut = page.getByRole('button', { name: 'Sign out', exact: true })
      await loadPage(page, '/settings', signOut)
      await signOut.click()
      await expect(page).toHaveURL(/\/login$/)

      // A signed-out visit to a guarded page keeps it as the return path.
      const passkeyButton = page.getByRole('button', { name: PASSKEY_BUTTON, exact: true })
      await loadPage(page, '/party/invitations', passkeyButton)
      await expect(page).toHaveURL(/\/login$/)
      const signedIn = page.waitForResponse(
        (response) => passkeySignIn(response) && response.status() === 200,
        { timeout: 30_000 },
      )
      await passkeyButton.click()

      await signedIn
      await expect(page).toHaveURL(/\/party\/invitations$/, { timeout: 30_000 })
      await expect(page.getByRole('heading', { name: 'Party invitations', exact: true })).toBeVisible()
    } finally {
      await run.close(testInfo)
    }
  })

  test('a prompt that ends without a passkey leaves the login form usable', async ({ playwright, headless, baseURL }, testInfo) => {
    test.setTimeout(180_000)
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
      const passkeyButton = page.getByRole('button', { name: PASSKEY_BUTTON, exact: true })
      await loadPage(page, '/login', passkeyButton)
      const options = page.waitForResponse(authenticationOptions, { timeout: 30_000 })

      await passkeyButton.click()

      // The prompt starts only once the options have come back.
      expect((await options).status()).toBe(200)
      await expect(passkeyButton).toBeEnabled({ timeout: 30_000 })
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
