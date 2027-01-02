import { expect, test, type Page } from '@playwright/test'
import { leaveFixture, openBook, PHONE, press, reachFixture, reader, wordsInSight } from './book-page'
import { japanese } from './sample-book'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const panel = (page: Page) => page.getByRole('dialog', { name: 'View' })
const openView = async (page: Page) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  await press(page, page.getByRole('button', { name: 'View', exact: true }))
  await expect(panel(page)).toBeVisible()
}

for (const viewport of [{ width: 1440, height: 900 }, { width: 1366, height: 650 }]) {
  test(`shows every choice at once in a window of ${viewport.width} x ${viewport.height}`, async ({ page }) => {
    await page.setViewportSize(viewport)
    await openView(page)
    for (const name of ['Scroll', 'Narrow', 'Wider', 'Inverted']) await expect(page.getByRole('radio', { name })).toBeInViewport({ ratio: 1 })
    await expect(page.getByRole('switch', { name: 'Simple text' })).toBeInViewport({ ratio: 1 })
    expect(await panel(page).evaluate(element => element.scrollHeight - element.clientHeight)).toBe(0)
  })
}

test('changes the pages beside it, and returns the focus to its button', async ({ page }) => {
  await openView(page)
  await panel(page).getByRole('button', { name: 'Larger' }).click()
  await expect(panel(page).getByText(/^Text size, 110\s%$/)).toBeVisible()
  await page.getByRole('radio', { name: 'Warm' }).click()
  await expect(reader(page)).toHaveAttribute('data-paper', 'warm')
  await page.keyboard.press('Escape')
  await expect(panel(page)).toHaveCount(0)

  const view = page.getByRole('button', { name: 'View', exact: true })
  await view.focus()
  await page.keyboard.press('Enter')
  await expect(page.getByRole('radio', { name: 'Two where they fit' })).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(view).toBeFocused()
})

/** The families that the browser has drawn text of the open section with. */
const facesUsed = (page: Page) => page.evaluate(() => {
  const frame = [...document.querySelectorAll('iframe')].find(one => getComputedStyle(one).visibility !== 'hidden')
  const loaded = [...frame?.contentDocument?.fonts ?? []].filter(({ status }) => status === 'loaded')

  return [...new Set(loaded.map(({ family }) => family.replaceAll(/["']/g, '')))]
})

test('sets simple text in the chosen face, and loads its files only then', async ({ page }) => {
  const files: string[] = []
  page.on('request', request => {
    const name = /(literata|atkinson)[^/?]*\.woff2/.exec(request.url())?.[0]
    if (name) files.push(name)
  })
  await openView(page)
  await panel(page).getByRole('switch', { name: 'Simple text' }).click()
  await expect.poll(() => facesUsed(page)).toContain('Geist Variable')
  /** The width of the first words of their paragraph, which no face breaks into two lines. WebKit has a box for each word. */
  const size = async () => {
    const [first, last] = [await wordsInSight(page, 'The letter'), await wordsInSight(page, 'on a Tuesday')]

    return last.x - first.x
  }
  const narrow = await size()
  expect(files).toEqual([])

  await panel(page).getByRole('radio', { name: 'Serif', exact: true }).click()
  await expect.poll(() => facesUsed(page)).toContain('Literata Variable')
  expect(files.length).toBeGreaterThan(0)
  expect(files.filter(name => !name.startsWith('literata'))).toEqual([])
  await wordsInSight(page, 'The letter came on a Tuesday.')

  await panel(page).getByRole('radio', { name: 'Easy to read' }).click()
  await expect.poll(() => facesUsed(page)).toContain('Atkinson Hyperlegible Next Variable')
  expect(files.some(name => name.startsWith('atkinson'))).toBe(true)
  await expect.poll(size).toBeGreaterThan(narrow * 1.1)
  await wordsInSight(page, 'The letter came on a Tuesday.')

  await page.reload()
  await expect.poll(() => facesUsed(page)).toContain('Atkinson Hyperlegible Next Variable')
})

test('sets a Japanese book in the fonts of its language, whatever the face', async ({ page }) => {
  await openBook(page, { text: japanese() })
  await press(page, page.getByRole('button', { name: 'View', exact: true }))
  await panel(page).getByRole('switch', { name: 'Simple text' }).click()
  for (const [name, family] of [['Serif', 'Literata Variable'], ['Easy to read', 'Atkinson Hyperlegible Next Variable']]) {
    await panel(page).getByRole('radio', { name, exact: true }).click()
    const style = () => page.evaluate(() => {
      const frame = [...document.querySelectorAll('iframe')].find(one => getComputedStyle(one).visibility !== 'hidden')!
      const { fontFamily, letterSpacing } = frame.contentWindow!.getComputedStyle(frame.contentDocument!.querySelector('p')!)

      return { families: fontFamily.replaceAll('"', '').split(', '), letterSpacing }
    })
    await expect.poll(async () => (await style()).families[0]).toBe(family)
    const { families, letterSpacing } = await style()
    const [japaneseAt, chineseAt] = [families.indexOf('Noto Sans JP Variable'), families.indexOf('Noto Sans SC Variable')]
    expect(japaneseAt).toBeGreaterThan(0)
    expect(japaneseAt).toBeLessThan(chineseAt)
    expect(letterSpacing).toBe('normal')
  }
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('reaches every choice on a phone', async ({ page }) => {
    await openView(page)
    const simple = page.getByRole('switch', { name: 'Simple text' })
    await simple.scrollIntoViewIfNeeded()
    await simple.click()
    await expect(simple).toBeChecked()
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(PHONE.width)
  })
})
