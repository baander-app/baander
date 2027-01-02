import { expect, test, type Page } from '@playwright/test'
import { box, leaveFixture, PHONE, reachFixture } from './reader-page'
import { serveSampleTitles, TITLE_ID, TITLE_PATH } from './sample-titles'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const card = (page: Page, name: string) => page.getByRole('article', { name, exact: true })
const names = (page: Page) => page.getByRole('article').evaluateAll(cards => cards.map(({ ariaLabel }) => ariaLabel))
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })

async function openTitle(page: Page, address = TITLE_PATH) {
  const shelf = await serveSampleTitles(page)
  await page.goto(address)
  await expect(page.getByRole('heading', { name: 'Sample Weekly' })).toBeVisible()
  await expect(page.getByRole('article').first()).toBeVisible()

  return shelf
}

test('shows the issues from the oldest on, and the unread ones alone, also after a reload', async ({ page }) => {
  await openTitle(page)
  await expect(page.getByRole('heading', { level: 2 })).toHaveText(['2027', '2026'])

  await button(page, 'Newest first').click()
  await page.getByRole('menuitemradio', { name: 'Oldest first' }).click()
  await expect(page.getByRole('heading', { level: 2 })).toHaveText(['2026', '2027'])

  await button(page, 'Unread').click()
  await expect(page.getByRole('article')).toHaveCount(11)
  expect(new URL(page.url()).search).toBe('?sort=date_asc&unread=true')

  await page.reload()
  await expect(page.getByRole('article')).toHaveCount(11)
  await expect(button(page, 'Unread')).toHaveAttribute('aria-pressed', 'true')
  await expect(button(page, 'Oldest first')).toBeVisible()
  await expect(page.getByRole('article').last()).toHaveAccessibleName('January 14, 2027')
})

test('marks all issues as read after a question, and Undo brings them back with their pages', async ({ page }) => {
  const shelf = await openTitle(page, `${TITLE_PATH}?unread=true`)
  await expect(page.getByText('16 issues, 11 unread')).toBeVisible()

  await button(page, 'Mark all as read').click()
  const question = page.getByRole('dialog', { name: 'Mark 11 issues as read?' })
  await expect(question).toHaveAccessibleDescription('You lose your place in 3 of them.')
  await page.keyboard.press('Escape')
  await expect(question).toHaveCount(0)
  await expect(button(page, 'Mark all as read')).toBeFocused()

  await page.keyboard.press('Enter')
  await question.getByRole('button', { name: 'Mark as read' }).click()
  await expect(page.getByText('You have read all issues of this title.')).toBeVisible()
  await expect(page.getByText('16 issues', { exact: true })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Sample Weekly' })).toBeFocused()

  await button(page, 'Undo').click()
  await expect(page.getByText('11 issues are unread again')).toBeVisible()
  await expect(page.getByRole('article')).toHaveCount(11)
  await expect(page.getByText('Page 14 of 100')).toBeVisible()
  expect(shelf.undone).toMatchObject([{ issues: 11, places: [{ page: 14 }, { page: 17 }, { page: 21 }] }])
})

test('shows all issues again from the empty filter', async ({ page }) => {
  await openTitle(page, `${TITLE_PATH}?unread=true`)
  await button(page, 'Mark all as read').click()
  await button(page, 'Mark as read').click()
  await button(page, 'Show all issues').press('Enter')

  await expect(page.getByRole('article')).toHaveCount(16)
  await expect(button(page, 'Unread')).toBeFocused()
  await expect(button(page, 'Unread')).toHaveAttribute('aria-pressed', 'false')
})

test('leads the keyboard from an issue that goes to the next one', async ({ page }) => {
  await openTitle(page, `${TITLE_PATH}?unread=true`)
  await button(page, 'Preview Sample Weekly, January 7, 2027').focus()
  await card(page, 'January 7, 2027').click({ button: 'right' })
  await page.getByRole('menuitem', { name: 'Mark as read' }).click()

  await expect(card(page, 'January 7, 2027')).toHaveCount(0)
  await expect(button(page, 'Preview Sample Weekly, December 31, 2026')).toBeFocused()
})

test('puts a loved title first on the home of Reading alone', async ({ page }) => {
  await serveSampleTitles(page)
  await page.goto('/reading')
  const titles = page.getByRole('region', { name: 'Titles', exact: true })
  const first = titles.getByRole('article').first()
  await expect(first).toHaveAccessibleName('Brew & Bake')

  await titles.getByRole('article', { name: 'Sample Weekly' }).click({ button: 'right' })
  await page.getByRole('menuitem', { name: 'Add to Favorites' }).click()
  await expect(first).toHaveAccessibleName('Sample Weekly')

  await page.getByRole('link', { name: 'All titles' }).click()
  await expect(page.getByRole('heading', { name: 'All titles' })).toBeVisible()
  await expect(card(page, 'Sample Weekly')).toBeVisible()
  expect(await names(page)).toEqual(['Brew & Bake', 'Harbour Notes', 'Nordic Garden', 'Sample Weekly'])

  await page.getByRole('link', { name: 'Sample Weekly' }).click()
  await expect(button(page, 'Favorite')).toHaveAttribute('aria-pressed', 'true')
  await button(page, 'Favorite').click()
  await expect(button(page, 'Favorite')).toHaveAttribute('aria-pressed', 'false')
})

test('asks from the menu of a title, and leaves the page usable after it', async ({ page }) => {
  const shelf = await serveSampleTitles(page)
  await page.goto('/reading/publications')
  await card(page, 'Harbour Notes').click({ button: 'right' })
  await page.getByRole('menuitem', { name: 'Mark all as read' }).click()

  const question = page.getByRole('dialog', { name: 'Mark 3 issues as read?' })
  await expect(question).toBeVisible()
  await expect(question).not.toContainText('You lose')
  await question.getByRole('button', { name: 'Mark as read' }).click()

  await expect(page.getByText('3 issues were marked as read')).toBeVisible()
  await expect(card(page, 'Harbour Notes').getByText('Read', { exact: true })).toBeVisible()
  await expect(button(page, 'Preview the newest issue of Harbour Notes')).toBeFocused()
  await page.getByRole('link', { name: 'Sample Weekly' }).click()
  await expect(page).toHaveURL(new RegExp(`${TITLE_ID}$`))
  expect(shelf.undone).toEqual([])
})

test('keeps the order, the filter and the mark in one row on a phone', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await openTitle(page)
  await expect(button(page, 'Favorite')).toBeInViewport({ ratio: 1 })

  const { y } = await box(button(page, 'Newest first'))
  for (const name of ['Newest first', 'Unread', 'Mark all as read']) {
    await expect(button(page, name)).toBeInViewport({ ratio: 1 })
    expect((await box(button(page, name))).y).toBe(y)
  }
})

test('shows the whole name on a phone, and the three choices in one row whatever stands before them', async ({ page }) => {
  const shelf = await serveSampleTitles(page)
  shelf.titles = shelf.titles.map(title => title.publicId === TITLE_ID ? { ...title, title: 'The Harbour and Garden Review' } : title)
  // An issue without a date or a number leaves the button that goes on with few words.
  shelf.editions = shelf.editions.map(edition => edition.reading.page === null ? edition : { ...edition, date: null })
  for (const width of [PHONE.width, 375]) {
    await page.setViewportSize({ width, height: PHONE.height })
    await page.goto(TITLE_PATH)
    await expect(page.getByRole('link', { name: 'Continue, page 14' })).toBeVisible()
    const name = page.getByRole('heading', { name: 'The Harbour and Garden Review' })
    expect(await name.evaluate(({ scrollWidth, clientWidth }) => scrollWidth - clientWidth)).toBe(0)
    expect((await box(name)).height).toBeGreaterThan(40)
    const rows = await Promise.all(['Newest first', 'Unread', 'Mark all as read'].map(choice => box(button(page, choice))))
    expect(new Set(rows.map(({ y }) => y)).size).toBe(1)
    await expect(button(page, 'Mark all as read')).toBeInViewport({ ratio: 1 })
    await expect(button(page, 'Favorite')).toBeInViewport({ ratio: 1 })
  }
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('has rows of 44 px in its menus', async ({ page }) => {
    await serveSampleTitles(page)
    await page.goto(TITLE_PATH)
    await page.getByRole('button', { name: 'Newest first' }).tap()
    const row = page.getByRole('menuitemradio', { name: 'Oldest first' })
    // The menu grows to its size as it opens.
    await expect.poll(async () => (await box(row)).height).toBeGreaterThanOrEqual(44)
  })
})

test('keeps what follows in its place when the row of begun issues arrives', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await serveSampleTitles(page)
  const gate = Promise.withResolvers<void>()
  await page.route('**/api/user/continue-reading*', async route => {
    await gate.promise
    await route.fallback()
  })
  await page.goto('/reading')
  await expect(page.getByRole('status', { name: 'Loading what you are reading' })).toBeVisible()
  const titles = page.getByRole('heading', { name: 'Titles' })
  const { y } = await box(titles)
  gate.resolve()
  await expect(page.getByRole('link', { name: /^Continue Sample Weekly/ }).first()).toBeVisible()
  expect(Math.abs((await box(titles)).y - y)).toBeLessThan(24)
})
