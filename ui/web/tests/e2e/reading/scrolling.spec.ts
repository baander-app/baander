import { expect, test, type Page } from '@playwright/test'
import { announced, box, leaveFixture, openIssue, PHONE, picture, reachFixture, restingBox } from './reader-page'
import { SMALL, type SampleIssue } from './sample-issue'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })
const panel = (page: Page) => page.getByRole('dialog', { name: 'View' })
const scrolled = (page: Page) => page.locator('[data-page-strip]')
const top = (page: Page) => scrolled(page).evaluate(element => element.scrollTop)
/** How far below the upper edge of the pages one of them begins. */
const below = async (page: Page, number: number) => (await box(picture(page, number))).y - (await box(scrolled(page))).y

async function choosePages(page: Page, name: string) {
  await button(page, 'View').click()
  await panel(page).getByRole('radiogroup', { name: 'Pages' }).getByRole('radio', { name, exact: true }).click()
  await page.keyboard.press('Escape')
  await expect(panel(page)).toHaveCount(0)
}

async function openScrolled(page: Page, issue: SampleIssue) {
  const server = await openIssue(page, issue)
  await expect(picture(page, issue.readPage ?? 1)).toBeVisible()
  await choosePages(page, 'Scroll')
  await expect(scrolled(page)).toBeVisible()

  return server
}

/** Turns the wheel over the pages until they have moved that far. */
async function wheel(page: Page, by: number) {
  const before = await top(page)
  const { x, y, width, height } = await box(scrolled(page))
  await page.mouse.move(x + width / 2, y + height / 2)
  await page.mouse.wheel(0, by)
  // A page may begin between two pixels, where the browser does not stop.
  await expect.poll(async () => Math.abs(await top(page) - before - by)).toBeLessThanOrEqual(1)
}

test('opens where the pages stood, keeps the page when they turn again, and remembers the choice', async ({ page }) => {
  await openScrolled(page, { pageCount: 40, readPage: 12 })
  await expect.poll(() => below(page, 12)).toBeCloseTo(0, 0)
  await button(page, 'View').click()
  // One width, and no pairs.
  await expect(panel(page).getByRole('radiogroup', { name: /^Size/ })).toHaveCount(0)
  await expect(panel(page).getByRole('switch', { name: 'Move pairs by one page' })).toHaveCount(0)
  await page.keyboard.press('Escape')

  await page.reload()
  await expect(scrolled(page)).toBeVisible()
  await expect.poll(() => below(page, 12)).toBeCloseTo(0, 0)
  await choosePages(page, 'One page')
  await expect(announced(page)).toHaveText('Page 12 of 40')
})

test('follows the wheel, and the keys by a quarter and by 85 % of the window', async ({ page }) => {
  const server = await openScrolled(page, { pageCount: 40, readPage: 12 })
  const { height } = await box(scrolled(page))
  const start = await top(page)
  await page.keyboard.press('PageDown')
  await expect.poll(async () => (await top(page) - start) / height).toBeCloseTo(0.85, 2)
  await page.keyboard.press('ArrowDown')
  await expect.poll(async () => (await top(page) - start) / height).toBeCloseTo(1.1, 2)
  await page.keyboard.press('ArrowUp')
  await page.keyboard.press('PageUp')
  await expect.poll(async () => Math.abs(await top(page) - start)).toBeLessThanOrEqual(2)

  for (let notch = 0; notch < 15; notch++) await wheel(page, 200)
  await expect(announced(page)).not.toHaveText('Page 12 of 40')
  await expect.poll(() => server.reports.length).toBeGreaterThan(0)
})

test('loads the pages in sight and near it, and holds no others', async ({ page }) => {
  const server = await openScrolled(page, { comic: true, pageCount: 200, readPage: 1 })
  await page.keyboard.press('End')
  await expect(announced(page)).toHaveText('Page 200 of 200')
  await expect(picture(page, 200)).toBeVisible()
  const loaded = new Set(server.pictures.filter(({ width }) => width !== SMALL).map(({ page: number }) => number))
  expect(loaded.size).toBeLessThan(20)
  expect(await page.locator('[data-page-strip] [data-page]').count()).toBeLessThanOrEqual(8)
  await expect(page.locator('[data-page-strip] [data-page="1"]')).toHaveCount(0)
})

test('goes to a page by the slider, a bookmark and the way back', async ({ page }) => {
  await openScrolled(page, { pageCount: 40, readPage: 12, marks: [{ page: 30, note: null }] })
  await page.keyboard.press('o')
  const lists = page.getByRole('complementary', { name: 'Pages, bookmarks and search' })
  await lists.getByRole('tab', { name: 'Bookmarks' }).click()
  await lists.getByRole('button', { name: /^Page 30/ }).first().click()
  await expect(announced(page)).toHaveText('Page 30 of 40, bookmarked')
  await expect.poll(() => below(page, 30)).toBeCloseTo(0, 0)
  await expect(page.locator('[data-sign="30"]')).toBeVisible()
  await page.keyboard.press('Backspace')
  await expect(announced(page)).toHaveText('Page 12 of 40')
  await expect.poll(() => below(page, 12)).toBeCloseTo(0, 0)
  await page.getByRole('slider', { name: 'Page' }).focus()
  await page.keyboard.press('End')
  await expect(announced(page)).toHaveText('Page 40 of 40')
})

test('calls the issue read with the end of its last page, and not before', async ({ page }) => {
  const server = await openScrolled(page, { pageCount: 6, readPage: 4 })
  await wheel(page, 300)
  await page.keyboard.press('PageDown')
  await expect.poll(() => server.reports.length).toBeGreaterThan(0)
  expect(server.reports.every(report => report.page < 6)).toBe(true)
  for (let press = 0; press < 8; press++) await page.keyboard.press('PageDown')
  await expect.poll(() => server.reports.at(-1)?.page).toBe(6)
})

test('scrolls a title from right to left down like any other', async ({ page }) => {
  await openScrolled(page, { comic: true, rightToLeft: true, pageCount: 20, readPage: 3 })
  const start = await top(page)
  await page.keyboard.press('ArrowLeft')
  await expect.poll(() => top(page)).toBeGreaterThan(start + 100)
  // Measured at once, since the pages are still on their way.
  const [first, second] = await scrolled(page).evaluate(element => [3, 4].map(number => (
    element.querySelector(`[data-page="${number}"]`)!.getBoundingClientRect().toJSON() as DOMRect
  )))
  expect(second.top).toBeCloseTo(first.bottom + 8, 0)
  expect(second.left).toBeCloseTo(first.left, 0)
})

test('enlarges around the place of a double click, scrolls on at that size, and goes back', async ({ page }) => {
  await openScrolled(page, { comic: true, pageCount: 20, readPage: 3 })
  const before = await restingBox(picture(page, 3))
  const at = { x: before.x + before.width * 0.4, y: before.y + before.height * 0.3 }
  await page.mouse.dblclick(at.x, at.y)
  await expect.poll(async () => (await box(picture(page, 3))).width).toBeCloseTo(before.width * 2.5, 0)
  const larger = await restingBox(picture(page, 3))
  expect((at.x - larger.x) / larger.width).toBeCloseTo(0.4, 1)
  expect((at.y - larger.y) / larger.height).toBeCloseTo(0.3, 1)
  await wheel(page, 300)
  expect((await box(picture(page, 3))).width).toBeCloseTo(before.width * 2.5, 0)
  await page.mouse.dblclick(at.x, at.y)
  await expect.poll(async () => (await box(picture(page, 3))).width).toBeCloseTo(before.width, 0)
})

test('reads text by turns, one page after the other', async ({ page }) => {
  await openScrolled(page, { pageCount: 12, readPage: 4 })
  await button(page, 'View').click()
  await panel(page).getByRole('switch', { name: 'Read as text' }).click()
  await page.keyboard.press('Escape')
  const text = page.locator('[data-page-text]')
  await expect(text.getByRole('heading', { level: 2 })).toHaveText(['Page 4'])
  await text.getByRole('button', { name: 'Next page' }).click()
  await expect(text.getByRole('heading', { level: 2 })).toHaveText(['Page 5'])
  await button(page, 'View').click()
  await panel(page).getByRole('switch', { name: 'Read as text' }).click()
  await page.keyboard.press('Escape')
  await expect.poll(() => below(page, 5)).toBeCloseTo(0, 0)
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('follows the finger, and two fingers enlarge', async ({ page, browserName }) => {
    test.skip(browserName !== 'chromium', 'Playwright moves fingers through the DevTools protocol of Chromium alone.')
    await openScrolled(page, { pageCount: 40, readPage: 12 })
    const session = await page.context().newCDPSession(page)
    const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', points: [number, number][]) => (
      session.send('Input.dispatchTouchEvent', { type, touchPoints: points.map(([x, y], id) => ({ x, y, id })) })
    )
    const start = await top(page)
    await touch('touchStart', [[195, 600]])
    for (let y = 580; y >= 300; y -= 20) await touch('touchMove', [[195, y]])
    await touch('touchEnd', [])
    await expect.poll(async () => await top(page) - start).toBeGreaterThan(200)
    await expect(announced(page)).not.toHaveText('Page 12 of 40')

    const shown = page.locator('[data-page-strip] img').first()
    const { width } = await box(shown)
    await touch('touchStart', [[155, 420], [235, 420]])
    for (let by = 5; by <= 40; by += 5) await touch('touchMove', [[155 - by, 420], [235 + by, 420]])
    await touch('touchEnd', [])
    await expect.poll(async () => (await box(shown)).width / width).toBeCloseTo(2, 1)
  })
})
