import { expect, test, type Page } from '@playwright/test'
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
  wake,
} from './reader-page'
import { ISSUE_PATH, NEXT_ISSUE_ID, serveSampleIssue, SMALL, type SampleServer } from './sample-issue'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const panel = (page: Page) => page.getByRole('complementary', { name: 'Pages, bookmarks and search' })
const button = (page: Page, name: string | RegExp) => page.getByRole('button', { name, exact: typeof name === 'string' })
const sign = (page: Page, number: number) => page.locator(`[data-sign="${number}"]`)
/** What is drawn at the corner of a page that has no bookmark, while the bars are shown: with them everything fades. */
const outline = (page: Page, number: number) => (
  page.locator(`section:not([data-rested]) [data-ribbon][aria-label="Bookmark page ${number}"] svg`)
)
const smallPages = ({ pictures }: SampleServer) => pictures.filter(({ width }) => width === SMALL).map(({ page }) => page)

/** What the live updates tell every open page when a bookmark changed. */
const announceChange = (page: Page) => page.evaluate(() => (window as unknown as { announceChange: () => void }).announceChange())

async function openOverview(page: Page) {
  await page.keyboard.press('o')
  await expect(panel(page).getByRole('list', { name: 'Pages' })).toBeVisible()
}

test('loads the small pictures of an overview that are in sight or near it, a few at a time', async ({ page }) => {
  const server = await openIssue(page, { pageCount: 100, readPage: 50 })
  await expect(picture(page, 50)).toBeVisible()
  // The shown pages asked for theirs, too, until the large ones came.
  server.pictures.length = 0
  server.delay = 40
  await openOverview(page)
  const entry = (number: number) => panel(page).getByRole('button', { name: `Page ${number}`, exact: true })
  await expect(entry(50)).toBeInViewport()
  await expect(entry(50).locator('img')).toBeVisible()
  // The shown page stands in the middle.
  const [list, shown] = [await box(panel(page)), await box(entry(50))]
  expect(Math.abs(shown.y + shown.height / 2 - (list.y + list.height / 2))).toBeLessThan(80)

  await expect.poll(() => new Set(smallPages(server)).size).toBeGreaterThan(8)
  await page.waitForTimeout(500)
  const near = smallPages(server)
  expect(new Set(near).size).toBe(near.length)
  expect(near.length).toBeLessThan(35)
  expect(Math.min(...near)).toBeGreaterThan(30)
  expect(Math.max(...near)).toBeLessThan(70)
  // A picture that waits keeps the place that it has with the picture.
  const waiting = await box(entry(50))
  const small = await box(entry(50).locator('img'))
  expect(small.width).toBeGreaterThan(100)
  expect(small.width / small.height).toBeCloseTo(595 / 842, 2)
  server.delay = 0
  await entry(50).focus()
  await page.keyboard.press('End')
  await expect(entry(100).locator('img')).toBeVisible()
  expect((await box(entry(100))).height).toBeCloseTo(waiting.height, 0)
  expect(server.smallAtOnce).toBeLessThanOrEqual(4)
  await expect(entry(50)).toHaveCount(0)
})

test('puts the pages of a pair beside each other in the overview, whichever pairs there are', async ({ page }) => {
  await openIssue(page, { readPage: 2 })
  await openOverview(page)
  const entry = (number: number) => panel(page).getByRole('button', { name: `Page ${number}`, exact: true })
  const areInOneRow = async (one: number, other: number) => (await box(entry(one))).y === (await box(entry(other))).y
  await expect(entry(2)).toBeInViewport()
  expect([await areInOneRow(1, 2), await areInOneRow(2, 3), await areInOneRow(4, 5)]).toEqual([false, true, true])
  expect((await box(entry(1))).x).toBe((await box(entry(3))).x)

  await button(page, 'View').click()
  await page.getByRole('switch', { name: 'Move pairs by one page' }).click()
  await page.keyboard.press('Escape')
  await expect(announced(page)).toHaveText('Pages 1 and 2 of 12')
  await expect.poll(() => areInOneRow(1, 2)).toBe(true)
  expect([await areInOneRow(2, 3), await areInOneRow(3, 4)]).toEqual([false, true])
  await expect(page.getByRole('textbox', { name: 'Page number' })).toHaveValue('1–2')
})

test('follows a turn that leaves the view of the overview, until the member scrolls it', async ({ page }) => {
  await openIssue(page, { pageCount: 100, readPage: 2 })
  await button(page, 'Pages and bookmarks').click()
  const shown = panel(page).locator('[aria-current="page"]').first()
  for (let turn = 0; turn < 8; turn++) await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 18 and 19 of 100')
  await expect(shown).toBeInViewport()

  await panel(page).getByRole('button', { name: 'Page 18', exact: true }).hover()
  // Firefox scrolls by one view at most for each turn of the wheel.
  for (let turn = 0; turn < 6; turn++) {
    await page.mouse.wheel(0, 800)
    await page.waitForTimeout(100)
  }
  await expect(shown).not.toBeInViewport()
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 20 and 21 of 100')
  await expect(shown).not.toBeInViewport()
})

test('shows a bookmark from another device without a reload', async ({ context }) => {
  const server = await serveSampleIssue(context, { pageCount: 100, readPage: 40 })
  const [tablet, web] = [await context.newPage(), await context.newPage()]
  for (const device of [tablet, web]) {
    // A page that asks later than the other one sets the bookmark would have it from the start.
    const marked = device.waitForResponse(response => new URL(response.url()).pathname.endsWith('/marks'))
    await device.goto(ISSUE_PATH)
    await marked
    await expect(announced(device)).toHaveText('Pages 40 and 41 of 100')
  }

  await tablet.bringToFront()
  await tablet.keyboard.press('b')
  await expect(sign(tablet, 40)).toBeVisible()
  await expect.poll(() => server.marks.length).toBe(1)
  await expect(sign(web, 40)).toHaveCount(0)
  await web.bringToFront()
  await announceChange(web)
  await expect(sign(web, 40)).toBeVisible()
  await expect(announced(web)).toHaveText('Pages 40 and 41 of 100, page 40 bookmarked')
})

test('takes a bookmark back when the server refuses it', async ({ page }) => {
  const server = await openIssue(page)
  server.refusing = true
  await page.keyboard.press('b')
  await expect(page.getByText('Page 1 could not be bookmarked. Try again.')).toBeVisible()
  await expect(sign(page, 1)).toHaveCount(0)
  await expect(button(page, 'Bookmark page 1')).toBeVisible()
})

test('leads back to the page before a jump', async ({ page }) => {
  const server = await openIssue(page, { pageCount: 100, readPage: 12 })
  await openOverview(page)
  await page.keyboard.press('End')
  await page.keyboard.press('Enter')
  await expect(announced(page)).toHaveText('Page 100 of 100')
  await button(page, 'Back to page 12').click()
  await expect(announced(page)).toHaveText('Pages 12 and 13 of 100')
  await expect(button(page, /^Back to page/)).toHaveCount(0)
  await page.waitForTimeout(1200)
  expect(server.reports).toEqual([])
})

test('has everything for the keyboard alone', async ({ page }) => {
  const server = await openIssue(page, { pageCount: 100, readPage: 12, marks: [{ page: 40, note: null }] })
  await openOverview(page)
  await expect(panel(page).getByRole('button', { name: 'Page 12', exact: true })).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  await page.keyboard.press('Shift+Tab')
  await expect(panel(page).getByRole('tab', { name: 'Pages' })).toBeFocused()
  await page.keyboard.press('ArrowRight')
  await expect(panel(page).getByRole('tab', { name: 'Bookmarks' })).toBeFocused()
  await page.keyboard.press('Tab')
  await page.keyboard.press('Tab')
  await expect(panel(page).getByRole('button', { name: 'Copy all' })).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(panel(page).getByRole('button', { name: 'Page 40', exact: true })).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(announced(page)).toHaveText('Pages 40 and 41 of 100, page 40 bookmarked')

  await page.keyboard.press('Tab')
  await page.keyboard.press('Enter')
  await expect(page.getByRole('menuitem', { name: 'Add a note' })).toBeFocused()
  await page.keyboard.press('Enter')
  const note = page.getByRole('dialog', { name: 'Page 40' })
  // The dialog hides the menu from the roles while it fades out, and the menu gives the focus back at its end.
  await expect(page.locator('[role="menu"]')).toHaveCount(0)
  await expect(note.getByRole('textbox', { name: 'Note' })).toBeFocused()
  await page.keyboard.type('Bring this to Ove')
  await page.keyboard.press('Tab')
  await page.keyboard.press('Tab')
  await page.keyboard.press('Enter')
  await expect(note).toHaveCount(0)
  await expect.poll(() => server.marks).toEqual([{ page: 40, note: 'Bring this to Ove' }])

  // The focus is in the list again, and the keys of the reader work from there.
  await expect(panel(page).getByRole('button', { name: /^Page 40/ })).toBeFocused()
  await page.keyboard.press('Backspace')
  await expect(announced(page)).toHaveText('Pages 12 and 13 of 100')
  await page.keyboard.press('o')
  await expect(panel(page)).toHaveCount(0)
  await expect(reader(page)).toBeFocused()

  await button(page, 'View').focus()
  await page.keyboard.press('Enter')
  await expect(page.getByRole('radio', { name: 'Two where they fit' })).toBeFocused()
  await page.keyboard.press('ArrowDown')
  await expect(page.getByRole('radio', { name: 'One page' })).toBeChecked()
  await page.keyboard.press('Escape')
  await expect(announced(page)).toHaveText('Page 12 of 100')
  await expect(button(page, 'View')).toBeFocused()
})

test('keeps the focus in the panel when the last bookmark is removed there', async ({ page }) => {
  await openIssue(page, { marks: [{ page: 4, note: null }] })
  await openOverview(page)
  await panel(page).getByRole('tab', { name: 'Bookmarks' }).click()
  await button(page, 'Actions for the bookmark of page 4').click()
  await page.getByRole('menuitem', { name: 'Remove the bookmark' }).click()
  await expect(panel(page).getByText('No bookmarks yet.')).toBeVisible()
  await expect(panel(page).getByRole('tab', { name: 'Bookmarks' })).toBeFocused()

  await button(page, 'Undo').click()
  await expect(panel(page).getByRole('button', { name: 'Page 4', exact: true })).toBeVisible()
})

test('sets the bookmark of each page of a pair at its own corner, and leaves the corner to the turn at rest', async ({ page }) => {
  const server = await openIssue(page, { readPage: 4 })
  await expect(picture(page, 5)).toBeVisible()
  await page.mouse.move(700, 300)
  const [pair, ribbon] = [await restingBox(picture(page, 5)), await box(button(page, 'Bookmark page 5'))]
  expect(ribbon.width).toBe(44)
  expect(ribbon.x + ribbon.width).toBeCloseTo(pair.x + pair.width, 0)
  await button(page, 'Bookmark page 5').click()
  await expect(sign(page, 5)).toBeVisible()
  await expect.poll(() => server.marks).toEqual([{ page: 5, note: null }])
  const [offer, hung] = [await box(button(page, 'Add a note')), await box(sign(page, 5))]
  expect(offer.x + offer.width).toBeLessThan(hung.x)
  expect(Math.abs(offer.y - hung.y)).toBeLessThan(12)
  // The offer outlives the bars, and is still pressed there.
  await page.mouse.move(700, 300)
  await expect(page.locator('[data-rested]')).toBeVisible({ timeout: 6000 })
  await expect(button(page, 'Add a note')).toHaveCSS('opacity', '1')
  expect((await box(button(page, 'Add a note'))).y).toBe(offer.y)
  await expect(page.locator('[data-ribbon]').last()).toHaveCSS('pointer-events', 'none')
  await button(page, 'Add a note').click()
  await expect(page.getByRole('dialog', { name: 'Page 5' }).getByRole('textbox', { name: 'Note' })).toBeFocused()
})

test('draws the outline for a new bookmark for a mouse near the corner and for the focus alone', async ({ page }) => {
  await openIssue(page, { readPage: 4 })
  const { x, width } = await restingBox(picture(page, 5))
  // The upper bar covers the corner of a page that fits the window, and the button hangs from its lower edge.
  const corner = { x: x + width, y: (await box(button(page, 'Bookmark page 5'))).y }
  for (const [beside, below, opacity] of [[90, 2, '1'], [110, 2, '0'], [2, 90, '1'], [2, 110, '0'], [60, 60, '1'], [75, 75, '0']] as const) {
    await page.mouse.move(corner.x - beside, corner.y + below)
    await expect(outline(page, 5)).toHaveCSS('opacity', opacity)
    await expect(outline(page, 4)).toHaveCSS('opacity', '0')
  }

  await page.mouse.move(700, 300)
  await button(page, 'Bookmark page 5').focus()
  await page.keyboard.press('Shift+Tab')
  await expect(outline(page, 5)).toHaveCSS('opacity', '0')
  await page.keyboard.press('Tab')
  await expect(outline(page, 5)).toHaveCSS('opacity', '1')
  await page.keyboard.press('Enter')
  await expect(sign(page, 5)).toBeVisible()
  await page.keyboard.press('Shift+Tab')
  // A ribbon that is set needs neither.
  await expect(sign(page, 5)).toHaveCSS('opacity', '1')
})

test.describe('by touch, with two pages side by side', () => {
  const viewport = { width: 1180, height: 820 }
  test.use({ hasTouch: true, viewport })

  test('sets the bookmark of a page with a tap on its corner, where nothing is drawn, and the help names it', async ({ page }) => {
    const server = await openIssue(page, { readPage: 4 })
    const { x, y, width } = await restingBox(picture(page, 5))
    if (await page.locator('[data-rested]').count() > 0) await page.touchscreen.tap(viewport.width / 2, 300)
    await expect(page.locator('[data-rested]')).toHaveCount(0)
    const control = await box(button(page, 'Bookmark page 5'))
    expect([control.width, control.height]).toEqual([44, 44])
    await page.touchscreen.tap(x + width - 22, Math.max(0, y) + 70)
    await expect(sign(page, 5)).toBeVisible()
    await expect.poll(() => server.marks).toEqual([{ page: 5, note: null }])
    // The press has kept the bars, and the other page shows that nothing is drawn with them.
    await expect(outline(page, 4)).toHaveCSS('opacity', '0')
    await expect(announced(page)).toHaveText('Pages 4 and 5 of 12, page 5 bookmarked')

    await button(page, 'View').tap()
    await page.getByRole('dialog', { name: 'View' }).getByRole('button', { name: 'Help' }).tap()
    await expect(page.getByRole('dialog', { name: 'Reading by touch' }).getByText('Tap the upper corner of a page')).toBeVisible()
  })
})

test('shows the words of a highlight while its note is written, over pages that stay clear', async ({ page }) => {
  const text = 'The harbour library opens its reading room again after a winter of repairs. '.repeat(8).trim()
  await openIssue(page, { readPage: 4, marks: [{ id: 'mark-long', page: 4, note: null, text, color: 'green', lines: [[1000, 1000, 4500, 1200]] }] })
  await page.keyboard.press('o')
  await panel(page).getByRole('tab', { name: 'Bookmarks' }).click()
  await panel(page).getByRole('button', { name: 'Actions for the highlight on page 4' }).click()
  await page.getByRole('menuitem', { name: 'Add a note' }).click()
  const note = page.getByRole('dialog', { name: 'Page 4' })
  const quote = note.locator('blockquote')
  await expect(quote).toHaveText(text)
  const lines = await quote.evaluate(element => [element.clientHeight, element.scrollHeight, parseFloat(getComputedStyle(element).lineHeight)])
  expect(Math.round(lines[0] / lines[2])).toBe(4)
  expect(lines[1]).toBeGreaterThan(lines[0])
  await expect(page.locator('[data-slot="dialog-overlay"], [data-slot="sheet-overlay"]')).toHaveCount(0)
})

test('writes the note that is offered beside the ribbon of a new bookmark', async ({ page }) => {
  const server = await openIssue(page)
  await page.keyboard.press('b')
  await button(page, 'Add a note').click()
  const note = page.getByRole('dialog', { name: 'Page 1' })
  await expect(note.locator('blockquote')).toHaveCount(0)
  await expect(note.getByRole('textbox', { name: 'Note' })).toBeFocused()
  await page.keyboard.type('book of the harbour')
  await note.getByRole('button', { name: 'Save' }).click()
  await expect(note).toHaveCount(0)
  expect(server.marks).toEqual([{ page: 1, note: 'book of the harbour' }])
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Pages 2 and 3 of 12')
})

test('opens the note of a bookmark at its ribbon, which has lines of writing, and keeps words that were not saved', async ({ page }) => {
  const server = await openIssue(page, { readPage: 4, marks: [{ page: 4, note: 'For Ghita Nørby' }, { page: 5, note: null }] })
  await expect(sign(page, 4).locator('path')).toHaveCount(2)
  await expect(sign(page, 5).locator('path')).toHaveCount(1)
  await page.mouse.move(700, 300)
  const ribbon = button(page, 'Edit the note of page 4')
  const [hung, pressed] = [await restingBox(sign(page, 4)), await box(ribbon)]
  expect(Math.abs(hung.x + hung.width / 2 - pressed.x - pressed.width / 2)).toBeLessThan(1)
  await ribbon.click()
  const note = page.getByRole('dialog', { name: 'Page 4' })
  const field = note.getByRole('textbox', { name: 'Note' })
  await expect(field).toHaveValue('For Ghita Nørby')
  await page.keyboard.type(', who has the old card')
  await page.keyboard.press('Escape')
  await expect(note).toHaveCount(0)
  await expect(reader(page)).toBeFocused()
  expect(server.marks[0].note).toBe('For Ghita Nørby')

  await wake(page)
  await ribbon.click()
  await expect(field).toHaveValue('For Ghita Nørby, who has the old card')
  await expect(note.getByText('These words are not saved yet.')).toBeVisible()
  await page.keyboard.press('Control+Enter')
  await expect(note).toHaveCount(0)
  await expect.poll(() => server.marks[0].note).toBe('For Ghita Nørby, who has the old card')

  await wake(page)
  await ribbon.click()
  await note.getByRole('button', { name: 'Remove the bookmark' }).click()
  await expect(note).toHaveCount(0)
  await expect(sign(page, 4)).toHaveCount(0)
  await expect.poll(() => server.marks).toEqual([{ page: 5, note: null }])
})

test('puts the paper over the pages without a change of their place or another picture', async ({ page }) => {
  const server = await openIssue(page, { readPage: 6, marks: [{ page: 6, note: null }] })
  await expect(picture(page, 7)).toBeVisible()
  const [place, signPlace] = [await restingBox(picture(page, 6)), await restingBox(sign(page, 6))]
  await page.waitForTimeout(300)
  const loaded = server.pictures.length
  // The left margin of the page is white as printed.
  const near = (color: number[]) => expectColor(page, { x: Math.ceil(place.x) + 20, y: 400 }, color)

  for (const [name, color] of [['Warm', [246, 230, 200]], ['Dimmed', [173, 173, 173]], ['Inverted', [0, 0, 0]]] as const) {
    await button(page, 'View').click()
    await page.getByRole('radio', { name }).click()
    await page.keyboard.press('Escape')
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await near([...color])
    expect(await restingBox(picture(page, 6))).toEqual(place)
    expect(await restingBox(sign(page, 6))).toEqual(signPlace)
  }
  expect(server.pictures.length).toBe(loaded)

  await page.reload()
  await expect(reader(page)).toHaveAttribute('data-paper', 'inverted')
})

test('keeps the sign in sight below the upper bar, and at the edge of the page when the controls rest', async ({ page }) => {
  await openIssue(page, { readPage: 4, marks: [{ page: 4, note: null }] })
  await page.mouse.move(700, 400)
  const bar = await box(page.getByRole('button', { name: 'Back', exact: true }))
  expect((await restingBox(sign(page, 4))).y).toBeGreaterThan(bar.y + bar.height)
  await expect(page.locator('[data-rested]')).toBeVisible({ timeout: 6000 })
  await expect.poll(async () => (await box(sign(page, 4))).y).toBeCloseTo((await box(picture(page, 4))).y, 0)
  // Page 5 goes out of sight with this zoom, and page 4 keeps its sign inside the window.
  await page.mouse.move(120, 300)
  await page.keyboard.down('Control')
  for (let notch = 0; notch < 4; notch++) await page.mouse.wheel(0, -120)
  await page.keyboard.up('Control')
  const zoomed = await restingBox(sign(page, 4))
  expect(zoomed.x).toBeGreaterThanOrEqual(0)
  expect(zoomed.x).toBeLessThan(40)
})

test('keeps the upper bar in one row on a phone, where the panel covers the pages', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await openIssue(page, { readPage: 4 })
  const bar = page.getByRole('heading', { name: 'Sample Weekly' }).locator('xpath=../..')
  const buttons = bar.getByRole('button')
  await expect(buttons).toHaveCount(6)
  const places = await buttons.evaluateAll(elements => elements.map(element => {
    const { left, right, top, bottom } = element.getBoundingClientRect()

    return { left, right, middle: (top + bottom) / 2 }
  }))
  for (const [index, { left, right, middle }] of places.entries()) {
    expect(middle).toBeCloseTo(places[0].middle, 0)
    expect(left).toBeGreaterThanOrEqual(places[index - 1]?.right ?? 0)
    expect(right).toBeLessThanOrEqual(PHONE.width)
  }
  expect((await box(page.getByRole('heading', { name: 'Sample Weekly' }))).width).toBeGreaterThan(80)

  await button(page, 'Pages and bookmarks').click()
  await expect.poll(async () => (await box(panel(page))).width).toBe(PHONE.width)
  await page.setViewportSize({ width: 879, height: 900 })
  await expect.poll(async () => (await box(panel(page))).width).toBe(879)
  await page.setViewportSize({ width: 880, height: 900 })
  await expect.poll(async () => (await box(panel(page))).width).toBe(320)
  await page.setViewportSize(PHONE)
  await panel(page).getByRole('button', { name: 'Page 6', exact: true }).click()
  await expect(panel(page)).toHaveCount(0)
  await expect(announced(page)).toHaveText('Page 6 of 12')
})

test('opens the next issue in the place of this one', async ({ page }) => {
  await serveSampleIssue(page, { readPage: 10 })
  await page.goto('/')
  await page.getByRole('link', { name: 'Open the issue' }).click()
  await expect(announced(page)).toHaveText('Pages 10 and 11 of 12')
  await expect(button(page, /^Next issue/)).toHaveCount(0)
  await page.keyboard.press('f')
  await page.keyboard.press('ArrowRight')
  // Keys still end at the last page.
  await page.keyboard.press('ArrowRight')
  await expect(announced(page)).toHaveText('Page 12 of 12')
  await button(page, 'Next issue Week 52, 2026').click()

  await expect(page).toHaveURL(new RegExp(`${NEXT_ISSUE_ID}$`))
  await expect(page.getByRole('region', { name: 'Sample Weekly, Week 52, 2026' })).toBeFocused()
  await expect(button(page, 'Leave full screen')).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(button(page, 'Full screen')).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(page.getByRole('link', { name: 'Open the issue' })).toBeVisible()
})

test('lists the bookmarks of all issues, and opens an issue at one', async ({ page }) => {
  await serveSampleIssue(page, { readPage: 2, marks: [{ page: 4, note: null }, { page: 9, note: 'The harbour library' }] })
  await page.goto('/reading/bookmarks')
  const listed = page.getByRole('main').getByRole('link')
  await expect(listed).toHaveCount(2)
  await button(page, /^Actions for the bookmark of page 4 in Sample Weekly/).click()
  await page.getByRole('menuitem', { name: 'Remove the bookmark' }).click()
  await expect(listed).toHaveCount(1)
  await expect(listed).toBeFocused()
  await button(page, 'Undo').click()
  await expect(listed).toHaveCount(2)

  await page.getByRole('textbox', { name: 'Notes and highlights' }).fill('harbour')
  await page.keyboard.press('Enter')
  await expect(page.getByRole('main').getByRole('link')).toHaveCount(1)
  await page.getByRole('link', { name: /page 9/ }).click()
  await expect(announced(page)).toHaveText('Pages 8 and 9 of 12, page 9 bookmarked')
  await page.keyboard.press('Escape')
  await expect(page.getByRole('textbox', { name: 'Notes and highlights' })).toHaveValue('harbour')
})
