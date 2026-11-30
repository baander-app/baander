import { randomUUID } from 'node:crypto'
import { expect, test, type Locator, type Page } from '@playwright/test'
import {
  FixtureClient,
  login,
  redact,
  type FixtureManifest,
} from '../live-updates/capacity-fixtures'

interface MovieFixture extends FixtureManifest {
  run: string
  movie: { publicId: string }
  successor: { run: string; movie: { publicId: string } }
  franchise: { collectionId: number; name: string }
}

function moviePoster(page: Page, title: string) {
  return page.locator('main').getByRole('button', { name: `Preview ${title}`, exact: true })
}

function movieOptions(page: Page, title: string) {
  return page.locator('main').getByRole('button', { name: `Options for ${title}`, exact: true })
}

async function chooseMenuItem(page: Page, name: string) {
  const item = page.getByRole('menuitem', { name, exact: true })
  await expect(item).toBeEnabled()
  await item.click()
}

async function addToCollection(page: Page, title: string, collectionName: string) {
  await movieOptions(page, title).click()
  await chooseMenuItem(page, 'Add to collection')
  const dialog = page.getByRole('dialog', { name: 'Add to collection' })
  await expect(dialog).toBeVisible()
  await dialog.getByRole('button', { name: collectionName, exact: true }).click()
  await expect(dialog).toBeHidden()
}

async function expectCollectionOrder(page: Page, titles: string[]) {
  const cards = page.locator('main').locator('button[data-movie-id]')
  await expect(cards).toHaveCount(titles.length)
  await expect.poll(() => cards.evaluateAll(elements => elements.map(element => element.getAttribute('aria-label'))))
    .toEqual(titles.map(title => `Preview ${title}`))
}

async function useKeyboardMenu(control: Locator) {
  await control.focus()
  await control.press('Enter')
}

test('Movies supports discovery, filtered browsing, menus, collections and search', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(300_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  if (process.env.BAANDER_LIVE_CAPACITY_MANIFEST) {
    throw new Error('The movie experience fixture requires the preview managed executor.')
  }

  const fixture = FixtureClient.start('ui/web/tests/e2e/movies/movies-fixture.php')
  const run = `movies-${randomUUID().slice(0, 8)}`
  const context = await browser.newContext({
    baseURL,
    ignoreHTTPSErrors: true,
    hasTouch: true,
    viewport: { width: 1440, height: 1000 },
  })
  const page = await context.newPage()
  const failures: unknown[] = []
  try {
    const manifest = (await fixture.request<MovieFixture>({
      op: 'create',
      run,
      delivery: 'original',
      departure: true,
    })).receipt
    const firstTitle = `Owned playback movie ${manifest.run}`
    const secondTitle = `Owned playback movie ${manifest.successor.run}`
    const collectionName = `Friday Picks ${run}`
    await login(page, manifest.users[0]!)

    await page.goto('/movies')
    await expect(page.locator('main').getByRole('heading', { name: 'Movies', exact: true, level: 1 })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Featured movie' })).toBeVisible()
    const navigation = page.getByRole('navigation')
    await expect(navigation.getByRole('link', { name: 'All Movies', exact: true })).toHaveAttribute('href', '/movies/browse')
    await expect(navigation.getByRole('link', { name: 'Collections', exact: true })).toHaveAttribute('href', '/movies/collections')
    await page.locator('main').getByRole('button', { name: `Resume ${firstTitle}`, exact: true }).click()
    const player = page.getByRole('dialog', { name: firstTitle, exact: true })
    await expect(player).toBeVisible({ timeout: 30_000 })
    await expect.poll(async () => Number(await player.getByRole('slider', { name: 'Seek video' }).getAttribute('aria-valuenow')))
      .toBeGreaterThanOrEqual(12)
    await player.getByRole('button', { name: 'Back', exact: true }).click()
    await expect(player).toBeHidden()
    await page.locator('main').getByRole('link', { name: 'Recently Watched', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Recently Watched', exact: true, level: 1 })).toBeVisible()
    await expect(moviePoster(page, firstTitle)).toBeVisible()
    await page.goBack()
    await page.locator('main').getByRole('link', { name: 'Browse all movies', exact: true }).click()
    await expect(page).toHaveURL(/\/movies\/browse$/)
    await expect(page.getByRole('heading', { name: 'All Movies', exact: true })).toBeVisible()

    const filters = page.getByRole('search', { name: 'Filter movies' })
    await filters.getByLabel('Search movies', { exact: true }).fill(manifest.run)
    await filters.getByLabel('Release year', { exact: true }).fill('2020')
    await filters.getByLabel('Watched state', { exact: true }).selectOption('unwatched')
    await filters.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(page).toHaveURL(url => url.searchParams.get('year') === '2020'
      && url.searchParams.get('watched') === 'unwatched'
      && url.searchParams.get('q') === manifest.run)
    await page.getByLabel('Sort movies', { exact: true }).selectOption('year_desc')
    await expect(page).toHaveURL(url => url.searchParams.get('sort') === 'year_desc'
      && url.searchParams.get('year') === '2020')
    await expect(moviePoster(page, firstTitle)).toBeVisible()
    await expect(moviePoster(page, secondTitle)).toHaveCount(0)
    const filteredUrl = page.url()

    const poster = moviePoster(page, firstTitle)
    await poster.click()
    await expect(page).toHaveURL(filteredUrl)
    await expect(poster).toHaveAttribute('aria-pressed', 'true')
    await poster.press('Enter')
    await expect(page).toHaveURL(new RegExp(`/movies/${manifest.movie.publicId}$`))
    await page.goBack()
    await expect(page).toHaveURL(filteredUrl)
    await expect(filters.getByLabel('Release year', { exact: true })).toHaveValue('2020')
    await expect(page.getByLabel('Sort movies', { exact: true })).toHaveValue('year_desc')
    await expect(moviePoster(page, firstTitle)).toBeFocused()

    await moviePoster(page, firstTitle).click({ button: 'right' })
    const favoriteSaved = page.waitForResponse(response => response.request().method() === 'PUT'
      && response.url().endsWith(`/api/user/movies/loved/${manifest.movie.publicId}`))
    await chooseMenuItem(page, 'Add to Favorites')
    expect((await favoriteSaved).ok()).toBe(true)
    await page.goto('/movies/favorites')
    await expect(page.getByRole('heading', { name: 'Favorites', exact: true, level: 1 })).toBeVisible()
    await expect(moviePoster(page, firstTitle)).toBeVisible()

    await page.goto('/movies/collections')
    await page.getByRole('textbox', { name: 'Collection name', exact: true }).fill(collectionName)
    await page.getByRole('button', { name: 'Create collection', exact: true }).click()
    await expect(page.getByRole('heading', { name: collectionName, exact: true, level: 1 })).toBeVisible()
    const collectionUrl = page.url()

    await page.goto(`/movies/browse?q=${encodeURIComponent(manifest.run)}`)
    await expect(moviePoster(page, firstTitle)).toBeVisible()
    await expect(moviePoster(page, secondTitle)).toBeVisible()
    await addToCollection(page, firstTitle, collectionName)
    await addToCollection(page, secondTitle, collectionName)
    await page.goto(collectionUrl)
    await expectCollectionOrder(page, [firstTitle, secondTitle])
    await page.getByRole('button', { name: `Move ${secondTitle} up`, exact: true }).click()
    await expectCollectionOrder(page, [secondTitle, firstTitle])
    await page.reload()
    await expectCollectionOrder(page, [secondTitle, firstTitle])

    const sidebarSearch = page.getByPlaceholder('Search...', { exact: true })
    await sidebarSearch.fill(manifest.run)
    await sidebarSearch.press('Enter')
    await expect(page).toHaveURL(url => url.pathname === '/search' && url.searchParams.get('scope') === 'movies')
    await expect(page.getByRole('textbox', { name: 'Search movies', exact: true })).toHaveValue(manifest.run)
    await expect(moviePoster(page, firstTitle)).toBeVisible()
    await expect(page.locator('main').getByRole('link', { name: collectionName })).toBeVisible()
    await page.locator('main').getByRole('link', { name: manifest.franchise.name }).click()
    await expect(page).toHaveURL(new RegExp(`/movies/franchises/${manifest.franchise.collectionId}$`))
    await expectCollectionOrder(page, [firstTitle, secondTitle])

    const restrictedContext = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
    const restricted = await restrictedContext.newPage()
    try {
      await login(restricted, manifest.users[1]!)
      await restricted.goto('/movies/favorites')
      await expect(restricted.getByText('Favorite a movie from its menu to find it here.')).toBeVisible()
      await expect(moviePoster(restricted, firstTitle)).toHaveCount(0)
      await restricted.goto(new URL(collectionUrl).pathname)
      await expect(restricted.getByRole('heading', { name: collectionName, exact: true })).toHaveCount(0)
      await expect(restricted.getByRole('alert')).toContainText('Could not load this view.')
      const status = await restricted.evaluate(async path => {
        const modulePath = '/src/shared/api-client/axios-instance.ts'
        const { AXIOS_INSTANCE } = await import(/* @vite-ignore */ modulePath) as {
          AXIOS_INSTANCE: { get(path: string): Promise<{ status: number }> }
        }
        try {
          return (await AXIOS_INSTANCE.get(path)).status
        } catch (error) {
          return (error as { response?: { status?: number } }).response?.status ?? 0
        }
      }, `/api/movies/collections/${new URL(collectionUrl).pathname.split('/').at(-1)}`)
      expect(status).toBe(404)
    } finally {
      await restrictedContext.close()
    }

    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/movies/favorites')
    const touchMenu = movieOptions(page, firstTitle)
    await touchMenu.tap()
    await expect(page.getByRole('menuitem', { name: 'Remove from Favorites', exact: true })).toBeEnabled()
    await page.keyboard.press('Escape')
    await useKeyboardMenu(touchMenu)
    await chooseMenuItem(page, 'Remove from Favorites')
    await expect(moviePoster(page, firstTitle)).toHaveCount(0)
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

    await page.goto(collectionUrl)
    const renamedCollection = `Saturday Picks ${run}`
    await page.getByRole('textbox', { name: 'Collection name', exact: true }).fill(renamedCollection)
    await page.getByRole('button', { name: 'Rename', exact: true }).click()
    await expect(page.getByRole('heading', { name: renamedCollection, exact: true, level: 1 })).toBeVisible()
    await movieOptions(page, secondTitle).click()
    await chooseMenuItem(page, 'Remove from this collection')
    await expectCollectionOrder(page, [firstTitle])
    await page.getByRole('button', { name: 'Delete collection', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm delete', exact: true }).click()
    await expect(page).toHaveURL(/\/movies\/collections$/)
    await page.goto(`/movies/browse?q=${encodeURIComponent(manifest.run)}`)
    await expect(moviePoster(page, firstTitle)).toBeVisible()
    await expect(moviePoster(page, secondTitle)).toBeVisible()
  } catch (error) {
    failures.push(error)
  } finally {
    await context.close().catch(error => failures.push(error))
    try {
      const cleanup = (await fixture.request({ op: 'cleanup', run })).receipt
      expect(cleanup.complete).toBe(true)
    } catch (error) {
      failures.push(error)
    }
    await fixture.close().catch(error => failures.push(error))
    await testInfo.attach('movie-experience-fixtures', {
      body: JSON.stringify(redact({ run, fixtures: fixture.receipts }), null, 2),
      contentType: 'application/json',
    })
  }

  if (failures.length) throw new AggregateError(failures, 'Movie experience or fixture cleanup failed.')
})
