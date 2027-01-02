import { expect, test, type Locator, type Page } from '@playwright/test'
import {
  announced,
  box,
  leaveFixture,
  openIssue,
  PHONE,
  picture,
  pressTurn,
  reachFixture,
  restingBox,
  wake,
} from './reader-page'
import { ISSUE_PATH, NEXT_ISSUE_ID, SMALL } from './sample-issue'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const MANGA = { comic: true, rightToLeft: true }
const button = (page: Page, name: string | RegExp) => page.getByRole('button', { name, exact: typeof name === 'string' })
const panel = (page: Page) => page.getByRole('complementary', { name: 'Pages and bookmarks' })

/** That one element lies wholly to the left of another. */
async function expectLeftOf(left: Locator, right: Locator) {
  const [first, second] = [await restingBox(left), await restingBox(right)]
  expect(first.x + first.width).toBeLessThanOrEqual(second.x + 1.5)
}

test('stands with the first page at the right and turns to the left, by key and by button', async ({ page }) => {
  await openIssue(page, { ...MANGA, readPage: 2 })
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
  await expectLeftOf(picture(page, 3), picture(page, 2))
  const [left, right] = [await box(picture(page, 3)), await box(picture(page, 2))]
  // The right picture goes on by one px under the left one, so that no line shows between them.
  expect(left.x + left.width - right.x).toBeCloseTo(1, 1)

  await page.keyboard.press('ArrowLeft')
  await expect(announced(page)).toHaveText('Pages 4 and 5 of 12')
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
  await page.keyboard.press('Space')
  await expect(announced(page)).toHaveText('Pages 4 and 5 of 12')

  await expectLeftOf(button(page, 'Next page'), button(page, 'Previous page'))
  await pressTurn(page, 'Next page')
  await expect(announced(page)).toHaveText('Pages 6 and 7 of 12')
})

test('has a help without the keys and the gestures that need words', async ({ page }) => {
  await openIssue(page, { comic: true, readPage: 2 })
  await page.keyboard.press('Shift+?')
  const help = page.getByRole('dialog', { name: 'Keyboard shortcuts' })
  await expect(help.getByText('Back to the page before a jump')).toBeVisible()
  await expect(help.getByText('Zoom in or out')).toBeVisible()
  for (const needsWords of ['Select words on the page', 'Search the words of the issue or book', 'Next find', 'Drag over them']) {
    await expect(help.getByText(needsWords)).toHaveCount(0)
  }
})

test('is read on from the upper right corner of an enlarged page, column by column', async ({ page }) => {
  await openIssue(page, { ...MANGA, readPage: 4 })
  const stage = await box(page.getByRole('region', { name: /Sample Tales/ }))
  await page.mouse.dblclick(stage.x + stage.width / 2 + 200, stage.y + 60)
  await expect.poll(async () => (await restingBox(picture(page, 4))).width).toBeGreaterThan(1000)

  await page.keyboard.press('End')
  await page.keyboard.press('Home')
  const cover = await restingBox(picture(page, 1))
  expect(cover.y).toBeCloseTo(stage.y, 0)
  expect(cover.x + cover.width).toBeCloseTo(stage.x + stage.width, 0)

  const places = [cover.x]
  for (let press = 0; press < 20; press++) {
    await page.keyboard.press('PageDown')
    if (await announced(page).textContent() !== 'Page 1 of 12') break
    places.push((await restingBox(picture(page, 1))).x)
  }
  // The columns follow each other to the left edge of the page.
  expect(places.toSorted((one, other) => one - other)).toEqual(places)
  expect(places.at(-1)).toBeCloseTo(stage.x, 0)
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
})

test('has an overview and a slider that begin at the right', async ({ page }) => {
  const server = await openIssue(page, { ...MANGA, pageCount: 40, readPage: 2 })
  await page.keyboard.press('o')
  const entry = (number: number) => panel(page).getByRole('button', { name: `Page ${number}`, exact: true })
  await expect(entry(2)).toBeFocused()
  await expectLeftOf(entry(3), entry(2))
  expect((await box(entry(3))).y).toBe((await box(entry(2))).y)
  expect((await box(entry(1))).x).toBe((await box(entry(3))).x)
  await page.keyboard.press('ArrowLeft')
  await expect(entry(3)).toBeFocused()
  await page.keyboard.press('ArrowDown')
  await expect(entry(5)).toBeFocused()
  await page.keyboard.press('Home')
  await expect(entry(1)).toBeFocused()
  await page.keyboard.press('Escape')
  expect(server.pictures.some(({ width }) => width === SMALL)).toBe(true)

  await wake(page)
  const slider = page.getByRole('slider', { name: 'Page' })
  const track = await box(page.locator('[data-slot="slider"]'))
  const thumb = await box(slider)
  expect(thumb.x).toBeGreaterThan(track.x + track.width * 0.9)
  await page.mouse.click(track.x + track.width * 0.25, track.y + track.height / 2)
  await expect(announced(page)).toHaveText('Pages 30 and 31 of 40')
  await expect.poll(async () => (await box(slider)).x).toBeLessThan(track.x + track.width * 0.3)
})

test('offers no words, neither by a button nor by Enter, and asks the server for none', async ({ page }) => {
  const requests: string[] = []
  page.on('request', request => { requests.push(new URL(request.url()).pathname) })
  await openIssue(page, { ...MANGA, readPage: 2 })
  await expect(picture(page, 2)).toBeVisible()
  await expect(button(page, 'Search this issue')).toHaveCount(0)
  await page.keyboard.press('Enter')
  await page.keyboard.press('o')
  await expect(panel(page).getByRole('tab')).toHaveText(['Pages', 'Bookmarks'])
  await panel(page).getByRole('tab', { name: 'Bookmarks' }).click()
  await expect(panel(page).getByText('No bookmarks yet. While you read, press the ribbon in the upper bar or the key B.')).toBeVisible()
  await expect(page.getByText(/words/i)).toHaveCount(0)
  expect(requests.filter(path => /\/(?:text|words|search)$/.test(path))).toEqual([])
  expect(requests.filter(path => path === `/api${ISSUE_PATH}`)).toHaveLength(1)
})

test('keeps the direction that the member chose for the title, also in its next issue and after a reload', async ({ page }) => {
  await openIssue(page, { ...MANGA, readPage: 2 })
  await button(page, 'View').click()
  const direction = page.getByRole('radiogroup', { name: 'Reading direction of this title' })
  await expect(direction.getByRole('radio', { name: 'Right to left' })).toBeChecked()
  await direction.getByRole('radio', { name: 'Left to right' }).click()
  await page.keyboard.press('Escape')
  await expectLeftOf(picture(page, 2), picture(page, 3))

  await page.reload()
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
  await expectLeftOf(picture(page, 2), picture(page, 3))
  await page.keyboard.press('End')
  await button(page, /^Next issue No\. 13, 2019/).click()
  await expect(page).toHaveURL(new RegExp(`${NEXT_ISSUE_ID}$`))
  await expectLeftOf(button(page, 'Previous page'), button(page, 'Next page'))
})

test('keeps its bookmarks at the outer corners', async ({ page }) => {
  await openIssue(page, { ...MANGA, readPage: 2, marks: [{ page: 2, note: null }, { page: 3, note: null }] })
  const sign = (number: number) => page.locator(`[data-sign="${number}"]`)
  const [left, right] = [await restingBox(picture(page, 3)), await restingBox(picture(page, 2))]
  expect((await box(sign(3))).x - left.x).toBeCloseTo(12, 0)
  const outer = await box(sign(2))
  expect(right.x + right.width - (outer.x + outer.width)).toBeCloseTo(12, 0)
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('turns on with a tap at the left edge', async ({ page }) => {
    await openIssue(page, { ...MANGA, readPage: 3 })
    await page.touchscreen.tap(20, 420)
    await expect(announced(page)).toHaveText('Page 4 of 12')
    await page.touchscreen.tap(370, 420)
    await expect(announced(page)).toHaveText('Page 3 of 12')
  })

  test('turns on under a finger that goes to the right, also after a rest', async ({ page, browserName }) => {
    test.skip(browserName !== 'chromium', 'Playwright moves fingers through the DevTools protocol of Chromium alone.')
    await openIssue(page, { ...MANGA, readPage: 3 })
    const session = await page.context().newCDPSession(page)
    const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', points: [number, number][]) => (
      session.send('Input.dispatchTouchEvent', { type, touchPoints: points.map(([x, y], id) => ({ x, y, id })) })
    )
    const resting = await restingBox(picture(page, 3))

    await touch('touchStart', [[100, 380]])
    // Longer than a press that selects a word in a magazine.
    await page.waitForTimeout(700)
    for (let step = 1; step <= 8; step++) await touch('touchMove', [[100 + step * 15, 380]])
    await expect.poll(async () => (await box(picture(page, 3))).x).toBeCloseTo(resting.x + 120, 0)
    // The next page comes in from the left.
    const next = await box(page.locator('[data-page="4"]'))
    expect(next.x + next.width).toBeLessThanOrEqual(resting.x + 120)
    await touch('touchEnd', [])
    await expect(announced(page)).toHaveText('Page 4 of 12')

    await touch('touchStart', [[300, 380]])
    for (let step = 1; step <= 8; step++) await touch('touchMove', [[300 - step * 15, 380]])
    await touch('touchEnd', [])
    await expect(announced(page)).toHaveText('Page 3 of 12')
  })
})
