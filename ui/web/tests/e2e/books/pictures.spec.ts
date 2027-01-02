import { expect, test } from '@playwright/test'
import { leaveFixture, pages, PHONE, reachFixture, reader, share } from './book-page'
import { withCoverFile } from './sample-book'
import { READER_PATH, serveSampleBooks } from './sample-library'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const LARGE = '**/r/1.svg'

test('shows the small cover while the large one is on its way', async ({ page }) => {
  let release = () => {}
  const released = new Promise<void>(resolve => { release = resolve })
  await serveSampleBooks(page, { text: withCoverFile() })
  await page.route(LARGE, async route => {
    await released
    await route.fallback()
  })
  await page.goto(READER_PATH)
  const cover = pages(page).locator('img[src^="blob:"]')
  await expect(cover).toBeVisible()
  await page.waitForTimeout(1500)
  await expect(cover).toBeVisible()
  await expect(pages(page).getByText('Loading the picture…')).toHaveCount(0)

  release()
  await expect(cover).toBeHidden()
  await expect(page.frameLocator('iframe').first().getByRole('img', { name: 'A lighthouse at night' })).toBeVisible()
})

for (const viewport of [PHONE, { width: 1440, height: 900 }]) {
  test(`says in the place of a cover that it has failed, at ${viewport.width} px, and loads it again`, async ({ page }) => {
    await page.setViewportSize(viewport)
    const server = await serveSampleBooks(page, { text: withCoverFile() })
    let isLost = true
    await page.route(LARGE, route => isLost ? route.fulfill({ status: 503, json: {} }) : route.fallback())
    await page.goto(READER_PATH)
    await expect(pages(page).getByText('This picture could not be loaded.')).toBeVisible()
    await expect(reader(page).getByRole('status').filter({ hasText: 'The picture could not be loaded.' })).toHaveCount(1)
    // The address may have run out, so the reader has asked for a new one before.
    expect(server.filesAsked).toBe(2)

    const retry = pages(page).getByRole('button', { name: 'Retry, A lighthouse at night' })
    await retry.focus()
    isLost = false
    await page.keyboard.press('Enter')
    await expect(retry).toHaveCount(0)
    await expect(pages(page)).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await expect(share(page)).not.toHaveText(/^0\s%$/)
    expect(server.filesAsked).toBe(2)
  })
}
