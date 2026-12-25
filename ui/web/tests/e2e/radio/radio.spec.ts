import type { Page } from '@playwright/test'
import { test, expect, spaNavigate } from '../fixtures'
import { main } from '../selectors'

const station = {
  publicId: 'radioStation000000001', sourceId: 'radioSource0000000001', externalId: 'one', name: 'Radio Check',
  country: 'DK', language: 'Danish', genres: ['news'], tags: [], logo: null, website: null, lastCheckedAt: null,
  streams: [{ url: 'https://radio.baander.app/live', format: 'mp3', bitrate: 128, reliability: 1 }],
  createdAt: '2026-12-01T10:00:00+00:00', updatedAt: '2026-12-01T10:00:00+00:00',
}
const page500 = { limit: 500, offset: 0 }

/** Answers the radio routes from memory, so no station source is asked. */
async function serveRadio(page: Page): Promise<void> {
  let subscribed = false
  let starred = false
  await page.route('**/api/radio/**', async route => {
    const path = new URL(route.request().url()).pathname
    const method = route.request().method()
    if (path === '/api/radio/countries') {
      return route.fulfill({ json: { data: [{ code: 'DK', name: 'Denmark', station_count: 1 }, { code: 'IS', name: 'Iceland', station_count: 2 }] } })
    }
    if (path.startsWith('/api/radio/subscriptions')) {
      if (method !== 'GET') subscribed = method === 'POST'
      const subscription = { publicId: 'subscription000000001', userId: 'u', sourceId: station.sourceId, countryCode: 'DK', lastSyncedAt: station.createdAt, createdAt: station.createdAt }
      return route.fulfill({ json: { data: method === 'POST' ? subscription : subscribed ? [subscription] : [] } })
    }
    if (path.startsWith('/api/radio/starred')) {
      if (method !== 'GET') starred = method === 'POST'
      const star = { userId: 'u', stationId: station.publicId, starredAt: station.createdAt }
      return route.fulfill({ json: { data: method === 'POST' ? star : starred ? [star] : [] } })
    }
    if (path === '/api/radio/stations') return route.fulfill({ json: { data: [station], meta: { total: 1, ...page500 } } })
    return route.fallback()
  })
}

test.describe('Radio page', () => {
  test.beforeEach(async ({ asAdmin: page }) => {
    await serveRadio(page)
    await spaNavigate(page)('/radio')
  })

  test('subscribes to a country and ends the subscription', async ({ asAdmin: page }) => {
    const denmark = main(page).getByRole('button', { name: /Denmark/ })
    await expect(denmark).toHaveAttribute('aria-pressed', 'false')

    await denmark.click()
    await expect(denmark).toHaveAttribute('aria-pressed', 'true')

    await denmark.click()
    await expect(denmark).toHaveAttribute('aria-pressed', 'false')
  })

  test('finds a station, stars it and lists it under Starred', async ({ asAdmin: page }) => {
    await main(page).getByRole('tab', { name: 'Stations' }).click()
    await main(page).getByRole('textbox', { name: 'Search stations' }).fill('check')

    await main(page).getByRole('button', { name: 'Star Radio Check' }).click()
    await expect(main(page).getByRole('button', { name: 'Unstar Radio Check' })).toBeVisible()
    await main(page).getByRole('tab', { name: 'Starred' }).click()

    await expect(main(page).getByRole('button', { name: 'Play Radio Check' })).toBeVisible()
  })
})
