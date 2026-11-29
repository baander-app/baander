import { expect, test } from '@playwright/test'
import { authenticatedGet, withFixtureRun } from '../live-updates/capacity-fixtures'
import type { SavedProfile } from './fixtures'

test.setTimeout(120_000)

test('a failed recovery keeps its captured settings through reload and saves once', async ({ browser, baseURL }) => {
  await withFixtureRun(async (manifest) => {
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, serviceWorkers: 'block' })
    const pageErrors: string[] = []
    try {
      await context.addInitScript(() => {
        if (localStorage.getItem('equalizer-fixture-seeded')) return
        localStorage.setItem('baander-eq-bands', JSON.stringify({
          state: {
            enabled: true,
            bands: Array.from({ length: 10 }, (_, index) => ({ gain: index === 2 ? -4 : 0, q: 0.7 })),
            preset: 'FLAT',
            visualizerMode: 'spectrum',
          },
          version: 3,
        }))
        localStorage.setItem('equalizer-fixture-seeded', 'true')
      })
      let failSave = true
      await context.route('**/api/user/eq-profiles/', async (route) => {
        if (route.request().method() === 'POST' && failSave) return route.abort('failed')
        return route.fallback()
      })
      const page = await context.newPage()
      page.on('pageerror', error => pageErrors.push(error.stack ?? error.message))
      await page.goto('/login')
      await page.getByLabel(/email/i).fill(manifest.users[0].email)
      await page.getByLabel(/password/i).fill(manifest.users[0].password)
      const signedIn = page.waitForResponse(response => new URL(response.url()).pathname === '/api/auth/login'
        && response.request().method() === 'POST' && response.status() === 200)
      await page.getByRole('button', { name: /log in/i }).click()
      await signedIn
      await expect(page).toHaveURL(/\/music$/)
      const dialog = page.getByRole('dialog', { name: 'Recover browser EQ settings' })
      await expect(dialog).toBeVisible()
      await dialog.getByRole('button', { name: 'Later', exact: true }).click()
      await expect(dialog).toHaveCount(0)
      await page.reload()
      await expect(dialog).toBeVisible()
      await dialog.getByRole('textbox', { name: 'Profile name', exact: true }).fill('Recovered headphones')
      await dialog.getByRole('button', { name: 'Save profile', exact: true }).click()
      await expect(dialog).toBeVisible()
      await expect(dialog.getByRole('button', { name: 'Save profile', exact: true })).toBeEnabled()
      await page.reload()
      await expect(dialog).toBeVisible()
      failSave = false
      await expect(dialog.getByRole('textbox', { name: 'Profile name', exact: true })).toHaveValue('Recovered headphones')
      await dialog.getByRole('button', { name: 'Save profile', exact: true }).click()
      await expect(dialog).toHaveCount(0)
      await page.reload()
      await expect(dialog).toHaveCount(0)
      const profiles = await authenticatedGet<{ data: { profiles: SavedProfile[] } }>(page, '/api/user/eq-profiles/')
      const recovered = profiles.data.profiles.filter(profile => profile.name === 'Recovered headphones')
      expect(recovered).toHaveLength(1)
      expect(recovered[0].payload.bands[2].gain).toBe(-4)
      expect(pageErrors).toEqual([])
    } finally {
      await test.info().attach('recovery-page-errors', {
        body: JSON.stringify(pageErrors, null, 2), contentType: 'application/json',
      })
      await context.close()
    }
  })
})
