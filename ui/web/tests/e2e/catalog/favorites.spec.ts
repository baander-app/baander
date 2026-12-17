import { randomUUID } from 'node:crypto'
import { expect, test, type Browser, type Page } from '@playwright/test'
import {
  FixtureClient,
  login,
  type FixtureManifest,
  type FixtureResource,
  type FixtureUser,
} from '../live-updates/capacity-fixtures'

interface FavoritesFixture extends FixtureManifest {
  run: string
  artist: FixtureResource & { name: string }
}

const SONG = 'Live song 00000'
const ALBUM = 'Live album 00000'
const EMPTY = {
  Songs: 'Favorite a song from its menu to find it here.',
  Albums: 'Favorite an album from its menu or page to find it here.',
  Artists: 'Favorite an artist from its menu or page to find it here.',
}

function main(page: Page) {
  return page.locator('main')
}

async function choose(page: Page, name: string) {
  const item = page.getByRole('menuitem', { name, exact: true })
  await expect(item).toBeEnabled()
  await item.click()
}

async function favoriteFromHeader(page: Page) {
  const toggle = main(page).getByRole('button', { name: 'Favorite', exact: true })
  await expect(toggle).toHaveAttribute('aria-pressed', 'false')
  await toggle.click()
  await expect(toggle).toHaveAttribute('aria-pressed', 'true')
}

async function openTab(page: Page, name: keyof typeof EMPTY) {
  await main(page).getByRole('tab', { name, exact: true }).click()
  await expect(main(page).getByRole('tab', { name, exact: true })).toHaveAttribute('aria-selected', 'true')
}

async function signIn(browser: Browser, baseURL: string, user: FixtureUser) {
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, viewport: { width: 1440, height: 1000 } })
  const page = await context.newPage()
  await login(page, user)
  return { context, page }
}

test('A member keeps favorite songs, albums and artists on the music Favorites page', async ({ browser, baseURL }) => {
  test.setTimeout(180_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  if (process.env.BAANDER_LIVE_CAPACITY_MANIFEST) {
    throw new Error('The favorites fixture requires the preview managed executor.')
  }

  const fixture = FixtureClient.start('ui/web/tests/e2e/catalog/favorites-fixture.php')
  const run = `favorites-${randomUUID().slice(0, 8)}`
  const contexts: { close: () => Promise<void> }[] = []
  try {
    const manifest = (await fixture.request<FavoritesFixture>({ op: 'create', run })).receipt
    const member = await signIn(browser, baseURL, manifest.users[0]!)
    contexts.push(member.context)
    const page = member.page

    await page.goto(`/music/albums/${manifest.album.publicId}`)
    await expect(main(page).getByText(ALBUM, { exact: true })).toBeVisible()
    await favoriteFromHeader(page)

    await main(page).getByText(SONG, { exact: true }).click({ button: 'right' })
    await choose(page, 'Add to Favorites')
    await main(page).getByText(SONG, { exact: true }).click({ button: 'right' })
    await expect(page.getByRole('menuitem', { name: 'Remove from Favorites', exact: true })).toBeEnabled()
    await page.keyboard.press('Escape')

    await page.goto(`/music/artists/${manifest.artist.publicId}`)
    await expect(main(page).getByRole('heading', { level: 1, name: manifest.artist.name })).toBeVisible()
    await favoriteFromHeader(page)

    await page.goto('/music')
    const favorites = page.getByRole('navigation').getByRole('link', { name: 'Favorites', exact: true })
    await expect(favorites).toHaveAttribute('href', '/music/favorites')
    await favorites.click()
    await expect(page).toHaveURL(/\/music\/favorites$/)
    await expect(main(page).getByRole('heading', { level: 1, name: 'Favorites' })).toBeVisible()
    await expect(main(page).getByText(SONG, { exact: true })).toBeVisible()
    await openTab(page, 'Albums')
    await expect(main(page).getByText(ALBUM, { exact: true })).toBeVisible()
    await openTab(page, 'Artists')
    await expect(main(page).getByText(manifest.artist.name, { exact: true })).toBeVisible()

    await openTab(page, 'Albums')
    await main(page).getByText(ALBUM, { exact: true }).click({ button: 'right' })
    await choose(page, 'Remove from Favorites')
    await expect(main(page).getByText(EMPTY.Albums, { exact: true })).toBeVisible()
    await page.reload()
    await expect(page).toHaveURL(/\/music\/favorites\?tab=albums$/)
    await expect(main(page).getByText(EMPTY.Albums, { exact: true })).toBeVisible()

    const outsider = await signIn(browser, baseURL, manifest.users[1]!)
    contexts.push(outsider.context)
    await outsider.page.goto('/music/favorites')
    await expect(main(outsider.page).getByText(EMPTY.Songs, { exact: true })).toBeVisible()
    await openTab(outsider.page, 'Albums')
    await expect(main(outsider.page).getByText(EMPTY.Albums, { exact: true })).toBeVisible()
    await openTab(outsider.page, 'Artists')
    await expect(main(outsider.page).getByText(EMPTY.Artists, { exact: true })).toBeVisible()
  } finally {
    try {
      await Promise.all(contexts.map(context => context.close()))
      if (fixture.run) expect((await fixture.request({ op: 'cleanup' })).receipt.complete).toBe(true)
    } finally {
      await fixture.close()
    }
  }
})
