import { expect, test, type Locator, type Page } from '@playwright/test'
import {
  announced,
  box,
  expectColor,
  leaveFixture,
  openIssue,
  PHONE,
  picture,
  reachFixture,
  reader,
  restingBox,
} from './reader-page'
import { A4, serveSampleIssue, type SampleMark, type SampleServer } from './sample-issue'
import { HILL, ON_HILL, sampleWords } from './sample-page'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const bar = (page: Page, name = 'Selected words') => page.getByRole('toolbar', { name })
const onPage = (page: Page, number: number, what: string) => page.locator(`[data-page="${number}"] ${what}`)
const wordsOf = (page: number) => sampleWords(page, A4, '')
/** The place of a word in reading order, by its text and how often that came before. */
const indexOf = (page: number, text: string, after = 0) => wordsOf(page).findIndex((word, index) => index >= after && word.text === text)

/** Where a word stands in the window. */
async function placeOf(page: Page, number: number, index: number) {
  const sheet = await restingBox(picture(page, number))
  const [left, top, right, bottom] = wordsOf(number)[index].box

  return {
    left: sheet.x + sheet.width * left / 10_000,
    right: sheet.x + sheet.width * right / 10_000,
    top: sheet.y + sheet.height * top / 10_000,
    bottom: sheet.y + sheet.height * bottom / 10_000,
    x: sheet.x + sheet.width * (left + right) / 20_000,
    y: sheet.y + sheet.height * (top + bottom) / 20_000,
  }
}

async function waitForWords(page: Page, server: SampleServer, number: number) {
  await expect.poll(() => server.wordsGiven).toContain(number)
  await page.evaluate(() => new Promise(resolve => { setTimeout(resolve, 100) }))
}

async function dragOver(page: Page, number: number, first: number, last: number) {
  const [from, to] = [await placeOf(page, number, first), await placeOf(page, number, last)]
  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move((from.x + to.x) / 2, (from.y + to.y) / 2, { steps: 4 })
  await page.mouse.move(to.x, to.y, { steps: 4 })
  await page.mouse.up()
}

const said = (page: number, first: number, last: number) => wordsOf(page).slice(first, last + 1).map(({ text }) => text).join(' ')

/** A highlight over whole words, as the server stores it. */
function highlightOver(page: number, first: number, last: number, color = 'yellow', note: string | null = null): SampleMark {
  const words = wordsOf(page).slice(first, last + 1)
  const lines = [...new Set(words.map(({ line }) => line))].map(line => {
    const boxes = words.filter(word => word.line === line).map(word => word.box)

    return [
      Math.min(...boxes.map(([left]) => left)),
      Math.min(...boxes.map(([, top]) => top)),
      Math.max(...boxes.map(([, , right]) => right)),
      Math.max(...boxes.map(([, , , bottom]) => bottom)),
    ]
  })

  return { id: `sample${color}`, page, note, text: said(page, first, last), color, lines }
}

/** That a drawn line lies on the words from `first` to `last`, which stand in one line. */
async function expectOver(page: Page, line: Locator, number: number, first: number, last: number) {
  const [drawn, start, end] = [await restingBox(line), await placeOf(page, number, first), await placeOf(page, number, last)]
  expect(Math.abs(drawn.x - start.left)).toBeLessThan(2)
  expect(Math.abs(drawn.x + drawn.width - end.right)).toBeLessThan(2)
  expect(Math.abs(drawn.y - start.top)).toBeLessThan(2)
}

test('selects words with the mouse over two lines, highlights them, and shows them on another device', async ({ page }) => {
  const server = await openIssue(page, { readPage: 4 })
  await waitForWords(page, server, 4)
  const first = indexOf(4, 'harbour', 4)
  const last = wordsOf(4).findIndex(({ line }) => line === wordsOf(4)[first].line + 1) + 1
  await dragOver(page, 4, first, last)
  await expect(onPage(page, 4, '[data-selected-words] span')).toHaveCount(2)
  await expect(bar(page)).toBeVisible()
  await bar(page).getByRole('button', { name: 'Green highlight' }).click()

  await expect(bar(page)).toHaveCount(0)
  await expect(onPage(page, 4, '[data-selected-words]')).toHaveCount(0)
  await expect(onPage(page, 4, '[data-highlight="green"]')).toHaveCount(1)
  await expect.poll(() => server.marks).toEqual([
    { ...highlightOver(4, first, last, 'green'), id: 'sampleHighlight000001' },
  ])
  // What another device draws from the stored lines lies on the same words.
  await page.reload()
  const lines = onPage(page, 4, '[data-highlight="green"] > div > span')
  await expect(lines).toHaveCount(2)
  const second = wordsOf(4).findIndex(({ line }) => line === wordsOf(4)[first].line + 1)
  await expectOver(page, lines.first(), 4, first, second - 1)
  await expectOver(page, lines.last(), 4, second, last)
})

test('copies the words with the bar and with the keys', async ({ page, browserName }) => {
  await page.addInitScript(() => {
    const copied: string[] = []
    const real = navigator.clipboard.writeText.bind(navigator.clipboard)
    navigator.clipboard.writeText = text => {
      copied.push(text)
      return real(text)
    }
    Object.assign(window, { copied })
  })
  if (browserName === 'chromium') await page.context().grantPermissions(['clipboard-write'])
  const server = await openIssue(page, { readPage: 4 })
  await waitForWords(page, server, 4)
  const first = indexOf(4, 'harbour', 4)
  await dragOver(page, 4, first + 6, first)
  await bar(page).getByRole('button', { name: 'Copy' }).click()
  await expect(page.getByText('Copied', { exact: true })).toBeVisible()
  await page.keyboard.press('ControlOrMeta+c')
  const copied = () => page.evaluate(() => (window as unknown as { copied: string[] }).copied)
  await expect.poll(copied).toEqual([said(4, first, first + 6), said(4, first, first + 6)])
})

test('selects through both columns, and moves an enlarged page from beside the words', async ({ page }) => {
  const server = await openIssue(page, { readPage: 4 })
  await waitForWords(page, server, 4)
  const words = wordsOf(4)
  const second = words.findIndex(({ box: [left] }, index) => index > 10 && left > 5000)
  await dragOver(page, 4, second - 2, second + 1)
  await expect(onPage(page, 4, '[data-selected-words] span')).toHaveCount(2)
  await page.keyboard.press('Escape')
  await expect(bar(page)).toHaveCount(0)

  await page.keyboard.press('+')
  await page.keyboard.press('+')
  const before = await restingBox(picture(page, 4))
  // The picture above the headline, below the upper bar.
  const beside = { x: before.x + before.width * 0.5, y: 100 }
  await page.mouse.move(beside.x, beside.y)
  await page.mouse.down()
  await page.mouse.move(beside.x - 80, beside.y + 10, { steps: 4 })
  await page.mouse.up()
  await expect(onPage(page, 4, '[data-selected-words]')).toHaveCount(0)
  expect((await restingBox(picture(page, 4))).x).toBeCloseTo(before.x - 80, 0)
})

test('has the shape of a text cursor over words and of a hand beside them', async ({ page }) => {
  const server = await openIssue(page, { readPage: 4 })
  await waitForWords(page, server, 4)
  await page.keyboard.press('+')
  const word = await placeOf(page, 4, 1)
  const shape = () => page.evaluate(({ x, y }) => getComputedStyle(document.elementFromPoint(x, y)!).cursor, { x: word.x, y: word.y })
  await page.mouse.move(word.x, word.y)
  await expect.poll(shape).toBe('text')
  await page.mouse.move(word.x, word.y - 120)
  await expect.poll(shape).toBe('grab')
})

test('keeps a highlight on its words in every size, layout and paper', async ({ page }) => {
  const first = indexOf(4, 'harbour', 4)
  const server = await openIssue(page, { readPage: 4, marks: [highlightOver(4, first, first + 1, 'pink')] })
  await waitForWords(page, server, 4)
  const line = onPage(page, 4, '[data-highlight="pink"] > div > span')
  const check = () => expectOver(page, line, 4, first, first + 1)
  await check()

  const choose = async (name: string) => {
    await page.getByRole('button', { name: 'View' }).click()
    await page.getByRole('radio', { name }).click()
    await page.keyboard.press('Escape')
    await expect(page.getByRole('dialog', { name: 'View' })).toHaveCount(0)
  }
  const colors = new Set<string>()
  const color = () => line.evaluate(element => getComputedStyle(element).backgroundColor)
  for (const paper of ['As printed', 'Warm', 'Dimmed', 'Inverted']) {
    await choose(paper)
    await check()
    colors.add(await color())
  }
  // Inverted paper has colors of its own, and the others share theirs.
  expect(colors.size).toBe(2)
  await choose('One page')
  await check()
  await choose('Fit width')
  await check()
  await page.keyboard.press('+')
  await check()
})

test('lies on light paper as ink does, which makes nothing below it paler, and as a plain fill on inverted paper', async ({ page }) => {
  const hill = { id: 'onTheHill', page: 4, note: null, text: 'the hill', color: 'yellow', lines: [[...ON_HILL]] }
  await openIssue(page, { readPage: 4, marks: [hill, highlightOver(4, 4, 30, 'green')] })
  await expect(picture(page, 4)).toBeVisible()
  const [yellow, opacity] = [[255, 208, 0], 0.4]
  const inked = HILL.map((value, index) => Math.round(value * (1 - opacity) + value * yellow[index] / 255 * opacity))
  const middle = async () => {
    const sheet = await restingBox(picture(page, 4))
    const [left, top, right, bottom] = ON_HILL

    return {
      x: Math.round(sheet.x + sheet.width * (left + right) / 20_000),
      y: Math.round(sheet.y + sheet.height * (top + bottom) / 20_000),
    }
  }
  await expectColor(page, await middle(), inked)
  for (let press = 0; press < 2; press++) await page.keyboard.press('+')
  await expectColor(page, await middle(), inked)
  await page.keyboard.press('0')

  await page.getByRole('button', { name: 'View' }).click()
  await page.getByRole('radio', { name: 'Inverted' }).click()
  await page.keyboard.press('Escape')
  await expect(page.getByRole('dialog', { name: 'View' })).toHaveCount(0)
  // The fill of inverted paper lightens what is dark there, such as this sky, and never turns it black.
  const blend = onPage(page, 4, '[data-highlight="yellow"] > div')
  await expect.poll(() => blend.evaluate(element => getComputedStyle(element).mixBlendMode)).toBe('normal')
})

test('goes from a word cursor to a stored highlight with the keys alone, and changes and removes it', async ({ page }) => {
  const server = await openIssue(page, { readPage: 4 })
  await waitForWords(page, server, 4)
  const cursor = onPage(page, 4, '[data-word-cursor]')
  await page.keyboard.press('Enter')
  await expect(cursor).toHaveCount(1)
  await expectOver(page, cursor, 4, 0, 0)
  await page.keyboard.press('ArrowDown')
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 4 and 5 of 12')
  await page.keyboard.press('Shift+ArrowRight')
  await page.keyboard.press('Shift+ArrowRight')
  await expect(page.getByText('Music plays')).toBeAttached()

  await page.keyboard.press('Enter')
  await expect(bar(page).getByRole('button', { name: 'Copy' })).toBeFocused()
  await page.keyboard.press('ArrowRight')
  await expect(bar(page).getByRole('button', { name: 'Search this issue' })).toBeFocused()
  await page.keyboard.press('ArrowRight')
  await expect(bar(page).getByRole('button', { name: 'Yellow highlight' })).toBeFocused()
  await page.keyboard.press('Enter')
  await expect.poll(() => server.marks.map(({ color }) => color)).toEqual(['yellow'])
  expect(server.marks[0].text!.split(' ')).toHaveLength(3)
  expect(said(4, 0, wordsOf(4).length)).toContain(server.marks[0].text)
  await expect(reader(page)).toBeFocused()

  // The cursor is still there, on the highlight.
  await page.keyboard.press('Enter')
  const opened = bar(page, 'Yellow highlight')
  await expect(opened.getByRole('button', { name: 'Copy' })).toBeFocused()
  await page.keyboard.press('End')
  await expect(opened.getByRole('button', { name: 'Remove the highlight' })).toBeFocused()
  await page.keyboard.press('Enter')
  await expect.poll(() => server.marks).toEqual([])
  await page.getByRole('button', { name: 'Undo' }).click()
  await expect(onPage(page, 4, '[data-highlight="yellow"]')).toHaveCount(1)
})

test('marks a phrase from the search in all issues where its words stand together, and nowhere else', async ({ page }) => {
  const server = await serveSampleIssue(page, { readPage: 2 })
  await page.goto(`/reading?q=${encodeURIComponent('"climate change"')}`)
  await page.getByRole('link', { name: /^Page 4/ }).click()
  await waitForWords(page, server, 4)
  const together = wordsOf(4).flatMap(({ text }, index) => (
    text === 'climate' && wordsOf(4)[index + 1].text === 'change' ? [index] : []
  ))
  const finds = onPage(page, 4, '[data-find]')
  const lines = together.reduce((sum, index) => sum + (wordsOf(4)[index].line === wordsOf(4)[index + 1].line ? 1 : 2), 0)
  expect(together.length).toBeGreaterThan(0)
  await expect(finds).toHaveCount(lines)
  await expect(page.getByText(new RegExp(`^${together.length} finds? on page 4`))).toBeAttached()
  await expectOver(page, finds.first(), 4, together[0], lines === together.length ? together[0] + 1 : together[0])

  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 6 and 7 of 12')
  await expect(page).toHaveURL(/\?q=%22climate\+change%22$/)
  await page.getByRole('button', { name: 'Search this issue' }).click()
  await expect(page.getByRole('textbox', { name: 'Words on the pages' })).toHaveValue('"climate change"')
  await page.getByRole('textbox', { name: 'Words on the pages' }).fill('')
  await expect(page.locator('[data-find]')).toHaveCount(0)
})

test('brings a find, a highlight and the word cursor into sight on a page that is larger than the window', async ({ page }) => {
  const last = wordsOf(9).length - 1
  const server = await openIssue(page, { readPage: 2, marks: [highlightOver(9, last - 1, last, 'blue')] })
  await page.getByRole('button', { name: 'View' }).click()
  await page.getByRole('radio', { name: 'One page' }).click()
  await page.getByRole('radio', { name: 'Fit width' }).click()
  await page.keyboard.press('Escape')
  await expect(page.getByRole('dialog', { name: 'View' })).toHaveCount(0)

  await page.keyboard.press('o')
  await page.getByRole('tab', { name: 'Bookmarks' }).click()
  await page.getByRole('button', { name: /^Blue highlight, page 9/ }).click()
  await expect(announced(page)).toHaveText('Page 9 of 12')
  await expect(onPage(page, 9, '[data-highlight="blue"] > div > span').first()).toBeInViewport({ ratio: 0.9 })
  await page.keyboard.press('o')

  await waitForWords(page, server, 9)
  await page.keyboard.press('Enter')
  const cursor = onPage(page, 9, '[data-word-cursor]')
  for (let line = 0; line < 30; line++) await page.keyboard.press('ArrowUp')
  await expect(cursor).toBeInViewport({ ratio: 0.9 })
  for (let line = 0; line < 60; line++) await page.keyboard.press('ArrowDown')
  await expect(cursor).toBeInViewport({ ratio: 0.9 })
})

test('keeps the bar inside of a phone, clear of the words and of the bars of the reader', async ({ page }) => {
  await page.setViewportSize(PHONE)
  const last = wordsOf(4).length - 1
  const marks = [highlightOver(4, 0, 3, 'yellow', 'For Ghita, who has the old card'), highlightOver(4, last - 1, last, 'pink')]
  const server = await openIssue(page, { readPage: 4, marks })
  await waitForWords(page, server, 4)
  for (const [index, name] of [[1, 'Yellow highlight'], [last, 'Pink highlight']] as const) {
    const word = await placeOf(page, 4, index)
    await page.mouse.click(word.x, word.y)
    const place = await box(bar(page, name))
    expect(place.x).toBeGreaterThanOrEqual(0)
    expect(place.x + place.width).toBeLessThanOrEqual(PHONE.width)
    expect(place.y + place.height < word.top || place.y > word.bottom).toBe(true)
    expect(place.y).toBeGreaterThan(48)
    expect(place.y + place.height).toBeLessThan(PHONE.height - 48)
  }
})

test('looks for the selected words in the whole issue, and steps through the pages that have them', async ({ page }) => {
  const server = await openIssue(page, { readPage: 4 })
  await waitForWords(page, server, 4)
  const [first, second] = [await placeOf(page, 4, 1), await placeOf(page, 4, 1)]
  await page.mouse.move(first.x - 4, first.y)
  await page.mouse.down()
  await page.mouse.move(second.x + 4, second.y, { steps: 4 })
  await page.mouse.up()
  await bar(page).getByRole('button', { name: 'Search this issue' }).click()
  const field = page.getByRole('textbox', { name: 'Words on the pages' })
  await expect(field).toBeFocused()
  await expect(field).toHaveValue('harbour')
  const strip = page.getByRole('group', { name: 'Finds' })
  await expect(strip).toHaveText(/^\d+ pages$/)
  await page.keyboard.press('F3')
  await expect(strip.getByRole('status')).toHaveText(/^\d+ of \d+ pages$/)
  await expect(page.locator('[data-chosen-find]').first()).toBeAttached()
})

test('keeps the entry of the find in sight to which somebody steps, and goes round at the end', async ({ page }) => {
  await page.setViewportSize({ width: 1400, height: 600 })
  await openIssue(page, { pageCount: 100, readPage: 2 })
  const pages = Array.from({ length: 30 }, (_, index) => ({ page: 3 * index + 3, line: [{ text: 'harbour', match: true }] }))
  await page.route('**/search?q=*', route => route.fulfill({ json: { data: { total: pages.length, pages } } }))
  await page.keyboard.press('Control+f')
  await page.keyboard.type('harbour')
  await page.keyboard.press('Enter')
  const entry = (number: number) => page.getByRole('complementary').getByRole('button', { name: new RegExp(`^Page ${number}\\b`) })
  await expect(entry(3)).toBeInViewport({ ratio: 1 })
  await expect(entry(60)).not.toBeInViewport()
  for (let step = 1; step <= 20; step++) await page.keyboard.press('F3')
  await expect(announced(page)).toHaveText('Pages 60 and 61 of 100')
  await expect(entry(60)).toBeInViewport({ ratio: 1 })
  for (let step = 1; step <= 11; step++) await page.keyboard.press('F3')
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 100')
  await expect(entry(3)).toBeInViewport({ ratio: 1 })
})

test('fits the column under a double click, and leads back with the next one', async ({ page }) => {
  await page.setViewportSize(PHONE)
  const server = await openIssue(page, { readPage: 4 })
  await waitForWords(page, server, 4)
  const whole = await restingBox(picture(page, 4))
  const word = wordsOf(4)[2]
  const at = await placeOf(page, 4, 2)
  await page.mouse.dblclick(at.x, at.y)
  await expect.poll(async () => (await box(picture(page, 4))).width).toBeGreaterThan(whole.width * 1.1)
  const fitted = await restingBox(picture(page, 4))
  // The words of the block lie in the window with room at both sides.
  const block = wordsOf(4).filter(other => other.block === word.block).map(other => other.box)
  const [left, right] = [Math.min(...block.map(sides => sides[0])), Math.max(...block.map(sides => sides[2]))]
    .map(side => fitted.x + fitted.width * side / 10_000)
  expect(left).toBeGreaterThanOrEqual(0)
  expect(right).toBeLessThanOrEqual(PHONE.width)
  await page.mouse.dblclick(195, 420)
  await expect.poll(async () => (await box(picture(page, 4))).width).toBeCloseTo(whole.width, 0)
})

test('leaves the strip, the way back and the next issue apart on a phone', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await openIssue(page, { readPage: 4 })
  await page.keyboard.press('Control+f')
  await page.getByRole('textbox', { name: 'Words on the pages' }).fill('harbour')
  await page.keyboard.press('Enter')
  const strip = page.getByRole('group', { name: 'Finds' })
  await expect(strip).toBeAttached()
  await page.keyboard.press('Escape')
  await page.keyboard.press('End')
  const parts = [strip, page.getByRole('button', { name: /^Back to page/ }), page.getByRole('button', { name: /^Next issue/ })]
  const places = []
  for (const part of parts) {
    await expect(part).toBeVisible()
    await part.click({ trial: true, position: { x: 4, y: 4 } })
    places.push(await box(part))
  }
  for (const [index, one] of places.entries()) {
    for (const other of places.slice(index + 1)) {
      const isApart = one.x + one.width <= other.x || other.x + other.width <= one.x || one.y + one.height <= other.y || other.y + other.height <= one.y
      expect(isApart).toBe(true)
    }
  }
})

test('has a bar that fits beside the words, with words on its buttons as soon as there is room', async ({ page }) => {
  await openIssue(page, { readPage: 4, marks: [highlightOver(4, 0, 3, 'yellow')] })
  for (const [width, text] of [[500, 'CopySearchNoteRemove'], [460, '']] as const) {
    await page.setViewportSize({ width, height: 800 })
    await expect(picture(page, 4)).toBeVisible()
    const { x, y } = await placeOf(page, 4, 1)
    await page.mouse.click(x, y)
    await expect(bar(page, 'Yellow highlight')).toBeVisible()
    expect(await bar(page, 'Yellow highlight').textContent()).toBe(text)
    const place = await box(bar(page, 'Yellow highlight'))
    // The colors are round, and everything stands on one line.
    const color = bar(page, 'Yellow highlight').getByRole('button', { name: 'Green highlight' })
    expect(await box(color.locator('span'))).toMatchObject({ width: 20, height: 20 })
    const middles = await bar(page, 'Yellow highlight').getByRole('button').evaluateAll(buttons => (
      buttons.map(element => element.getBoundingClientRect()).map(({ top, height }) => top + height / 2)
    ))
    expect(Math.max(...middles) - Math.min(...middles)).toBeLessThan(1)
    expect(place.x).toBeGreaterThanOrEqual(8)
    expect(place.x + place.width).toBeLessThanOrEqual(width - 8)
    await page.keyboard.press('Escape')
    await expect(bar(page, 'Yellow highlight')).toHaveCount(0)
  }
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('selects the word that a finger rests on, and changes the selection with its handles', async ({ page, browserName }) => {
    test.skip(browserName !== 'chromium', 'Playwright moves fingers through the DevTools protocol of Chromium alone.')
    const server = await openIssue(page, { readPage: 4 })
    await waitForWords(page, server, 4)
    const session = await page.context().newCDPSession(page)
    const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', points: { x: number; y: number }[]) => (
      session.send('Input.dispatchTouchEvent', { type, touchPoints: points.map((point, id) => ({ ...point, id })) })
    )
    const word = await placeOf(page, 4, 0)
    // A little above the headline, as a finger lands.
    await touch('touchStart', [{ x: word.x, y: word.top - 10 }])
    await expect(onPage(page, 4, '[data-selected-words] span')).toHaveCount(1)
    await expect(bar(page)).toHaveCount(0)
    await touch('touchEnd', [])
    await expect(bar(page)).toBeVisible()

    const handle = await box(page.locator('[data-handle="end"]'))
    const [from, to] = [{ x: handle.x + handle.width / 2, y: handle.y + handle.height / 2 }, await placeOf(page, 4, 2)]
    await touch('touchStart', [from])
    for (let step = 1; step <= 5; step++) {
      await touch('touchMove', [{ x: from.x + (to.x - word.right) * step / 5, y: from.y + (to.y - word.y) * step / 5 }])
    }
    await touch('touchEnd', [])
    // At once: the finger let go while it moved, and the tap after that must not be lost.
    await bar(page).getByRole('button', { name: 'Yellow highlight' }).tap()
    await expect.poll(() => server.marks.map(({ text }) => text)).toEqual(['The harbour reads'])

    // A tap on the highlight opens its bar, and one beside it only ends that.
    await page.touchscreen.tap(word.x, word.y)
    await expect(bar(page, 'Yellow highlight')).toBeVisible()
    const rested = page.locator('[data-rested]')
    await expect(rested).toHaveCount(1)
    await page.touchscreen.tap(200, 200)
    await expect(bar(page, 'Yellow highlight')).toHaveCount(0)
    expect(await rested.count()).toBe(1)
  })
})
