import { expect, test } from '@playwright/test'
import {
  box,
  leaveFixture,
  openBook,
  pages,
  PHONE,
  press,
  reachFixture,
  reader,
  selectWords,
  wake,
  wordsInSight,
  wordsOutOfSight,
} from './book-page'
import { lighthouse } from './sample-book'

const PASSAGE = 'boats lay close together'
/** Whole words are selected, with the comma behind the last one. */
const WORDS = `${PASSAGE},`

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const sign = (page: Parameters<typeof reader>[0]) => page.locator('[data-sign]')

test('hangs the ribbon of a bookmark on the page of its words, whatever the size of the text', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  await page.keyboard.press('b')
  await expect(sign(page)).toHaveCount(1)
  expect((await box(sign(page))).x).toBeLessThan(100)
  await expect.poll(() => server.marks).toMatchObject([{ kind: 'bookmark', section: 2, start: 0 }])

  await page.keyboard.press('ArrowRight')
  await expect(sign(page)).toHaveCount(0)
  await page.keyboard.press('ArrowLeft')
  await page.keyboard.press('+')
  await page.keyboard.press('+')
  await expect(sign(page)).toHaveCount(1)
  await page.keyboard.press('b')
  await expect(sign(page)).toHaveCount(0)
  await expect.poll(() => server.marks).toEqual([])
})

test('sets the bookmark of each of two pages at its own corner, and offers its note there', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  await page.mouse.move(600, 300)
  await page.mouse.move(640, 340)
  const right = page.getByRole('button', { name: 'Bookmark the right page' })
  const { x, y } = await box(right)
  // The outline is there for a mouse near the corner alone. With the bars everything would fade.
  const outline = page.locator('section:not([data-rested]) [data-ribbon][aria-label="Bookmark the right page"] svg')
  await page.mouse.move(x - 40, y + 20)
  await expect(outline).toHaveCSS('opacity', '1')
  await page.mouse.move(640, 340)
  await expect(outline).toHaveCSS('opacity', '0')
  await right.click()
  await expect(sign(page)).toHaveCount(1)
  const [hung, offer] = [await box(sign(page)), await box(page.getByRole('button', { name: 'Add a note' }))]
  expect(hung.x).toBeGreaterThan(640)
  expect(offer.x + offer.width).toBeLessThan(hung.x)
  await expect.poll(() => server.marks).toHaveLength(1)

  // The button and the key concern the left page.
  await expect(page.getByRole('button', { name: 'Bookmark this page' })).toBeVisible()
  await page.keyboard.press('b')
  await expect(sign(page)).toHaveCount(2)
  await expect.poll(() => server.marks).toHaveLength(2)
  await page.keyboard.press('b')
  await expect(sign(page)).toHaveCount(1)
  expect((await box(sign(page))).x).toBeCloseTo(hung.x, 0)
})

test('opens the note of a bookmark at its ribbon, which has lines of writing', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  await page.keyboard.press('b')
  await page.getByRole('button', { name: 'Add a note' }).click()
  const note = page.getByRole('dialog')
  await note.getByRole('textbox', { name: 'Note' }).fill('For Ghita Nørby')
  await page.keyboard.press('Control+Enter')
  await expect(note).toHaveCount(0)
  await expect(sign(page).locator('path')).toHaveCount(2)

  await wake(page)
  await page.getByRole('button', { name: 'Edit the note of the left page' }).click()
  await expect(note.getByRole('textbox', { name: 'Note' })).toHaveValue('For Ghita Nørby')
  expect(server.marks).toHaveLength(1)
  await note.getByRole('button', { name: 'Remove the bookmark' }).click()
  await expect(sign(page)).toHaveCount(0)
  await expect.poll(() => server.marks).toEqual([])
})

for (const viewport of [PHONE, { width: 1440, height: 900 }]) {
  test(`keeps the long name of a chapter clear of the button that closes its note, at ${viewport.width} px`, async ({ page }) => {
    await page.setViewportSize(viewport)
    const text = lighthouse()
    const chapters = text.chapters.map(chapter => ({ ...chapter, title: `${chapter.title}, which turns out to be longer than anybody had said` }))
    await openBook(page, { text: { ...text, chapters }, place: { section: 2, character: 0 } })
    await page.keyboard.press('b')
    await page.getByRole('button', { name: 'Add a note' }).click()
    const note = page.getByRole('dialog')
    const close = await box(note.getByRole('button', { name: 'Close' }))
    const lines = await note.getByRole('heading').evaluate(heading => {
      const range = document.createRange()
      range.selectNodeContents(heading)

      return [...range.getClientRects()].map(({ right }) => right)
    })
    expect(lines.length).toBeGreaterThan(1)
    expect(Math.max(...lines)).toBeLessThanOrEqual(close.x)
  })
}

test('hangs the ribbon at the outer corner of a page that ends its chapter alone', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  await page.keyboard.press('ArrowRight')
  await page.keyboard.press('b')
  await expect(sign(page)).toHaveCount(1)
  expect((await box(sign(page))).x).toBeLessThan(100)
  await expect(page.locator('[data-ribbon]')).toHaveCount(0)
})

test('keeps a bookmark in sight that was set beside the open contents', async ({ page }) => {
  await page.setViewportSize({ width: 1150, height: 800 })
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  for (let turn = 0; turn < 2; turn++) await page.keyboard.press('ArrowRight')
  await page.keyboard.press('o')
  await expect(page.getByRole('complementary')).toBeVisible()
  // The pages have to be narrower before the key counts.
  await expect.poll(async () => (await box(pages(page))).width).toBeLessThan(880)
  await page.keyboard.press('b')
  await expect.poll(() => server.marks).toHaveLength(1)

  await page.keyboard.press('Escape')
  await expect(page.getByRole('complementary')).toHaveCount(0)
  await expect(sign(page)).toHaveCount(1)
  await page.keyboard.press('b')
  await expect.poll(() => server.marks).toEqual([])
})

test('highlights what the mouse selects, and opens its bar again at a press', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  await selectWords(page, PASSAGE)
  await page.getByRole('toolbar', { name: 'Selected words' }).getByRole('button', { name: 'Green highlight' }).click()
  await expect(page.getByRole('toolbar')).toHaveCount(0)
  await expect.poll(() => server.marks).toMatchObject([{ kind: 'highlight', color: 'green', text: WORDS }])

  const { x, y, width, height } = await wordsInSight(page, PASSAGE)
  await page.mouse.click(x + width / 2, y + height / 2)
  const bar = page.getByRole('toolbar', { name: 'Green highlight' })
  await expect(bar).toBeVisible()
  await page.mouse.click(x + width / 2, y + height * 8)
  await expect(bar).toHaveCount(0)

  await page.mouse.click(x + width / 2, y + height / 2)
  await bar.getByRole('button', { name: 'Remove the highlight' }).click()
  await expect.poll(() => server.marks).toEqual([])
  await page.getByRole('button', { name: 'Undo' }).click()
  await expect.poll(() => server.marks).toMatchObject([{ color: 'green', text: WORDS }])
})

test('selects the words again when the server refuses the highlight', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  server.refusing = true
  await selectWords(page, PASSAGE)
  await page.getByRole('button', { name: 'Blue highlight' }).click()

  await expect(page.getByText('The passage could not be highlighted. Try again.')).toBeVisible()
  await expect(page.getByRole('toolbar', { name: 'Selected words' })).toBeVisible()
})

test('highlights with the keyboard alone, and writes a note', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  await page.keyboard.press('Enter')
  await page.keyboard.press('Shift+ArrowRight')
  await page.keyboard.press('Shift+ArrowRight')
  await page.keyboard.press('Enter')
  const bar = page.getByRole('toolbar', { name: 'Selected words' })
  await expect(bar.getByRole('button', { name: 'Copy' })).toBeFocused()
  await bar.getByRole('button', { name: 'Note' }).press('Enter')
  const dialog = page.getByRole('dialog', { name: /^The Road North, 0/ })
  await expect(dialog.locator('blockquote')).toHaveText('The Road North')
  await dialog.getByRole('button', { name: 'Cancel' }).press('Enter')
  await expect(bar.getByRole('button', { name: 'Note' })).toBeFocused()
  await page.keyboard.press('Enter')
  await dialog.getByRole('textbox', { name: 'Note' }).fill('Read this to Ove')
  await dialog.getByRole('button', { name: 'Save' }).click()

  await expect.poll(() => server.marks).toMatchObject([{ color: 'yellow', text: 'The Road North', note: 'Read this to Ove' }])
})

test('takes a passage over the end of a page', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  const first = await wordsInSight(page, 'It was the first letter')
  await page.mouse.move(first.x + 3, first.y + first.height / 2)
  await page.mouse.down()
  await page.mouse.move(1100, 400, { steps: 8 })
  await page.mouse.up()

  await expect(page.getByRole('toolbar', { name: 'Selected words' })).toBeVisible()
})

test('lists the marks by chapter and share, and leads to them', async ({ page }) => {
  await openBook(page, {
    place: { section: 2, character: 0 },
    marks: [
      { publicId: 'one', kind: 'bookmark', section: 2, start: 0, end: null, text: null, color: null, note: 'From here on' },
      { publicId: 'three', kind: 'bookmark', section: 3, start: 0, end: null, text: null, color: null, note: null },
      { publicId: 'two', kind: 'highlight', section: 4, start: 0, end: 8, text: 'The Lamp', color: 'pink', note: null },
    ],
  })
  await page.keyboard.press('o')
  await page.getByRole('tab', { name: 'Bookmarks' }).click()
  const list = page.getByRole('list', { name: 'Bookmarks' })
  // A bookmark without a note has the words at its place, without the heading that names its chapter already.
  const plain = list.getByRole('button').filter({ hasText: 'The Harbour' })
  await expect(plain).toContainText(/\d+\s%She counted the poles beside it as she had done when she was a child, and lost count at…$/)
  await expect(list.getByRole('button', { name: /From here on/ })).toHaveAttribute('aria-current', 'page')
  await list.getByRole('button', { name: /^Pink highlight, The Lamp, \d+\s%, The Lamp$/ }).click()

  await wordsInSight(page, 'The Lamp')
  await wordsOutOfSight(page, 'The letter came on a Tuesday.')
})

test('shows a highlight from another device without a reload', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  await page.keyboard.press('o')
  await page.getByRole('tab', { name: 'Bookmarks' }).click()
  await expect(page.getByText(/^No bookmarks yet/)).toBeVisible()
  server.marks = [{ publicId: 'far', kind: 'bookmark', section: 3, start: 0, end: null, text: null, color: null, note: 'From the tablet' }]
  await page.evaluate(() => (window as unknown as { announceChange: () => void }).announceChange())

  await expect(page.getByText('From the tablet')).toBeVisible()
})

test('finds words, outlines them and leads to them', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  await press(page, page.getByRole('button', { name: 'Search this book' }))
  await page.getByRole('textbox', { name: 'Words in the book' }).fill('glassblower')
  await page.keyboard.press('Enter')
  await expect(page.getByRole('complementary').getByText('1 find', { exact: true })).toBeVisible()
  await page.getByRole('button', { name: /glassblower/ }).click()
  await wordsInSight(page, 'glassblower')
  await expect(reader(page).getByText('1 find on these pages')).toBeAttached()

  await wake(page)
  await page.getByRole('textbox', { name: 'Words in the book' }).fill('')
  await expect(reader(page).getByText('1 find on these pages')).toHaveCount(0)
})
