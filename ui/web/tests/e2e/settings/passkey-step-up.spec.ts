import { expect, test, type Locator, type Page, type Response } from '@playwright/test'
import { addPlatformAuthenticator, loadPage, setUpPasskeyGuest } from '../auth/passkey-fixtures'
import { PartyRun } from '../party/party-fixtures'

const PASSKEY_HINT = 'When you confirm, your device asks for your passkey.'
const NEW_PASSWORD = 'step-up-new-password-1'

function passwordChange(response: Response): boolean {
  return new URL(response.url()).pathname === '/api/auth/me/password' && response.request().method() === 'PUT'
}

/** Opens Change password from the Password row of the Account card in Settings. */
async function openPasswordChange(page: Page): Promise<Locator> {
  // The innermost element that holds both the Password label and a Change button is the row.
  const change = page.locator('div')
    .filter({ has: page.getByText('Password', { exact: true }) })
    .filter({ has: page.getByRole('button', { name: 'Change', exact: true }) })
    .last()
    .getByRole('button', { name: 'Change', exact: true })
  await loadPage(page, '/settings', change)
  await change.click()
  return page.getByRole('dialog', { name: 'Change password' })
}

/** Enters the new password twice, saves, and answers the change request's response. */
async function savePassword(page: Page, dialog: Locator): Promise<Response> {
  await dialog.getByLabel('New password', { exact: true }).fill(NEW_PASSWORD)
  await dialog.getByLabel('Confirm new password', { exact: true }).fill(NEW_PASSWORD)
  const changed = page.waitForResponse(passwordChange, { timeout: 30_000 })
  await dialog.getByRole('button', { name: 'Save', exact: true }).click()
  return changed
}

test.describe('passkey step-up', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', 'The virtual authenticator runs through the Chromium DevTools protocol.')

  test('a passkey-only guest confirms a password change with the passkey alone', async ({ playwright, headless, baseURL }, testInfo) => {
    test.setTimeout(180_000)
    const run = await PartyRun.start(playwright.chromium, headless, baseURL, { people: [], superAdmin: true })
    try {
      const page = await setUpPasskeyGuest(run, 'Pia')

      const dialog = await openPasswordChange(page)
      await expect(dialog.getByText(PASSKEY_HINT, { exact: true })).toBeVisible()
      await expect(dialog.getByLabel('Current password', { exact: true })).toHaveCount(0)
      await expect(dialog.getByRole('button', { name: 'Use your password instead', exact: true })).toHaveCount(0)

      const response = await savePassword(page, dialog)

      expect(response.status()).toBe(200)
      expect(response.request().postDataJSON()).toMatchObject({ passkey: { challengeKey: expect.any(String) } })
      await expect(dialog).toBeHidden()
    } finally {
      await run.close(testInfo)
    }
  })

  test('an account with a password and a passkey switches to the passkey to confirm a change', async ({ playwright, headless, baseURL }, testInfo) => {
    test.setTimeout(180_000)
    const run = await PartyRun.start(playwright.chromium, headless, baseURL, { people: [{ name: 'Ola' }] })
    try {
      const user = run.person(0)
      const { page } = await run.open(user)
      await addPlatformAuthenticator(page)

      const add = page.getByRole('main').getByRole('button', { name: 'Add', exact: true })
      await loadPage(page, '/settings', add)
      await add.click()
      const registration = page.getByRole('dialog', { name: 'Register new passkey' })
      await registration.getByLabel('Passkey name', { exact: true }).fill('Laptop')
      await registration.getByLabel('Current password', { exact: true }).fill(user.password)
      await registration.getByRole('button', { name: 'Register', exact: true }).click()
      await expect(page.getByText('Passkey registered successfully.', { exact: true })).toBeVisible({ timeout: 30_000 })

      const dialog = await openPasswordChange(page)
      await expect(dialog.getByLabel('Current password', { exact: true })).toBeVisible()
      await dialog.getByRole('button', { name: 'Use a passkey instead', exact: true }).click({ timeout: 30_000 })
      await expect(dialog.getByText(PASSKEY_HINT, { exact: true })).toBeVisible()
      await expect(dialog.getByLabel('Current password', { exact: true })).toHaveCount(0)

      const response = await savePassword(page, dialog)

      expect(response.status()).toBe(200)
      expect(response.request().postDataJSON()).not.toHaveProperty('currentPassword')
      await expect(dialog).toBeHidden()
    } finally {
      await run.close(testInfo)
    }
  })
})
