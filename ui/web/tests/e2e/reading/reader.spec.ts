import { expect, test } from '@playwright/test'
import {
  announced,
  box,
  doubleTap,
  leaveFixture,
  openIssue,
  PHONE,
  picture,
  reachFixture,
  reader,
  restingBox,
  wake,
  withNavigation,
} from './reader-page'
import { ISSUE_PATH, serveSampleIssue, type PositionReport } from './sample-issue'
import { serveSampleTitles, TITLE_PATH } from './sample-titles'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

test('turns, zooms, reads on with the keyboard alone and resumes', async ({ page }) => {
  const server = await openIssue(page, { readPage: 6 })
  await expect(announced(page)).toHaveText('Pages 6 and 7 of 12')
  await expect(picture(page, 6)).toBeVisible()
  const [left, right] = [await restingBox(picture(page, 6)), await restingBox(picture(page, 7))]
  // The left picture goes on by one px under the right one, so that no line shows between them.
  expect(left.x + left.width - right.x).toBeCloseTo(1, 1)
  expect(left.height).toBeCloseTo((await box(reader(page))).height, 0)

  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 8 and 9 of 12')

  // The wheel zooms at the pointer: the same spot of the page stays under it.
  const fitted = await restingBox(picture(page, 8))
  const pointer = { x: fitted.x + fitted.width * 0.75, y: fitted.y + fitted.height * 0.4 }
  await page.mouse.move(pointer.x, pointer.y)
  await page.keyboard.down('Control')
  for (let notch = 0; notch < 3; notch++) await page.mouse.wheel(0, -120)
  await expect.poll(async () => (await box(picture(page, 8))).width / fitted.width).toBeGreaterThan(2)
  await page.keyboard.up('Control')
  const zoomed = await restingBox(picture(page, 8))
  expect((pointer.x - zoomed.x) / zoomed.width).toBeCloseTo(0.75, 1)
  expect((pointer.y - zoomed.y) / zoomed.height).toBeCloseTo(0.4, 1)

  let presses = 0
  while (await announced(page).textContent() === 'Pages 8 and 9 of 12' && presses < 40) {
    await page.keyboard.press('Space')
    presses++
  }
  expect(presses).toBeGreaterThan(3)
  await expect(announced(page)).toHaveText('Pages 10 and 11 of 12')

  await expect.poll(() => server.reports.at(-1)?.page).toBe(10)
  await page.reload()
  await expect(announced(page)).toHaveText('Pages 10 and 11 of 12')
})

test('opens the help with the keys of reading first, and goes on with them after it', async ({ page }) => {
  await openIssue(page)
  await expect(announced(page)).toHaveText(/^Page 1 of 12/)
  await page.keyboard.press('Shift+?')
  const help = page.getByRole('dialog', { name: 'Keyboard shortcuts' })
  await expect(help.getByRole('heading', { level: 3 }).first()).toHaveText('Reading')
  for (const name of ['Go on to the next page', 'First or last page', 'Next find']) await expect(help.getByText(name)).toBeVisible()
  await expect(help.getByText('Play / Pause')).toHaveCount(0)

  await page.keyboard.press('Escape')
  await expect(help).toHaveCount(0)
  expect(await reader(page).evaluate(element => element.contains(document.activeElement))).toBe(true)
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
})

test('names the issue in the tab of the browser, and gives the focus back to what opened it', async ({ page }) => {
  await serveSampleIssue(page)
  await page.goto('/')
  const link = page.getByRole('link', { name: 'Open the issue' })
  await link.focus()
  await page.keyboard.press('Enter')
  await expect(reader(page)).toBeVisible()
  await expect(page).toHaveTitle(/^Sample Weekly, .+ · Bånder$/)

  await page.keyboard.press('Escape')
  await expect(link).toBeFocused()
})

test('turns with Space while the music goes on, and pauses it without the player bar', async ({ page }) => {
  await serveSampleIssue(page)
  await page.goto('/')
  const bar = page.getByRole('region', { name: 'Playback' })
  await expect(bar).toBeVisible()
  // Outside the reader Space belongs to the music.
  await page.keyboard.press('Space')
  await expect(page.getByText('Music is paused')).toBeAttached()
  await page.keyboard.press('Space')
  await page.getByRole('link', { name: 'Open the issue' }).click()
  await expect(reader(page)).toBeVisible()
  await expect(bar).toHaveCount(0)
  const { y, height } = await box(reader(page))
  expect(y + height).toBe(page.viewportSize()!.height)

  await page.keyboard.press('Space')
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
  await expect(page.getByText('Music plays')).toBeAttached()

  await page.getByRole('button', { name: 'Pause Low Tide' }).click()
  await expect(page.getByText('Music is paused')).toBeAttached()
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 4 and 5 of 12')

  await page.keyboard.press('Escape')
  await expect(bar).toBeVisible()
})

test('keeps the place of a page while its picture loads', async ({ page }) => {
  const server = await serveSampleIssue(page, { widePages: [4] })
  server.delay = 600
  await page.goto(`${ISSUE_PATH}`)
  await expect(reader(page)).toBeVisible()
  await page.keyboard.press('End')
  await page.keyboard.press('Home')
  const place = page.locator('[data-page="1"]')
  const waiting = await restingBox(place)
  await expect(picture(page, 1)).toBeVisible()
  expect(await restingBox(picture(page, 1))).toEqual(waiting)
  expect(waiting.width / waiting.height).toBeCloseTo(595 / 842, 2)
})

test('shows the small picture of a page that is still being drawn, and names a wait without one', async ({ page }) => {
  const server = await serveSampleIssue(page, { readPage: 4 })
  const gates = { small: Promise.withResolvers<void>(), usual: Promise.withResolvers<void>() }
  await page.route(/\/pages\/4\?width=/, async route => {
    await (route.request().url().includes('width=240') ? gates.small : gates.usual).promise
    await route.fallback()
  })
  await page.setViewportSize(PHONE)
  await page.goto(ISSUE_PATH)
  await expect(reader(page)).toBeVisible()
  await expect(page.getByText('Drawing page 4…')).toBeVisible()
  const place = await box(page.locator('[data-page="4"]'))

  gates.small.resolve()
  await expect(page.getByText('Drawing page 4…')).toHaveCount(0)
  await expect.poll(() => server.pictures.filter(({ page: number, width }) => number === 4 && width === 240).length).toBe(1)
  const small = page.locator('[data-page="4"] img')
  await expect(small).toHaveCount(1)
  expect(await box(small)).toEqual(place)

  gates.usual.resolve()
  await expect(picture(page, 4)).toBeVisible()
  await expect(small).toHaveCount(1)
  expect(await box(page.locator('[data-page="4"]'))).toEqual(place)
})

test('offers a failed page again in its place, and goes on turning', async ({ page }) => {
  const server = await serveSampleIssue(page)
  server.failing.add(1)
  await page.goto(ISSUE_PATH)
  const retry = page.getByRole('button', { name: 'Retry page 1' })
  await expect(retry).toBeVisible()
  await page.keyboard.press('ArrowRight')
  await expect(picture(page, 2)).toBeVisible()
  // Coming back asks for the page once more by itself.
  await page.keyboard.press('ArrowLeft')
  await expect.poll(() => server.pictures.filter(request => request.page === 1).length).toBe(2)
  await expect(retry).toBeVisible()

  server.failing.clear()
  await retry.click()
  await expect(picture(page, 1)).toBeVisible()
})

test('says so of a page whose picture is none, and has the sign of a missing cover for one', async ({ page }) => {
  await serveSampleIssue(page)
  const torn = { contentType: 'image/jpeg', body: 'no picture' }
  await page.route(/\/pages\/1\?width=/, route => route.fulfill(torn))
  await page.goto(ISSUE_PATH)
  await expect(page.getByRole('alert')).toContainText('This page could not be loaded.')
  await expect(page.locator('[data-page="1"] img')).toHaveCount(0)
  await page.unroute(/\/pages\/1\?width=/)
  await page.getByRole('button', { name: 'Retry page 1' }).click()
  await expect(picture(page, 1)).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)

  await serveSampleTitles(page)
  await page.route('**/api/covers/*', route => route.fulfill(torn))
  await page.goto(TITLE_PATH)
  const card = page.getByRole('article').first()
  await expect(card.locator('svg')).toBeVisible()
  await expect(card.locator('img')).toHaveCount(0)
})

test('opens a page that the search in all issues found, and returns to the results', async ({ page }) => {
  await serveSampleIssue(page, { readPage: 2 })
  await page.goto('/reading?q=harbour')
  await expect(page.getByText('2 pages in 1 issue')).toBeVisible()
  await page.getByRole('link', { name: /^Page 9/ }).focus()
  await page.keyboard.press('Enter')
  await expect(announced(page)).toHaveText('Pages 8 and 9 of 12')

  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 10 and 11 of 12')
  // First the finds go, and then the issue.
  await page.keyboard.press('Escape')
  await expect(page.getByRole('group', { name: 'Finds' })).toHaveCount(0)
  await page.keyboard.press('Escape')
  await expect(page.getByText('2 pages in 1 issue')).toBeVisible()
})

test('searches beside the pages in a wide window and over them in a narrow one', async ({ page }) => {
  await openIssue(page)
  await page.keyboard.press('ArrowRight')
  await page.getByRole('button', { name: 'Search this issue' }).click()
  const panel = page.getByRole('complementary', { name: 'Pages, bookmarks and search' })
  // The words belong to the field, which has the focus: `f` alone would open full screen.
  await page.keyboard.type('for the harbour')
  await page.keyboard.press('Enter')
  await panel.getByRole('button', { name: /^Page 9/ }).click()
  await expect(announced(page)).toHaveText('Pages 8 and 9 of 12')
  const right = await restingBox(picture(page, 9))
  expect(right.x + right.width).toBeLessThanOrEqual((await box(panel)).x)

  await page.setViewportSize(PHONE)
  await expect.poll(async () => (await box(panel)).width).toBe(PHONE.width)
  await panel.getByRole('button', { name: /^Page 4/ }).click()
  await expect(panel).toHaveCount(0)
  await expect(announced(page)).toHaveText('Page 4 of 12')
})

for (const [name, viewport] of Object.entries({
  'on a phone': PHONE,
  'on a phone held sideways': { width: PHONE.height, height: PHONE.width },
})) {
  test(`covers the application ${name}`, async ({ page }) => {
    await page.setViewportSize(viewport)
    await withNavigation(page)
    await openIssue(page)
    expect(await box(reader(page))).toEqual({ x: 0, y: 0, ...viewport })

    // Nothing behind the reader takes the focus.
    const home = page.getByRole('button', { name: 'Home', includeHidden: true })
    await home.focus()
    await expect(home).not.toBeFocused()
    await page.keyboard.press('Escape')
    await expect(reader(page)).toHaveCount(0)
  })
}

test('keeps the navigation on a tablet, and covers the pages with the panel there', async ({ page }) => {
  await page.setViewportSize({ width: 820, height: 1180 })
  await withNavigation(page)
  await openIssue(page)
  const shown = await box(reader(page))
  expect(shown).toMatchObject({ x: 224, width: 596 })

  await page.keyboard.press('o')
  const panel = page.getByRole('complementary', { name: 'Pages, bookmarks and search' })
  expect(await box(panel)).toEqual(shown)
  await page.keyboard.press('Escape')
  await expect(panel).toHaveCount(0)
  expect((await box(page.getByRole('heading', { name: 'Sample Weekly' }))).width).toBeGreaterThan(200)
})

test('shows two pages in a window of 1,440 px, also beside the open panel', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await withNavigation(page)
  await openIssue(page)
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
  await page.keyboard.press('o')
  const panel = page.getByRole('complementary', { name: 'Pages, bookmarks and search' })
  const right = await restingBox(picture(page, 3).first())
  expect(right.x + right.width).toBeLessThanOrEqual((await box(panel)).x)
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
})

test('leaves full screen before it leaves the issue', async ({ page }) => {
  await serveSampleIssue(page)
  await page.goto('/')
  await page.getByRole('link', { name: 'Open the issue' }).click()
  await expect(reader(page)).toBeVisible()
  await page.keyboard.press('f')
  await expect.poll(async () => (await box(reader(page))).height).toBe(await page.evaluate(() => innerHeight))
  await expect(page.getByRole('button', { name: 'Leave full screen' })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(page.getByRole('button', { name: 'Full screen', exact: true })).toBeVisible()
  await expect.poll(() => page.evaluate(() => document.fullscreenElement)).toBeNull()
  await expect(reader(page)).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(page.getByRole('link', { name: 'Open the issue' })).toBeVisible()
})

test('hides the controls while a member reads, and shows them for the pointer and the focus', async ({ page }) => {
  await openIssue(page)
  const back = page.getByRole('button', { name: 'Back' })
  // The bars fade, not the buttons in them.
  const opacity = () => back.evaluate(button => {
    let value = 1
    for (let node: Element | null = button; node; node = node.parentElement) value *= Number(getComputedStyle(node).opacity)
    return value
  })
  const rests = { timeout: 6000 }
  await page.mouse.move(700, 400)
  await expect.poll(opacity).toBe(1)
  await expect.poll(opacity, rests).toBe(0)
  await page.mouse.move(706, 404)
  await page.waitForTimeout(300)
  expect(await opacity()).toBe(0)
  await page.mouse.move(740, 440)
  await expect.poll(opacity).toBe(1)
  await expect.poll(opacity, rests).toBe(0)
  await page.keyboard.press('Tab')
  await expect.poll(opacity).toBe(1)
})

test('shows a button that turns the page for a mouse near it and for the focus, and never on the middle of a pair', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  const [previous, next] = (['Previous page', 'Next page'] as const).map(name => page.getByRole('button', { name }))
  const seen = async () => Promise.all([previous, next].map(button => button.evaluate(element => getComputedStyle(element).opacity === '1')))
  const stage = await box(reader(page))
  await wake(page)
  await expect.poll(seen).toEqual([false, false])
  await page.mouse.move(stage.x + stage.width * 0.95, 300)
  await expect.poll(seen).toEqual([false, true])
  await page.mouse.move(stage.x + stage.width * 0.05, 300)
  await expect.poll(seen).toEqual([true, false])
  await page.mouse.move(stage.x + stage.width / 2, 300)
  await expect.poll(seen).toEqual([false, false])

  await next.focus()
  await page.keyboard.press('Shift+Tab')
  await expect(previous).toBeFocused()
  await expect.poll(seen).toEqual([true, false])
})

test('keeps the bars while the mouse is on a button', async ({ page }) => {
  await openIssue(page)
  await wake(page)
  await page.getByRole('button', { name: 'View', exact: true }).hover()
  await page.waitForTimeout(4500)
  await expect(reader(page)).not.toHaveAttribute('data-rested')
  await page.mouse.move(700, 400)
  await expect(reader(page)).toHaveAttribute('data-rested', 'true', { timeout: 6000 })
})

test('keeps few pictures over 60 turned pages', async ({ page }) => {
  await page.addInitScript(() => {
    const held = new Set<string>()
    const { createObjectURL, revokeObjectURL } = URL
    URL.createObjectURL = object => {
      const url = createObjectURL.call(URL, object)
      held.add(url)
      return url
    }
    URL.revokeObjectURL = url => {
      held.delete(url)
      revokeObjectURL.call(URL, url)
    }
    Object.assign(window, { heldPictures: () => held.size })
  })
  await page.setViewportSize(PHONE)
  await openIssue(page, { pageCount: 106 })
  let most = 0
  for (let turn = 2; turn <= 61; turn++) {
    await page.keyboard.press('ArrowRight')
    await expect(picture(page, turn)).toBeVisible()
    most = Math.max(most, await page.evaluate(() => (window as unknown as { heldPictures: () => number }).heldPictures()))
  }
  expect(most).toBeLessThanOrEqual(7)
})

test('turns one page for a notch of the wheel, and moves an enlarged page with it', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await openIssue(page, { readPage: 3 })
  await page.mouse.move(200, 400)
  await page.mouse.wheel(0, 120)
  await expect(announced(page)).toHaveText('Page 4 of 12')
  await page.waitForTimeout(200)
  await page.mouse.wheel(0, -120)
  await expect(announced(page)).toHaveText('Page 3 of 12')

  for (let step = 0; step < 4; step++) await page.keyboard.press('+')
  const enlarged = await restingBox(picture(page, 3))
  await page.mouse.wheel(0, 120)
  await expect.poll(async () => (await box(picture(page, 3))).y).toBeLessThan(enlarged.y - 20)
  for (let notch = 0; notch < 12; notch++) await page.mouse.wheel(0, 120)
  await expect.poll(async () => {
    const { y, height } = await box(picture(page, 3))

    return Math.round(y + height)
  }).toBeLessThanOrEqual(PHONE.height)
  // The last notches may still be on their way.
  await page.waitForTimeout(300)
  await expect(announced(page)).toHaveText('Page 3 of 12')
})

test('takes a press on the slider well above and below its line', async ({ page }) => {
  await openIssue(page)
  const line = await box(page.getByRole('slider', { name: 'Page' }).locator('xpath=ancestor::*[@data-slot="slider"]'))
  for (const [share, y] of [[0.9, line.y + 2], [0.3, line.y + line.height - 2]]) {
    await wake(page)
    const before = await announced(page).textContent()
    await page.mouse.click(line.x + line.width * share, y)
    await expect(announced(page)).not.toHaveText(before!)
  }
  expect(line.height).toBeGreaterThanOrEqual(32)
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('zooms with a double tap, and shows and hides the controls with a tap', async ({ page }) => {
    await openIssue(page, { readPage: 3 })
    const fitted = await restingBox(picture(page, 3))
    await doubleTap(page, 200, 380)
    // As far as the column under the finger allows, or 2.5 times where its words are still on their way.
    await expect.poll(async () => (await box(picture(page, 3))).width / fitted.width).toBeGreaterThan(1.5)
    await expect(announced(page)).toHaveText('Page 3 of 12')

    await expect(page.locator('[data-rested]')).toBeVisible({ timeout: 6000 })
    await page.touchscreen.tap(200, 380)
    await expect(page.locator('[data-rested]')).toHaveCount(0)
  })

  test('turns at the edges of the page at once, and shows the controls where nothing follows', async ({ page }) => {
    await openIssue(page, { readPage: 11 })
    const rested = page.locator('[data-rested]')
    await expect(rested).toBeVisible({ timeout: 6000 })
    await page.touchscreen.tap(370, 420)
    await expect(announced(page)).toHaveText('Page 12 of 12')

    // The last page brings the controls, and the edge leads nowhere from there.
    await expect(rested).toHaveCount(0)
    await page.touchscreen.tap(370, 420)
    await expect(rested).toBeVisible()
    await page.touchscreen.tap(370, 420)
    await expect(rested).toHaveCount(0)

    // Two quick taps are two turns, and no double tap.
    const fitted = await restingBox(picture(page, 12))
    await page.touchscreen.tap(20, 420)
    await page.touchscreen.tap(20, 420)
    await expect(announced(page)).toHaveText('Page 10 of 12')
    expect((await restingBox(picture(page, 10))).width).toBeCloseTo(fitted.width, 0)
  })

  test('moves an enlarged page with a tap at its edge before it turns', async ({ page }) => {
    await openIssue(page, { readPage: 3 })
    await doubleTap(page, 200, 380)
    const enlarged = await restingBox(picture(page, 3))
    await page.touchscreen.tap(370, 420)
    await expect.poll(async () => (await box(picture(page, 3))).x).toBeLessThan(enlarged.x - 50)
    await expect(announced(page)).toHaveText('Page 3 of 12')
  })

  test('follows a finger to the next page, and two fingers into the page', async ({ page, browserName }) => {
    test.skip(browserName !== 'chromium', 'Playwright moves fingers through the DevTools protocol of Chromium alone.')
    await openIssue(page, { readPage: 3 })
    const session = await page.context().newCDPSession(page)
    const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', points: [number, number][]) => (
      session.send('Input.dispatchTouchEvent', { type, touchPoints: points.map(([x, y], id) => ({ x, y, id })) })
    )
    const resting = await restingBox(picture(page, 3))

    await touch('touchStart', [[300, 380]])
    for (let step = 1; step <= 8; step++) await touch('touchMove', [[300 - step * 15, 380]])
    await expect.poll(async () => (await box(picture(page, 3))).x).toBeCloseTo(resting.x - 120, 0)
    await touch('touchEnd', [])
    await expect(announced(page)).toHaveText('Page 4 of 12')

    const fitted = await restingBox(picture(page, 4))
    await touch('touchStart', [[150, 380], [250, 380]])
    for (let step = 1; step <= 10; step++) await touch('touchMove', [[150 - step * 10, 380], [250 + step * 10, 380]])
    await touch('touchEnd', [])
    await expect.poll(async () => (await box(picture(page, 4))).width / fitted.width).toBeCloseTo(3, 1)

    // Inside the zoomed page a finger moves it; at its edge the next swipe turns.
    await touch('touchStart', [[300, 380]])
    for (let step = 1; step <= 8; step++) await touch('touchMove', [[300 - step * 10, 380]])
    await touch('touchEnd', [])
    await expect(announced(page)).toHaveText('Page 4 of 12')
  })
})

test('turns without movement when the member asked for less of it', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' })
  await openIssue(page)
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
  await expect(page.locator('[data-settles]')).toHaveCount(0)
})

test('reports the page as the browser leaves', async ({ page, browserName }) => {
  test.skip(browserName === 'webkit', 'WebKit reaches the server through intercepted requests, and these cannot be.')
  await openIssue(page)
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
  await page.waitForTimeout(300)
  await page.goto('about:blank')
  await expect.poll(async () => {
    const answer = await page.request.get('https://127.0.0.1:5189/reported')

    return (await answer.json() as PositionReport[]).map(report => report.page)
  }).toContain(2)
})
