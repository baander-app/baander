import { expect, test, type Page } from '@playwright/test'
import { announced, box, leaveFixture, openIssue, PHONE, picture, reachFixture, reader, restingBox, wake } from './reader-page'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })
const panel = (page: Page) => page.getByRole('dialog', { name: 'View' })

test('stays open beside the page, which shows each choice, and a press outside only closes it', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  await expect(picture(page, 4)).toBeVisible()
  await wake(page)
  await button(page, 'View').click()
  await page.getByRole('radio', { name: 'Warm' }).click()
  await expect(panel(page)).toBeVisible()
  await expect(page.locator('section[data-paper]')).toHaveAttribute('data-paper', 'warm')
  // The longest words find room beside the others.
  expect(await panel(page).evaluate(element => element.scrollWidth - element.clientWidth)).toBe(0)
  const edge = await box(panel(page))
  const inverted = await box(page.getByRole('radio', { name: 'Inverted, photos too' }))
  expect(inverted.x + inverted.width).toBeLessThan(edge.x + edge.width - 12)
  await page.getByRole('radio', { name: 'One page' }).click()
  await expect(page.getByRole('switch', { name: 'Move pairs by one page' })).toHaveCount(0)

  const { x, width } = await box(page.locator('section[data-paper]'))
  await page.mouse.click(x + width * 0.3, 450)
  await expect(panel(page)).toHaveCount(0)
  await expect(announced(page)).toHaveText('Page 4 of 12')
  await expect(reader(page)).not.toHaveAttribute('data-rested')
})

test('lets the controls rest again, however it was closed', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  const ways = [
    () => page.keyboard.press('Escape'),
    async () => {
      await panel(page).getByRole('button', { name: 'Help' }).click()
      await expect(page.getByRole('dialog', { name: 'Keyboard shortcuts' })).toBeVisible()
      await page.keyboard.press('Escape')
    },
  ]
  for (const close of ways) {
    await wake(page)
    await button(page, 'View').click()
    await expect(panel(page)).toBeVisible()
    // Off the button, where the mouse would keep them.
    await page.mouse.move(600, 500)
    await close()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.locator('[data-rested]')).toBeVisible({ timeout: 9000 })
  }
})

test('names an enlarged page by its size, and leads back to the fitted one', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  await expect(picture(page, 4)).toBeVisible()
  await page.keyboard.press('+')
  await page.keyboard.press('+')
  await wake(page)
  await button(page, 'View').click()
  const size = page.getByRole('radiogroup', { name: /^Size, 1\d\d\s%$/ })
  await expect(size).toBeVisible()
  await expect(size.getByRole('radio', { checked: true })).toHaveCount(0)
  await size.getByRole('radio', { name: 'Fit page' }).click()
  await expect(page.getByRole('radiogroup', { name: 'Size', exact: true }).getByRole('radio', { name: 'Fit page' })).toBeChecked()
})

test('leads from an enlarged page to the fitted one with Escape, before it leaves the issue', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  const fitted = await restingBox(picture(page, 4))
  await page.keyboard.press('+')
  await expect.poll(async () => (await restingBox(picture(page, 4))).width).toBeGreaterThan(fitted.width * 1.2)
  // The way back goes and comes with the bars.
  const whole = button(page, 'Whole page')
  await expect(whole.locator('..')).toHaveCSS('opacity', '1')
  await expect(reader(page)).toHaveAttribute('data-rested', 'true', { timeout: 6000 })
  await expect(whole.locator('..')).toHaveCSS('opacity', '0')
  await wake(page)
  await whole.click()
  await expect.poll(async () => (await restingBox(picture(page, 4))).width).toBeCloseTo(fitted.width, 0)
  await expect(whole).toHaveCount(0)

  await page.keyboard.press('+')
  await expect.poll(async () => (await restingBox(picture(page, 4))).width).toBeGreaterThan(fitted.width * 1.2)
  await page.keyboard.press('Escape')
  await expect.poll(async () => (await restingBox(picture(page, 4))).width).toBeCloseTo(fitted.width, 0)
  await expect(reader(page)).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(reader(page)).toHaveCount(0)
})

test('has words in the upper bar of a wide reader, and icons that name their keys in a narrower one', async ({ page }) => {
  await page.setViewportSize({ width: 1216, height: 800 })
  await openIssue(page)
  await wake(page)
  for (const word of ['Search', 'Pages', 'View', 'Download', 'Full screen']) await expect(page.getByText(word, { exact: true })).toBeVisible()

  // The search, the pages and View have words longer than what leads nowhere.
  await page.setViewportSize({ width: 700, height: 800 })
  await expect(page.getByText('Download', { exact: true })).toHaveCount(0)
  await expect(page.getByText('Pages', { exact: true })).toBeVisible()
  expect((await box(page.getByRole('heading', { name: 'Sample Weekly' }))).width).toBeGreaterThan(160)

  await page.setViewportSize({ width: 540, height: 800 })
  await expect(page.getByText('Pages', { exact: true })).toHaveCount(0)
  await wake(page)
  await button(page, 'Pages and bookmarks').hover()
  await expect(page.getByRole('tooltip', { name: 'Pages and bookmarks (O)' })).toBeAttached()
})

/** How much a color stands out from another one, as the rules for accessible pages count it. */
const contrast = (page: Page, [one, other]: readonly [string, string]) => page.evaluate(colors => {
  const canvas = new OffscreenCanvas(1, 1).getContext('2d', { willReadFrequently: true })!
  const [first, second] = colors.map(color => {
    canvas.fillStyle = color
    canvas.fillRect(0, 0, 1, 1)
    const [red, green, blue] = [...canvas.getImageData(0, 0, 1, 1).data].map(value => (
      value / 255 <= 0.04045 ? value / 255 / 12.92 : ((value / 255 + 0.055) / 1.055) ** 2.4
    ))

    return 0.2126 * red + 0.7152 * green + 0.0722 * blue
  })

  return (Math.max(first, second) + 0.05) / (Math.min(first, second) + 0.05)
}, [one, other])

test('tells the pages by a ring once the Tab key led to them, and a control on them by a ring with an edge', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  const ring = () => reader(page).evaluate(element => getComputedStyle(element.firstElementChild!, '::after').boxShadow)
  // The reader took the focus itself as it opened.
  expect(await ring()).toBe('none')
  await page.keyboard.press('Tab')
  await expect(button(page, 'Back')).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  await expect(reader(page)).toBeFocused()
  await expect.poll(ring).toContain('inset')
  // The bars go without it, and the first key that reads ends it.
  await expect(reader(page)).toHaveAttribute('data-rested', 'true', { timeout: 6000 })
  expect(await ring()).toContain('inset')
  await page.keyboard.press('ArrowRight')
  await expect.poll(ring).toBe('none')
  await page.keyboard.press('Tab')
  await page.keyboard.press('Shift+Tab')
  await expect.poll(ring).toContain('inset')
  await page.mouse.click(700, 400)
  await expect.poll(ring).toBe('none')

  await button(page, 'Next page').focus()
  await page.keyboard.press('Shift+Tab')
  await page.keyboard.press('Tab')
  const colors = await button(page, 'Next page').evaluate(element => {
    const { outlineColor, outlineStyle, boxShadow } = getComputedStyle(element)

    return { ring: outlineColor, style: outlineStyle, edge: /^(?:rgb|color|oklch)[^)]*\)/.exec(boxShadow)?.[0] ?? '' }
  })
  expect(colors.style).toBe('solid')
  expect(await contrast(page, [colors.ring, colors.edge])).toBeGreaterThanOrEqual(3)
})

test('shows the ring after a key that closes a panel or the help, and none after a pointer', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  const ring = () => reader(page).evaluate(element => getComputedStyle(element.firstElementChild!, '::after').boxShadow)
  await page.keyboard.press('o')
  await page.keyboard.press('Escape')
  await expect(reader(page)).toBeFocused()
  await expect.poll(ring).toContain('inset')
  await page.keyboard.press('ArrowRight')
  await expect.poll(ring).toBe('none')

  await page.keyboard.press('Shift+?')
  await expect(page.getByRole('dialog', { name: 'Keyboard shortcuts' })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(reader(page)).toBeFocused()
  await expect.poll(ring).toContain('inset')
  await page.keyboard.press('Space')
  await expect.poll(ring).toBe('none')

  await wake(page)
  await button(page, 'Pages and bookmarks').click()
  await page.getByRole('button', { name: 'Close the panel' }).click()
  await expect(reader(page)).toBeFocused()
  expect(await ring()).toBe('none')
})

test('keeps the ring of a ribbon within the pages, which would cut it off', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  await wake(page)
  const ribbon = button(page, 'Bookmark page 5')
  await ribbon.focus()
  await page.keyboard.press('Shift+Tab')
  await page.keyboard.press('Tab')
  await expect(ribbon).toBeFocused()
  const { offset, width, style } = await ribbon.evaluate(element => {
    const { outlineOffset, outlineWidth, outlineStyle } = getComputedStyle(element)

    return { offset: parseFloat(outlineOffset), width: parseFloat(outlineWidth), style: outlineStyle }
  })
  expect(style).toBe('solid')
  expect(offset + width).toBeLessThanOrEqual(0)
})

test('marks the chosen option by a line and not by its fill alone', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  await wake(page)
  await button(page, 'View').click()
  const line = (name: string) => page.getByRole('radio', { name, exact: true }).evaluate(element => {
    const { content, width, height } = getComputedStyle(element, '::after')

    return content === 'none' ? null : [width, height]
  })
  expect([await line('Two where they fit'), await line('One page')]).toEqual([['16px', '2px'], null])
})

test('says that the place could not be saved after three turns, and no more once it was', async ({ page }) => {
  await openIssue(page, { pageCount: 40, readPage: 2 })
  const isRefused = { now: true }
  await page.route('**/position', route => isRefused.now ? route.abort() : route.fallback())
  const line = page.locator('p', { hasText: 'Your place could not be saved yet.' })
  const spoken = page.getByRole('status').filter({ hasText: 'Your place could not be saved yet.' })
  for (let turn = 0; turn < 3; turn++) {
    await expect(line).toHaveCount(0)
    const sent = page.waitForEvent('requestfailed', request => request.url().endsWith('/position'))
    await page.keyboard.press('ArrowRight')
    await sent
  }
  await expect(line).toBeAttached()
  await expect(spoken).toHaveCount(1)
  isRefused.now = false
  await page.keyboard.press('ArrowRight')
  await expect(line).toHaveCount(0)
  await expect(spoken).toHaveCount(0)
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  for (const width of [390, 820]) {
    test(`lets the bars rest after a tap on them and in the panel, ${width} px wide`, async ({ page }) => {
      await page.setViewportSize({ width, height: 844 })
      const rested = page.locator('[data-rested]')
      await openIssue(page, { readPage: 2 })
      await page.goto(`${page.url()}?q=harbour`)
      await button(page, 'Next find').tap()
      await expect(announced(page)).toHaveText('Page 4 of 12')
      await expect(reader(page)).toBeFocused()
      await expect(rested).toBeVisible({ timeout: 6000 })

      for (const opens of ['Pages and bookmarks', 'Search this issue']) {
        await page.touchscreen.tap(width / 2, 200)
        await expect(rested).toHaveCount(0)
        await button(page, opens).tap()
        await button(page, 'Close the panel').tap()
        await expect(page.getByRole('complementary')).toHaveCount(0)
        await expect(reader(page)).toBeFocused()
        await expect(rested).toBeVisible({ timeout: 6000 })
      }
    })
  }

  test('leaves the end of a page that is read as text free of the finds, and its buttons under its edges', async ({ page }) => {
    await openIssue(page, { readPage: 4 })
    await page.goto(`${page.url()}?q=harbour`)
    await button(page, 'View').tap()
    await panel(page).getByRole('switch', { name: 'Read as text' }).tap()
    await page.touchscreen.tap(195, 120)
    await expect(panel(page)).toHaveCount(0)
    const text = page.locator('[data-page-text]')
    await text.evaluate(element => { element.scrollTop = element.scrollHeight })
    const [next, finds] = [await box(button(page, 'Next page')), await box(page.getByRole('group', { name: 'Finds' }))]
    expect(next.y + next.height).toBeLessThanOrEqual(finds.y)
    const column = await box(text.locator('article'))
    expect((await box(button(page, 'Previous page'))).x).toBeCloseTo(column.x, 0)
    expect(next.x + next.width).toBeCloseTo(column.x + column.width, 0)
  })

  test('shows the size and the paper without scrolling in a phone held sideways', async ({ page }) => {
    await page.setViewportSize({ width: 844, height: 390 })
    await openIssue(page, { readPage: 4 })
    await button(page, 'View').tap()
    for (const name of ['Scroll', 'Fit width', 'Inverted, photos too']) {
      await expect(panel(page).getByRole('radio', { name })).toBeInViewport({ ratio: 1 })
    }
    expect((await box(page.getByRole('radio', { name: 'Fit page' }))).x).toBeGreaterThan(400)
  })

  test('reads a page as text, moves through it with the keys and turns at its end', async ({ page }) => {
    await openIssue(page, { readPage: 4 })
    await button(page, 'View').click()
    await panel(page).getByRole('switch', { name: 'Read as text' }).click()
    await page.keyboard.press('Escape')
    await expect(panel(page)).toHaveCount(0)
    const text = page.locator('[data-page-text]')
    await expect(text.getByRole('heading', { name: 'Page 4' })).toBeVisible()
    await expect(text.getByText(/^The harbour/).first()).toBeVisible()
    expect(await text.evaluate(element => element.scrollWidth - element.clientWidth)).toBe(0)
    // No word is smaller than in a book.
    expect(await text.locator('p').first().evaluate(element => parseFloat(getComputedStyle(element).fontSize))).toBe(18)
    for (let step = 0; step < 40 && await text.getByRole('heading', { name: 'Page 4' }).count() > 0; step++) await page.keyboard.press('PageDown')
    await expect(announced(page)).toHaveText('Page 5 of 12')
    await expect.poll(() => text.evaluate(element => element.scrollTop)).toBe(0)
  })

  test('turns the text with a finger as it does the pages, and has the size of the text in the panel', async ({ page, browserName }) => {
    await openIssue(page, { readPage: 4 })
    await button(page, 'View').tap()
    await panel(page).getByRole('switch', { name: 'Read as text' }).tap()
    await expect(panel(page).getByRole('radiogroup', { name: 'Size' })).toHaveCount(0)
    await panel(page).getByRole('button', { name: 'Larger' }).tap()
    await page.touchscreen.tap(195, 120)
    await expect(panel(page)).toHaveCount(0)
    const text = page.locator('[data-page-text]')
    await expect(text.getByRole('heading', { name: 'The harbour reads again', level: 3 })).toHaveCount(1)
    await expect(text.getByRole('heading')).toHaveCount(2)
    expect(await text.locator('p').first().evaluate(element => parseFloat(getComputedStyle(element).fontSize))).toBeCloseTo(19.8, 1)

    await page.touchscreen.tap(375, 500)
    await expect(announced(page)).toHaveText('Page 5 of 12')
    await page.touchscreen.tap(15, 500)
    await expect(announced(page)).toHaveText('Page 4 of 12')
    await expect(page.locator('[data-rested]')).toBeVisible({ timeout: 6000 })
    await page.touchscreen.tap(195, 500)
    await expect(page.locator('[data-rested]')).toHaveCount(0)
    await expect(announced(page)).toHaveText('Page 4 of 12')
    if (browserName !== 'chromium') return

    // Playwright moves fingers through the DevTools protocol of Chromium alone.
    const session = await page.context().newCDPSession(page)
    const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', points: { x: number; y: number }[]) => (
      session.send('Input.dispatchTouchEvent', { type, touchPoints: points })
    )
    await touch('touchStart', [{ x: 200, y: 600 }])
    for (let y = 580; y >= 300; y -= 20) await touch('touchMove', [{ x: 200, y }])
    await touch('touchEnd', [])
    await expect.poll(() => text.evaluate(element => element.scrollTop)).toBeGreaterThan(150)
    await expect(announced(page)).toHaveText('Page 4 of 12')
    await touch('touchStart', [{ x: 300, y: 500 }])
    for (let x = 285; x >= 180; x -= 15) await touch('touchMove', [{ x, y: 500 }])
    await touch('touchEnd', [])
    await expect(announced(page)).toHaveText('Page 5 of 12')
    await expect.poll(() => text.evaluate(element => element.scrollTop)).toBe(0)
  })

  test('opens a find with its column as wide as the window, and leads back to the page with a button', async ({ page }) => {
    await openIssue(page, { readPage: 2 })
    const fitted = await restingBox(picture(page, 2))
    await button(page, 'Search this issue').click()
    await page.keyboard.type('harbourmaster')
    await page.keyboard.press('Enter')
    await page.getByRole('button', { name: /^Page 4/ }).click()
    await expect(announced(page)).toHaveText('Page 4 of 12')
    const find = page.locator('[data-page="4"] [data-find]').first()
    await expect.poll(async () => (await restingBox(picture(page, 4))).width / fitted.width).toBeGreaterThan(1.5)
    const at = await box(find)
    expect(at.height).toBeGreaterThan(12)
    expect(Math.abs(at.y + at.height / 2 - PHONE.height / 2)).toBeLessThan(20)

    // It stands beside the way back to page 2, and the finds below both.
    const [whole, back] = [button(page, 'Whole page'), button(page, 'Back to page 2')]
    const [out, before, finds] = [await box(whole), await box(back), await box(page.getByRole('group', { name: 'Finds' }))]
    expect(out.height).toBe(44)
    expect(before.y).toBe(out.y)
    expect(before.x).toBeGreaterThan(out.x + out.width)
    expect(finds.y).toBeGreaterThan(out.y + out.height)
    // Both buttons go with the bars, and a tap brings them back.
    await expect(page.locator('[data-rested]')).toBeVisible({ timeout: 6000 })
    for (const way of [whole, back]) await expect(way.locator('..')).toHaveCSS('opacity', '0')
    await page.touchscreen.tap(PHONE.width / 2, 200)
    await expect(page.locator('[data-rested]')).toHaveCount(0)
    for (const way of [whole, back]) await expect(way.locator('..')).toHaveCSS('opacity', '1')
    await whole.tap()
    await expect.poll(async () => (await restingBox(picture(page, 4))).width).toBeCloseTo(fitted.width, 0)
    await expect(whole).toHaveCount(0)
    await expect(announced(page)).toHaveText('Page 4 of 12')

    // The way back shows the page where the search began as it was.
    await wake(page)
    await button(page, 'Next find').tap()
    await expect(announced(page)).toHaveText('Page 9 of 12')
    await expect(whole).toBeVisible()
    await back.tap()
    await expect(announced(page)).toHaveText('Page 2 of 12')
    await expect.poll(async () => (await restingBox(picture(page, 2))).width).toBeCloseTo(fitted.width, 0)
  })

  for (const [place, viewport] of Object.entries({ 'a phone': PHONE, 'a tablet': { width: 820, height: 1180 } })) {
    test(`closes for a tap beside it on ${place}, which does nothing else`, async ({ page }) => {
      await page.setViewportSize(viewport)
      await openIssue(page, { readPage: 4 })
      await button(page, 'View').tap()
      await expect(panel(page)).toBeVisible()
      // No hand is as quick as this test: the panel hears of presses beside it a moment after it has come.
      await panel(page).evaluate(element => Promise.all(element.getAnimations().map(({ finished }) => finished)))
      // At the edge a tap would turn the page.
      await page.touchscreen.tap(15, 150)
      await expect(panel(page)).toHaveCount(0)
      await expect(announced(page)).toHaveText('Page 4 of 12')
      await expect(reader(page)).toBeFocused()
      await page.touchscreen.tap(viewport.width - 15, 420)
      await expect(announced(page)).toHaveText('Page 5 of 12')
    })
  }

  test('explains the gestures, and goes on after that', async ({ page }) => {
    await openIssue(page, { readPage: 4 })
    await button(page, 'View').tap()
    await panel(page).getByRole('button', { name: 'Help' }).tap()
    const help = page.getByRole('dialog', { name: 'Reading by touch' })
    await expect(help.getByText('Double tap on a column')).toBeVisible()
    await help.getByRole('button', { name: 'Close' }).tap()
    await expect(help).toHaveCount(0)
    await expect(reader(page)).toBeFocused()
    await page.touchscreen.tap(375, 420)
    await expect(announced(page)).toHaveText('Page 5 of 12')
  })

  test('comes from below, with everything in sight and room for a finger', async ({ page }) => {
    await openIssue(page, { readPage: 4 })
    await button(page, 'View').click()
    await expect(panel(page)).toBeVisible()
    const bottom = async () => {
      const { y, height } = await box(panel(page))

      return Math.round(y + height)
    }
    await expect.poll(bottom).toBe(PHONE.height)
    const sheet = await box(panel(page))
    expect(sheet.y).toBeGreaterThan(PHONE.height * 0.29)
    for (const name of ['Download the file', 'Full screen', 'Help']) await expect(panel(page).getByRole('button', { name })).toBeInViewport({ ratio: 1 })
    // The choices of a group stand in columns of one width, as far as their words allow.
    const places = await Promise.all(['Two where they fit', 'One page', 'Two pages', 'Scroll'].map(name => (
      box(panel(page).getByRole('radio', { name, exact: true }))
    )))
    expect(new Set(places.map(({ x }) => x)).size).toBe(2)
    expect(new Set(places.map(({ width }) => Math.round(width))).size).toBe(1)
    // A switch is pressed anywhere in its line.
    for (const choice of await panel(page).locator('button:not([role="switch"]), label').all()) expect((await box(choice)).height).toBeGreaterThanOrEqual(44)
  })
})
