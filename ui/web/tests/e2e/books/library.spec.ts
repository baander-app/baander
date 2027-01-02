import { expect, test } from '@playwright/test'
import { box, leaveFixture, PHONE, reachFixture, share, slider, wordsInSight } from './book-page'
import { BOOK_ID, serveSampleBooks } from './sample-library'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

test('shows what the member is reading, then authors, series and all titles', async ({ page }) => {
  await serveSampleBooks(page, { place: { section: 3, character: 400 } })
  await page.goto('/reading/books')
  await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Continue reading', 'Authors', 'Series', 'All titles'])
  await expect(page.getByRole('region', { name: 'All titles' }).getByRole('article')).toHaveCount(5)
  await expect(page.getByRole('article', { name: /^Stormfloden/ })).toContainText('Protected against copying')

  await page.getByRole('link', { name: 'Kysten' }).click()
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Kysten')
  await expect(page.getByRole('article')).toHaveCount(3)
  await expect(page.getByRole('article', { name: /^Havnen/ })).toContainText('Book 2')
})

test('goes on with a book at one press, and to a chapter from its page', async ({ page }) => {
  await serveSampleBooks(page, { place: { section: 3, character: 400 } })
  await page.goto('/reading/books')
  await page.getByRole('link', { name: 'Continue Fyrmesteren by Ghita Nørby' }).click()
  await expect(slider(page)).toHaveAttribute('aria-valuetext', /^The Harbour/)

  await page.goto(`/reading/books/${BOOK_ID}`)
  await expect(page.getByRole('button', { name: /^The Harbour/ })).toHaveAttribute('aria-current', 'location')
  await page.getByRole('button', { name: /^The Lamp/ }).click()
  await wordsInSight(page, 'The Lamp')
})

test('gives the focus back to the card of a book that is closed, and names the open book in the tab', async ({ page }) => {
  await serveSampleBooks(page, { place: { section: 3, character: 400 } })
  await page.goto('/reading/books')
  const card = page.getByRole('link', { name: 'Continue Fyrmesteren by Ghita Nørby' })
  await card.focus()
  await page.keyboard.press('Enter')
  await expect(slider(page)).toHaveAttribute('aria-valuetext', /^The Harbour/)
  await expect(page).toHaveTitle('Fyrmesteren · Bånder')
  await page.keyboard.press('Escape')
  await expect(card).toBeFocused()

  await card.click()
  await expect(slider(page)).toBeAttached()
  await page.goBack()
  await expect(card).toBeFocused()
})

test('has the chapters of a book as one stop of the Tab key, with arrows inside', async ({ page }) => {
  await serveSampleBooks(page, { place: { section: 3, character: 400 } })
  await page.goto(`/reading/books/${BOOK_ID}`)
  const chapter = (name: RegExp) => page.getByRole('button', { name })
  await page.getByRole('link', { name: 'Continue', exact: true }).focus()
  await page.keyboard.press('Tab')
  await expect(chapter(/^The Harbour/)).toBeFocused()
  await page.keyboard.press('ArrowUp')
  await expect(chapter(/^The Road North/)).toBeFocused()
  await page.keyboard.press('End')
  await expect(chapter(/^The Lamp/)).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  await expect(page.getByRole('link', { name: 'Continue', exact: true })).toBeFocused()
})

test('finds words inside of books and opens the passage', async ({ page }) => {
  await serveSampleBooks(page)
  await page.goto('/reading?q=glassblower')
  const found = page.getByRole('article', { name: /^Fyrmesteren/ })
  await expect(found).toContainText(/The Lamp,\s\d+\s%/)
  await found.getByRole('link', { name: /glassblower/ }).click()

  await wordsInSight(page, 'glassblower')
  await expect(page.getByText('1 find on these pages')).toBeAttached()
})

test('opens the list of finds beside the pages when a book has more of them', async ({ page }) => {
  await serveSampleBooks(page)
  await page.goto('/reading?q=harbour')
  await page.getByRole('link', { name: 'All finds in this book' }).click()
  await expect(share(page)).toBeAttached()

  await expect(page.getByRole('complementary').getByText(/^\d+ finds$/)).toBeVisible()
})

test('lists the marks of all books, and takes one away with the way back', async ({ page }) => {
  const server = await serveSampleBooks(page, {
    marks: [{ publicId: 'one', kind: 'highlight', section: 2, start: 0, end: 14, text: 'The Road North', color: 'blue', note: 'The title' }],
  })
  await page.goto('/reading/bookmarks')
  await page.getByRole('button', { name: /^Actions for the highlight in The Road North/ }).click()
  await page.getByRole('menuitem', { name: 'Remove the highlight' }).click()
  await expect.poll(() => server.marks).toEqual([])
  await page.getByRole('button', { name: 'Undo' }).click()

  await expect.poll(() => server.marks).toMatchObject([{ color: 'blue', note: 'The title' }])
})

for (const address of ['/reading/books', '/reading', '/reading/books/authors', '/reading/bookmarks', `/reading/books/${BOOK_ID}`, '/reading?q=harbour']) {
  test(`fits a phone at ${address.replace(BOOK_ID, ':book')}`, async ({ page }) => {
    await page.setViewportSize(PHONE)
    await serveSampleBooks(page, { place: { section: 3, character: 400 } })
    await page.goto(address)
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
    await page.waitForLoadState('networkidle')

    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(PHONE.width)
  })
}

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('has room for a finger on the buttons of all books and of one book', async ({ page }) => {
    await serveSampleBooks(page, { place: { section: 3, character: 0 } })
    for (const [address, names] of [
      ['/reading/books', ['Favorites', 'Title']],
      [`/reading/books/${BOOK_ID}`, ['Back', 'Favorite', 'Details', 'Continue']],
    ] as const) {
      await page.goto(address)
      for (const name of names) {
        const control = page.getByRole('button', { name, exact: true }).or(page.getByRole('link', { name, exact: true })).first()
        const { width, height } = await box(control)
        expect(Math.min(width, height), name).toBeGreaterThanOrEqual(44)
      }
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(PHONE.width)
  })
})
