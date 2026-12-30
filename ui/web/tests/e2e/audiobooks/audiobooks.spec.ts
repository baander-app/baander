import { expect, test, type BrowserContext, type Page } from '@playwright/test'
import { LONG_BOOK, OTHER_BOOK, serveSampleBooks } from './sample-books'

const BOOK_PATH = `/audiobooks/books/${LONG_BOOK}`
const PHONE = { width: 390, height: 844 }

// WebKit cannot map a host name to the loopback, so its fixture requests are answered from the loopback server.
test.beforeEach(async ({ context, baseURL }, testInfo) => {
  if (testInfo.project.name === 'webkit') await reachLoopback(context, baseURL!)
})

async function reachLoopback(context: BrowserContext, baseURL: string) {
  const fixture = new URL(baseURL)
  await context.route(url => url.host === fixture.host, async route => {
    const target = new URL(route.request().url())
    target.hostname = '127.0.0.1'
    await route.fulfill({ response: await route.fetch({ url: target.href }) })
  })
}

const chapters = (page: Page) => page.getByRole('list', { name: 'Chapters' })
const chapter = (page: Page, number: number) => chapters(page).getByRole('button', { name: new RegExp(`^Stretch ${number} `) })
const played = (page: Page) => page.evaluate(() => document.documentElement.dataset.played)

/** Opens a correction of the long book from its details with the keyboard alone. */
async function openCorrection(page: Page, name: string) {
  await page.goto(`${BOOK_PATH}?details`)
  const opener = page.getByRole('complementary', { name: 'Details' }).getByRole('button', { name })
  await opener.focus()
  await page.keyboard.press('Enter')

  return { opener, dialog: page.getByRole('dialog', { name }) }
}

test('opens 600 chapters at the place of the member and draws only those in sight', async ({ page }) => {
  await serveSampleBooks(page)
  await page.goto(BOOK_PATH)
  await expect(chapter(page, 401)).toHaveAttribute('aria-current', 'true')
  await expect(chapter(page, 401)).toBeInViewport()
  await expect(chapter(page, 401)).toContainText('20:00:00')
  const rows = chapters(page).getByRole('listitem')
  expect(await rows.count()).toBeLessThan(60)

  await chapter(page, 401).hover()
  // Firefox moves by a page at most for each turn of the wheel.
  await expect(async () => {
    await page.mouse.wheel(0, 2_000)
    await expect(chapter(page, 600)).toBeInViewport({ timeout: 50 })
  }).toPass({ intervals: [20] })
  expect(await rows.count()).toBeLessThan(60)

  // The Tab key finds the list although its row in the tab order was scrolled away.
  await page.getByRole('button', { name: 'Continue' }).focus()
  await page.keyboard.press('Tab')
  await expect(chapter(page, 401)).toBeFocused()
  await page.keyboard.press('ArrowDown')
  await expect(chapter(page, 402)).toBeFocused()
  await expect(chapter(page, 402)).toBeInViewport({ ratio: 1 })
  await page.keyboard.press('Enter')
  expect(await played(page)).toBe(`${LONG_BOOK} from ${20 * 3600 + 180}`)
})

test('goes on with a started book, and takes it off the shelf once it is marked as finished', async ({ page }) => {
  const server = await serveSampleBooks(page)
  await page.goto('/audiobooks')
  const shelf = page.getByRole('region', { name: 'Continue Listening' })
  await shelf.getByRole('button', { name: 'Continue The Long Road by Nora Ellis' }).click()
  expect(await played(page)).toBe(`${LONG_BOOK} from where it stopped`)

  await shelf.getByRole('article', { name: 'The Long Road by Nora Ellis' }).click({ button: 'right' })
  await page.getByRole('menuitem', { name: 'Mark as finished' }).click()

  await expect(shelf.getByText('Nothing to continue yet.')).toBeVisible()
  await expect(page.getByRole('region', { name: 'Recently added' }).getByText('Finished')).toBeVisible()
  expect(server.writes).toEqual([{ path: `/api/audiobooks/${LONG_BOOK}/finished`, body: { finished: true } }])
})

test('shows all of a tall cover in its square place', async ({ page }) => {
  await serveSampleBooks(page)
  await page.goto('/audiobooks/books')
  const cover = page.getByRole('button', { name: 'Preview The Long Road by Nora Ellis', exact: true })
  const picture = cover.locator('img')
  await expect(picture).toBeVisible()

  const place = (await cover.boundingBox())!
  expect(place.width / place.height).toBeCloseTo(1, 1)
  expect(await picture.evaluate(image => getComputedStyle(image).objectFit)).toBe('contain')
})

test('joins two books by keyboard, and stays in the dialog when the server refuses', async ({ page }) => {
  const server = await serveSampleBooks(page)
  server.refusal = { status: 422, message: 'A book stays in its library.' }
  const { opener, dialog } = await openCorrection(page, 'Join with another book')
  await expect(dialog.getByRole('textbox', { name: 'Find the other book' })).toBeFocused()
  const other = dialog.getByRole('radio', { name: /second half/ })
  await expect(other).toBeVisible()
  await other.focus()
  await page.keyboard.press('Space')
  await page.keyboard.press('Enter')

  await expect(dialog.getByRole('group', { name: 'The book that stays' })).toContainText('The Long Road')
  await expect(dialog.getByRole('button', { name: 'Back' })).toBeFocused()
  await dialog.getByRole('button', { name: 'Join books' }).focus()
  await page.keyboard.press('Enter')
  await expect(dialog.getByRole('alert')).toHaveText('A book stays in its library.')

  // The button lost the focus while the request ran, and the keyboard is still in the dialog.
  await page.keyboard.press('Tab')
  await expect(dialog.locator(':focus')).toHaveCount(1)
  server.refusal = null
  await dialog.getByRole('button', { name: 'Join books' }).focus()
  await page.keyboard.press('Enter')
  await expect(dialog).toBeHidden()
  await expect(opener).toBeFocused()
  expect(server.writes).toEqual([{ path: `/api/admin/audiobooks/${LONG_BOOK}/join`, body: { audiobook: OTHER_BOOK } }])
})

test('splits off the files between two presses, the second with Shift, and names the new book', async ({ page }) => {
  const server = await serveSampleBooks(page)
  const { opener, dialog } = await openCorrection(page, 'Split book')
  await dialog.getByRole('checkbox', { name: '002.mp3' }).click()
  await dialog.getByText('005.mp3').click({ modifiers: ['Shift'] })
  await expect(dialog.getByRole('status')).toHaveText('4 files, 1 h')
  expect(await dialog.getByRole('listitem').count()).toBeLessThan(40)
  await dialog.getByRole('button', { name: 'Next' }).click()
  await dialog.getByRole('button', { name: 'Split book' }).click()

  const naming = page.getByRole('dialog', { name: 'Name the new book' })
  await expect(naming.getByRole('textbox', { name: 'Title' })).toBeFocused()
  await naming.getByRole('textbox', { name: 'Title' }).fill('The Short Road')
  await page.keyboard.press('Enter')
  await expect(naming).toBeHidden()
  await expect(opener).toBeFocused()
  expect(server.writes).toEqual([
    { path: `/api/admin/audiobooks/${LONG_BOOK}/split`, body: { files: ['file-2', 'file-3', 'file-4', 'file-5'] } },
    { path: '/api/admin/audiobooks/sampleBook00000000003', body: { title: 'The Short Road' } },
  ])
})

test('keeps the names and the buttons of a book apart on a phone', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await serveSampleBooks(page)
  await page.goto(BOOK_PATH)
  const heading = page.getByRole('heading', { name: 'The Long Road' })
  const button = page.getByRole('button', { name: 'Continue' })
  await expect(heading).toBeVisible()

  const [names, actions] = [(await heading.boundingBox())!, (await button.boundingBox())!]
  expect(actions.y).toBeGreaterThan(names.y + names.height)
  expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(0)
})
