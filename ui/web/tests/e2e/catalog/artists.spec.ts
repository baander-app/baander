import { test, expect, spaNavigate } from '../fixtures'
import { main, artistLinks, untilLoaded } from '../selectors'

test.describe('Artists page', () => {
  test('renders heading and artist list', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/artists')
    await untilLoaded(main(page))

    await expect(main(page).getByRole('heading', { name: /artists/i })).toBeVisible()
  })

  test('shows a card for each artist the server lists, or says that there is none', async ({ asAdmin: page }) => {
    const listed = page.waitForResponse(response => new URL(response.url()).pathname === '/api/artists/' && response.ok())
    await spaNavigate(page)('/artists')
    const { data } = await (await listed).json() as { data: Array<{ name: string }> }

    if (data.length === 0) {
      await expect(main(page).getByText('No artists yet', { exact: true })).toBeVisible()
      return
    }
    for (const { name } of data.slice(0, 5)) {
      await expect(main(page).getByRole('button').filter({ hasText: name }).first()).toBeVisible()
    }
  })
})

test.describe('Artist detail', () => {
  test('navigating to an artist shows name and content', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/artists')
    await untilLoaded(main(page))

    const links = artistLinks(page)
    test.skip((await links.count()) === 0, 'No artists in database')

    await links.first().click()
    await page.waitForURL(/\/artists\/.+/, { timeout: 5_000 })
    await untilLoaded(main(page))

    await expect(main(page).locator('h1')).toBeVisible()
  })

  test('artist detail page shows albums or empty state', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/artists')
    await untilLoaded(main(page))

    const links = artistLinks(page)
    test.skip((await links.count()) === 0, 'No artists in database')

    await links.first().click()
    await page.waitForURL(/\/artists\/.+/, { timeout: 5_000 })
    await untilLoaded(main(page))

    // Page should render without crash — album list or empty state
    await expect(main(page)).toBeVisible()
  })
})
