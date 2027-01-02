import { expect, test } from '@playwright/test'
import { box, leaveFixture, openBook, PHONE, reachFixture, share, wake, wordsInSight } from './book-page'
import { arabic, japanese, pictures } from './sample-book'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

async function pressWords(page: Parameters<typeof wordsInSight>[0], words: string) {
  const { x, y, width, height } = await wordsInSight(page, words)
  await page.mouse.click(x + width / 2, y + height / 2)
}

test('shows a note beside its number and leads to its place', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  const number = await wordsInSight(page, '1')
  await pressWords(page, '1')
  const note = page.getByRole('group', { name: 'Note 1' })
  await expect(note).toContainText('The post came on Tuesdays only. Ove Sprogøe carried it.')
  await expect(note).toBeFocused()
  const { y, width, height } = await box(note)
  expect(width).toBeLessThanOrEqual(360)
  const away = Math.max(number.y - (y + height), y - (number.y + number.height))
  expect(away).toBeGreaterThan(0)
  expect(away).toBeLessThan(24)
  await page.keyboard.press('Escape')
  await expect(note).toHaveCount(0)

  await pressWords(page, '1')
  await note.getByRole('button', { name: 'Go to the note' }).click()
  await wordsInSight(page, 'only. Ove Sprogøe carried it.')
  await expect(page.getByRole('button', { name: /^Back to The Road North/ })).toBeAttached()
})

test('shows a note from below on a phone', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await openBook(page, { place: { section: 2, character: 0 } })
  await pressWords(page, '1')
  const sheet = page.getByRole('dialog', { name: 'Note 1' })
  await expect(sheet).toContainText('Ove Sprogøe carried it.')
  // The sentence that it explains stays as it was.
  await expect(page.locator('[data-slot="sheet-overlay"]')).toHaveCount(0)
  await wordsInSight(page, 'The letter came on a Tuesday.')
  await expect.poll(async () => {
    const { y, height } = await box(sheet)

    return Math.round(y + height)
  }).toBe(PHONE.height)
})

test('jumps along a link, with a way back', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  await pressWords(page, 'the lamp')
  await wordsInSight(page, 'The Lamp')
  await page.keyboard.press('Backspace')

  await wordsInSight(page, 'The letter came on a Tuesday.')
})

test('asks before a link leads out of the book', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  await pressWords(page, 'a museum on the coast')
  const dialog = page.getByRole('dialog', { name: 'Open books.baander.app in the browser?' })
  await expect(dialog).toContainText('https://books.baander.app/fyr?side=2')
  await dialog.getByRole('button', { name: 'Cancel' }).click()

  await expect(dialog).toHaveCount(0)
  expect(page.context().pages()).toHaveLength(1)
})

test('turns to the left in a book that is read from right to left', async ({ page }) => {
  await openBook(page, { text: arabic() })
  const first = await share(page).textContent()
  await page.keyboard.press('ArrowLeft')
  await expect(share(page)).not.toHaveText(first!)
  await page.keyboard.press('ArrowRight')
  await expect(share(page)).toHaveText(first!)
  const next = await box(page.getByRole('button', { name: 'Next page' }))
  const previous = await box(page.getByRole('button', { name: 'Previous page' }))

  expect(next.x).toBeLessThan(previous.x)
})

test('shows one page of vertical text in a wide window', async ({ page }) => {
  await openBook(page, { text: japanese() })
  await page.keyboard.press('b')

  await expect(page.locator('[data-sign]')).toHaveCount(1)
  expect((await box(page.locator('[data-sign]'))).x).toBeGreaterThan(700)
})

test('shows the pages of a picture book whole, side by side, with nothing to choose about its text', async ({ page }) => {
  await openBook(page, { text: pictures() })
  await wordsInSight(page, 'Der var engang')
  await wordsInSight(page, 'Hun gik med bare')
  await wake(page)
  await page.getByRole('button', { name: 'View', exact: true }).click()

  await expect(page.getByRole('radio', { name: 'Inverted' })).toBeVisible()
  await expect(page.getByRole('radiogroup', { name: 'Typeface' })).toHaveCount(0)
})
