import { randomUUID } from 'node:crypto'
import type { BrowserContext } from '@playwright/test'
import { authenticate, expect, spaNavigate, test } from '../fixtures'
import { ownBrowserContext } from '../helpers/browser-device-lifecycle'

/** Sets the name that the browser offers at its first registration, so that the test can find its own device. */
const offerName = (context: BrowserContext, name: string) =>
  context.addInitScript((offered) => localStorage.setItem('baander-device-name', offered), name)

test('a renamed browser keeps its name after a reload and shows it in the other browsers', async ({ page, browser, baseURL }) => {
  const offered = `Offered ${randomUUID()}`
  const chosen = `Chosen ${randomUUID()}`
  await offerName(page.context(), offered)
  await authenticate(page)
  const elsewhere = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
  try {
    await ownBrowserContext(elsewhere, baseURL)
    await offerName(elsewhere, `Elsewhere ${randomUUID()}`)
    const other = await elsewhere.newPage()
    await authenticate(other)
    await other.getByRole('button', { name: 'Playback destination' }).first().click()
    await expect(other.getByRole('menuitem', { name: offered })).toBeVisible()

    await spaNavigate(page)('/settings')
    await page.getByRole('button', { name: `Rename ${offered}` }).click()
    const dialog = page.getByRole('dialog', { name: 'Rename device' })
    await dialog.getByRole('textbox').fill(chosen)
    await dialog.getByRole('button', { name: 'Rename' }).click()
    await expect(page.getByRole('button', { name: `Rename ${chosen}` })).toBeVisible()
    await expect(other.getByRole('menuitem', { name: chosen })).toBeVisible()

    const registered = page.waitForResponse(response => new URL(response.url()).pathname === '/api/devices' && response.request().method() === 'POST')
    await page.reload()
    expect((await registered).ok()).toBe(true)
    await expect(page.getByRole('button', { name: `Rename ${chosen}` })).toBeVisible()
    await expect(page.getByRole('button', { name: `Rename ${offered}` })).toHaveCount(0)
    await expect(other.getByRole('menuitem', { name: chosen })).toBeVisible()
  } finally {
    await elsewhere.close()
  }
})
