import { expect, test, type Page } from '@playwright/test'
import { announced, box, leaveFixture, openIssue, PHONE, picture, reachFixture, reader, wake } from './reader-page'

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
  await page.getByRole('radio', { name: 'One page' }).click()
  await expect(page.getByRole('switch', { name: 'Shift pairs' })).toHaveCount(0)

  const { x, width } = await box(page.locator('section[data-paper]'))
  await page.mouse.click(x + width * 0.3, 450)
  await expect(panel(page)).toHaveCount(0)
  await expect(announced(page)).toHaveText('Page 4 of 12')
  await expect(reader(page)).not.toHaveAttribute('data-rested')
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

test('has words in the upper bar of a wide reader, and icons that name their keys in a narrower one', async ({ page }) => {
  await page.setViewportSize({ width: 1216, height: 800 })
  await openIssue(page)
  await wake(page)
  for (const word of ['Search', 'Pages', 'View', 'Download', 'Full screen']) await expect(page.getByText(word, { exact: true })).toBeVisible()

  await page.setViewportSize({ width: 820, height: 800 })
  await expect(page.getByText('Pages', { exact: true })).toHaveCount(0)
  await wake(page)
  await button(page, 'Pages and bookmarks').hover()
  await expect(page.getByRole('tooltip', { name: 'Pages and bookmarks (O)' })).toBeAttached()
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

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
    for (const name of ['Download the file', 'Full screen']) await expect(panel(page).getByRole('button', { name })).toBeInViewport({ ratio: 1 })
    // A switch is pressed anywhere in its line.
    for (const choice of await panel(page).locator('button:not([role="switch"]), label').all()) expect((await box(choice)).height).toBeGreaterThanOrEqual(44)
  })
})
