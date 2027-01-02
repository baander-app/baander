import { test, expect, catalogAlbum, catalogSong } from '../styling/fixtures'
import { spaNavigate } from '../fixtures'
import { sidebar, main, contextPanel } from '../selectors'

test.describe('Sidebar', () => {
  test('renders sidebar with logo and search', async ({ asAdmin: page }) => {
    await expect(sidebar(page)).toBeVisible()
    await expect(sidebar(page).getByText('Bånder', { exact: true })).toBeVisible()
    await expect(sidebar(page).getByPlaceholder('Search...')).toBeVisible()
    await expect(sidebar(page).getByRole('link', { name: 'Home', exact: true })).toHaveAttribute('aria-current', 'page')
  })

  test('sidebar search navigates to search page', async ({ asAdmin: page }) => {
    const search = sidebar(page).getByPlaceholder('Search...')
    await search.fill('test query')
    await search.press('Enter')
    await expect(page).toHaveURL((url) => url.pathname === '/search' && url.searchParams.get('q') === 'test query' && url.searchParams.get('scope') === 'music')
    await expect(main(page).getByRole('heading', { name: 'Search', exact: true, level: 1 })).toBeVisible()
  })

  test('the sidebar editor opens from the settings, and Escape leads back to its button', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/settings')
    const open = main(page).getByRole('button', { name: 'Edit sidebar', exact: true })
    await open.click()
    const editor = page.getByRole('dialog', { name: 'Customize sidebar', exact: true })
    await expect(editor.getByRole('combobox', { name: 'Media type', exact: true })).toBeVisible()
    await expect(editor.getByRole('button', { name: 'Save changes', exact: true })).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(editor).toBeHidden()
    await expect(open).toBeFocused()
  })

  test('sidebar album link reaches the albums page', async ({ asAdmin: page }) => {
    await sidebar(page).getByRole('link', { name: 'Albums', exact: true }).click()
    await expect(page).toHaveURL(/\/music\/albums$/)
    await expect(main(page).getByRole('heading', { name: 'Albums', exact: true, level: 1 })).toBeVisible()
    await expect(sidebar(page).getByRole('link', { name: 'Albums', exact: true })).toHaveAttribute('aria-current', 'page')
    await expect(sidebar(page).getByRole('link', { name: 'Home', exact: true })).not.toHaveAttribute('aria-current', 'page')
  })

  test('the footer leads to the settings and the admin area, and notifications stand at its right end', async ({ asAdmin: page }) => {
    const footer = sidebar(page).getByRole('navigation', { name: 'Settings and notifications', exact: true })
    await expect(footer.getByRole('link')).toHaveText(['Settings', 'Admin'])
    await expect(footer.getByRole('link', { name: 'Admin', exact: true })).toHaveAttribute('href', '/admin')
    const [admin, bell] = await Promise.all([
      footer.getByRole('link', { name: 'Admin', exact: true }).boundingBox(),
      footer.getByRole('button').boundingBox(),
    ])
    expect(bell!.x).toBeGreaterThanOrEqual(admin!.x + admin!.width)
    expect(Math.abs((bell!.y + bell!.height / 2) - (admin!.y + admin!.height / 2))).toBeLessThanOrEqual(1)
  })

  test('admin destination is available to the admin account', async ({ asAdmin: page }) => {
    await spaNavigate(page)('/settings')
    await expect(main(page).getByRole('link', { name: 'Admin', exact: true })).toBeVisible()
  })
})

test.describe('Context Panel', () => {
  test('context panel exposes all tabs', async ({ asAdmin: page }) => {
    await expect(contextPanel(page)).toBeVisible()
    await expect(contextPanel(page).getByRole('tab')).toHaveCount(3)
    for (const name of ['Queue', 'Lyrics', 'Details']) {
      await expect(contextPanel(page).getByRole('tab', { name, exact: true })).toBeVisible()
    }
  })

  test('empty catalog shows the empty message', async ({ emptyCatalog: page }) => {
    await expect(main(page).getByText('Your library is empty', { exact: true })).toBeVisible()
  })

  test('selecting a populated album opens details and track controls', async ({ populatedCatalog: page }) => {
    await spaNavigate(page)('/music/albums')
    await expect(main(page).getByRole('heading', { name: 'Albums', exact: true, level: 1 })).toBeVisible()
    await main(page).getByRole('button', { name: new RegExp(catalogAlbum.title) }).click()
    await expect(contextPanel(page).getByText(catalogAlbum.title, { exact: true })).toBeVisible()
    await expect(contextPanel(page).getByText(catalogSong.title, { exact: true })).toBeVisible()
    await expect(contextPanel(page).getByRole('button', { name: 'Play', exact: true })).toBeEnabled()
  })
})

test('the first stop of the Tab key leads past the navigation to the content', async ({ populatedCatalog: page }) => {
  const skip = page.getByRole('link', { name: 'Skip to content', exact: true })
  for (const path of ['/music/albums', `/music/albums/${catalogAlbum.publicId}`, '/admin']) {
    await spaNavigate(page)(path)
    await expect(main(page).getByRole('heading', { level: 1 }).first()).toBeVisible()
    // Nothing that takes the focus stands before it, whatever had the focus last.
    await expect(page.locator('a[href], button, input, [tabindex="0"]').first()).toHaveText('Skip to content')
    await sidebar(page).getByRole('link').first().focus()
    await page.keyboard.press('Shift+Tab')
    await expect(skip).toBeFocused()
    await expect(skip).toHaveCSS('clip-path', 'none')
    await page.keyboard.press('Enter')
    await expect(main(page)).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(main(page).locator(':focus')).toHaveCount(1)
    await expect(main(page)).not.toHaveAttribute('tabindex')
  }
})

test('keyboard shortcuts help opens with ? key', async ({ asAdmin: page }) => {
  await main(page).getByRole('heading', { name: 'Home', exact: true, level: 1 }).click()
  await page.keyboard.press('Shift+?')
  await expect(page.getByRole('dialog', { name: 'Keyboard shortcuts' })).toBeVisible()
})
