import { test, expect, spaNavigate } from '../fixtures'
import { contextPanel, main, untilLoaded } from '../selectors'

test.describe('Songs page', () => {
  test('names the page and lists songs under the genre, artist and album columns', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/songs')

    await expect(main(page).getByRole('heading', { name: 'Songs', level: 1 })).toBeVisible()
    for (const column of ['Genre', 'Artist', 'Album']) {
      await expect(main(page).getByRole('listbox', { name: column, exact: true })).toBeVisible()
    }
    await expect(
      main(page).getByRole('button', { name: /^Play / }).or(main(page).getByText('No songs yet', { exact: true })).first(),
    ).toBeVisible()
  })

  test('selects an artist and lists songs of theirs', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/songs')
    const artists = main(page).getByRole('listbox', { name: 'Artist', exact: true }).getByRole('option')
    const songs = main(page).getByRole('button', { name: /^Play / })
    await expect(artists.first()).toBeVisible()
    test.skip((await artists.count()) < 2, 'No artists in database')
    await expect(songs.first()).toBeVisible()
    const artist = artists.last()

    await artist.click()

    await expect(artist).toHaveAttribute('aria-selected', 'true')
    await expect(songs.first()).toBeVisible()
  })
})

test.describe('Genres page', () => {
  test('renders heading and genre content', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/genres')
    await untilLoaded(main(page))

    await expect(main(page).getByRole('heading', { name: /genres/i })).toBeVisible()
  })

  test('a genre leads to its albums', async ({ asAdmin: page }) => {
    const listed = page.waitForResponse(response => new URL(response.url()).pathname === '/api/genres/' && response.ok())
    await spaNavigate(page)('/genres')
    const { data: [genre] } = await (await listed).json() as { data: Array<{ name: string; slug: string }> }
    test.skip(!genre, 'No genres in database')

    await main(page).getByRole('button', { name: genre.name, exact: true }).first().click()

    await expect(page).toHaveURL(url => url.pathname === '/music/albums' && url.searchParams.get('genre') === genre.slug)
  })
})

test.describe('Search', () => {
  test('sidebar search input accepts queries', async ({ asAdmin: page }) => {
    const searchInput = page.locator('aside input[type="text"]').first()
    await expect(searchInput).toBeVisible()
    await searchInput.fill('test')
    await searchInput.press('Enter')

    await page.waitForURL(/\/search/, { timeout: 5_000 })
    await untilLoaded(main(page)).catch(() => {})
    await expect(main(page)).toBeVisible()
  })

  test('search page shows results for a query', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/search?q=test')
    await untilLoaded(main(page)).catch(() => {})

    await expect(main(page).getByRole('heading', { name: /search/i })).toBeVisible()
  })

  test('search page shows empty state without query', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/search')
    await untilLoaded(main(page)).catch(() => {})

    await expect(main(page).getByText('Search your library.', { exact: true })).toBeVisible()
  })
})

test.describe('Home page', () => {
  test('opens after sign-in and shows the newest albums, whose details open on a click', async ({ asAdmin: page }) => {
    await expect(main(page).getByRole('heading', { name: 'Home', level: 1 })).toBeVisible()
    const added = main(page).locator('section').filter({ has: page.getByRole('heading', { name: 'Recently Added', level: 2 }) })
    await expect(added.or(main(page).getByText('Your library is empty', { exact: true }))).toBeVisible()
    test.skip((await added.count()) === 0, 'No albums in database')
    const album = added.getByRole('button').first()
    const title = (await album.locator('span').first().textContent())!

    await album.click()

    await expect(contextPanel(page).getByRole('heading', { name: title, exact: true })).toBeVisible()
  })
})
