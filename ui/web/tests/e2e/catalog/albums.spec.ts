import type { Page } from '@playwright/test'
import { test, expect, spaNavigate } from '../fixtures'
import { main, albumCards, albumRows, contextPanel } from '../selectors'

/** Opens the Albums page, and ends the test as skipped when the library holds no album. */
async function openAlbums(page: Page): Promise<void> {
  await spaNavigate(page)('/music/albums')
  await expect(main(page).getByRole('heading', { name: 'Albums', level: 1 })).toBeVisible()
  await expect(albumCards(page).first().or(main(page).getByText('No albums yet', { exact: true }))).toBeVisible()
  test.skip((await albumCards(page).count()) === 0, 'No albums in database')
}

test.describe('Albums page', () => {
  test('lists the same albums as a grid and as a table', async ({ asAdmin: page }) => {
    await openAlbums(page)
    const shown = await albumCards(page).count()

    await main(page).getByRole('button', { name: 'Switch to list view' }).click()
    await expect(main(page).getByRole('columnheader', { name: 'Album', exact: true })).toBeVisible()
    await expect(albumRows(page)).toHaveCount(shown)

    await main(page).getByRole('button', { name: 'Switch to grid view' }).click()
    await expect(albumCards(page)).toHaveCount(shown)
  })

  test('selecting an album shows its details, which lead to its page', async ({ asAdmin: page }) => {
    await openAlbums(page)
    const title = (await albumCards(page).first().locator('p').first().textContent())!

    await albumCards(page).first().click()
    const details = contextPanel(page)
    await expect(details.getByRole('heading', { name: title, exact: true })).toBeVisible()
    await details.getByRole('button', { name: 'Open', exact: true }).click()

    await expect(page).toHaveURL(/\/albums\/[^/]+$/)
    await expect(main(page).getByRole('heading', { name: title, level: 1 })).toBeVisible()
    await expect(main(page).getByRole('button', { name: 'Play', exact: true })).toBeVisible()
    await expect(main(page).getByRole('button', { name: 'Shuffle', exact: true })).toBeVisible()
  })
})
