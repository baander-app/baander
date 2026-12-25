import { createHash } from 'node:crypto'
import { expect, test } from '@playwright/test'
import { loadPage } from '../auth/passkey-fixtures'
import { PartyRun } from '../party/party-fixtures'

test('a member makes a key for a music app, which plays with it until they revoke it', async ({ playwright, headless, baseURL }, testInfo) => {
  test.setTimeout(120_000)
  const run = await PartyRun.start(playwright.chromium, headless, baseURL, { people: [{ name: 'Tove' }] })
  try {
    const user = run.person(0)
    const { page } = await run.open(user)
    const make = page.getByRole('main').getByRole('button', { name: 'Make a key', exact: true })
    await loadPage(page, '/settings', make)
    await make.click()
    const naming = page.getByRole('dialog', { name: 'Make a key for a music app' })
    await naming.getByLabel('App or device', { exact: true }).fill('Phone')
    await naming.getByLabel('Current password', { exact: true }).fill(user.password)
    await naming.getByRole('button', { name: 'Make a key', exact: true }).click()

    const shown = page.getByRole('dialog', { name: 'Key for Phone' })
    await expect(shown.getByText(user.email, { exact: true })).toBeVisible()
    const server = await shown.getByText(/^https?:\/\//).innerText()
    const key = await shown.getByText(/^([0-9a-z]{5}-){4}[0-9a-z]{5}$/).innerText()

    const app = await playwright.request.newContext({ baseURL: server, ignoreHTTPSErrors: true })
    const ping = async (signIn: Record<string, string>) => {
      const answer = await app.get('/rest/ping', { params: { v: '1.16.1', c: 'phone', f: 'json', ...signIn } })
      const { 'subsonic-response': body } = await answer.json() as { 'subsonic-response': { status: string, error?: { code: number } } }

      return body.error?.code ?? body.status
    }
    const modes = [
      { apiKey: key },
      { u: user.email, p: key },
      { u: user.email, s: 'c19b2d', t: createHash('md5').update(`${key}c19b2d`).digest('hex') },
    ]

    // The page behind an open dialog is out of the accessibility tree.
    await expect(page.locator('main').getByText(/Not used yet$/)).toBeVisible()
    for (const signIn of modes) expect(await ping(signIn)).toBe('ok')

    await shown.getByRole('button', { name: 'Done', exact: true }).click()
    await expect(page.getByText(key)).toHaveCount(0)
    await loadPage(page, '/settings', make)
    await expect(page.getByRole('main').getByText(/^Made .+ · Last used today$/)).toBeVisible()

    await page.getByRole('button', { name: 'Revoke the key for Phone', exact: true }).click()
    await page.getByRole('dialog', { name: 'Revoke the key for Phone?' }).getByRole('button', { name: 'Revoke', exact: true }).click()
    await expect(page.getByText('No app keys yet', { exact: true })).toBeVisible()
    expect(await Promise.all(modes.map(ping))).toEqual([44, 40, 40])
    await app.dispose()
  } finally {
    await run.close(testInfo)
  }
})
