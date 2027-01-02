import { expect, test, type Locator, type Page } from '@playwright/test'
import { box, leaveFixture, openIssue, PHONE, reachFixture, reader, wake } from './reader-page'
import { serveSampleTitles, TITLE_PATH } from './sample-titles'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

const button = (page: Page, name: string | RegExp) => page.getByRole('button', { name, exact: typeof name === 'string' })

/** How high the strip is that takes the presses of a control, through its middle. */
function pressHeight(control: Locator): Promise<number> {
  return control.evaluate(element => {
    element.scrollIntoView({ block: 'center' })
    const { left, top, width, height } = element.getBoundingClientRect()
    const whole = element.closest('[data-slot="slider"]') ?? element
    const reaches = (y: number) => whole.contains(document.elementFromPoint(left + width / 2, y))
    const middle = top + height / 2
    let [upper, lower] = [0, 0]
    while (reaches(middle - upper - 1)) upper++
    while (reaches(middle + lower + 1)) lower++

    return upper + lower + 1
  })
}

async function expectRoomForAFinger(controls: Record<string, Locator>) {
  for (const [name, control] of Object.entries(controls)) {
    await expect(control, name).toBeVisible()
    await expect.poll(() => pressHeight(control), name).toBeGreaterThanOrEqual(43)
  }
}

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('has 44 px for a finger on the page of a title', async ({ page }) => {
    await serveSampleTitles(page)
    await page.goto(TITLE_PATH)
    await expect(page.getByRole('article').first()).toBeVisible()
    await expectRoomForAFinger({
      'the way back': page.getByRole('link', { name: 'All titles' }),
      'the favorite': button(page, 'Favorite'),
      'the order': button(page, 'Newest first'),
      'the filter': button(page, 'Unread'),
      'the mark': button(page, 'Mark all as read'),
      'the name of an issue': page.getByRole('link', { name: 'January 7, 2027' }),
    })
    await button(page, 'Mark all as read').click()
    const question = page.getByRole('dialog')
    await expectRoomForAFinger({
      'the answer': question.getByRole('button', { name: 'Mark as read' }),
      'the other answer': question.getByRole('button', { name: 'Cancel' }),
      'the button that closes': question.getByRole('button', { name: 'Close' }),
    })
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(PHONE.width)
  })

  test('has 44 px for a finger on the home of Reading, and the names keep their places', async ({ page }) => {
    await serveSampleTitles(page)
    await page.goto('/reading')
    const card = page.getByRole('article', { name: 'Harbour Notes' })
    await expectRoomForAFinger({
      'the field': page.getByRole('textbox'),
      'the search': button(page, 'Search'),
      'all titles': page.getByRole('link', { name: 'All titles' }),
      'the name of a title': card.getByRole('link', { name: 'Harbour Notes' }),
    })
    const [cover, name] = [
      await box(card.getByRole('button')),
      await card.getByText('Harbour Notes').evaluate(element => {
        const range = document.createRange()
        range.selectNodeContents(element)

        return range.getBoundingClientRect().top
      }),
    ]
    expect(name - cover.y - cover.height).toBeLessThan(14)
  })

  test('has 44 px for a finger in the search, at the slider and in the dialog of a note', async ({ page }) => {
    await openIssue(page, { readPage: 4, marks: [{ page: 4, note: null }] })
    await wake(page)
    await expectRoomForAFinger({ 'the slider': reader(page).getByRole('slider') })
    await page.getByRole('button', { name: 'Search this issue' }).click()
    const panel = page.getByRole('complementary')
    const [field, search] = [panel.getByRole('textbox'), panel.getByRole('button', { name: 'Search', exact: true })]
    await expectRoomForAFinger({ 'the field': field, 'the button': search })
    const middles = await Promise.all([field, search].map(async control => {
      const { y, height } = await box(control)

      return y + height / 2
    }))
    expect(middles[0]).toBeCloseTo(middles[1], 0)

    await panel.getByRole('tab', { name: 'Bookmarks' }).click()
    await panel.getByRole('button', { name: /^Actions for/ }).click()
    await page.getByRole('menuitem', { name: 'Add a note' }).click()
    const note = page.getByRole('dialog', { name: 'Page 4' })
    await expectRoomForAFinger({
      Save: note.getByRole('button', { name: 'Save' }),
      Cancel: note.getByRole('button', { name: 'Cancel' }),
      Close: note.getByRole('button', { name: 'Close' }),
    })
  })

  test('has 44 px for a finger at the way back, the end of a text and the button of a notice', async ({ page }) => {
    await openIssue(page, { readPage: 4, marks: [{ page: 4, note: null }] })
    await button(page, 'Remove the bookmark of page 4').tap()
    await expectRoomForAFinger({ Undo: button(page, 'Undo') })
    await button(page, 'Undo').tap()
    await page.getByRole('textbox', { name: 'Page number' }).fill('9')
    await page.keyboard.press('Enter')
    await wake(page)
    await expectRoomForAFinger({ 'the way back': button(page, 'Back to page 4') })

    await button(page, 'View').tap()
    await page.getByRole('switch', { name: 'Read as text' }).tap()
    await page.touchscreen.tap(195, 120)
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expectRoomForAFinger({ 'the page before': button(page, 'Previous page'), 'the next page': button(page, 'Next page') })
  })
})

test('has an edge around the ring of what lies on the page, which shows on any paper', async ({ page }) => {
  // In narrow pages the way back stands on the page and not in the bar.
  await page.setViewportSize(PHONE)
  await openIssue(page, { readPage: 12 })
  await page.keyboard.press('Home')
  for (const name of [/^Previous issue/, /^Back to page/]) {
    const control = button(page, name)
    await wake(page)
    await control.focus()
    await page.keyboard.press('Shift+Tab')
    await page.keyboard.press('Tab')
    await expect(control).toBeFocused()
    await expect(control).toHaveCSS('box-shadow', /0px 0px 0px 6px$/)
  }
})

test.describe('by touch in a low window', () => {
  const viewport = { width: 844, height: 390 }
  test.use({ hasTouch: true, viewport })

  test('has bars of 44 px, each of which a finger still hits', async ({ page }) => {
    await openIssue(page, { readPage: 4 })
    await wake(page)
    const back = button(page, 'Back')
    const [upper, lower] = [
      await box(back.locator('xpath=..')),
      await box(page.getByRole('textbox', { name: 'Page number' }).locator('xpath=ancestor::form/..')),
    ]
    // With the line at the edge of each.
    expect([upper.height, lower.height]).toEqual([45, 45])
    for (const name of ['Back', 'Search this issue', 'View']) expect(await pressHeight(button(page, name))).toBeGreaterThanOrEqual(44)
    expect(lower.y + lower.height).toBe(viewport.height)
    await expectRoomForAFinger({
      'the way out': back,
      'the panel View': button(page, 'View'),
      'the slider': reader(page).getByRole('slider'),
    })

    // The edge of the page field stands free of the bar, and a tap between the two still counts.
    const field = page.getByRole('textbox', { name: 'Page number' })
    const { x, y, height } = await box(field)
    expect(y - lower.y).toBeGreaterThanOrEqual(4)
    expect(lower.y + lower.height - y - height).toBeGreaterThanOrEqual(4)
    await page.touchscreen.tap(x + 20, viewport.height - 2)
    await expect(field).toBeFocused()
  })
})

test('has the cover of a card as far from its left edge as from its right one, selected or not', async ({ page }) => {
  await serveSampleTitles(page)
  await page.goto(TITLE_PATH)
  const card = page.getByRole('article', { name: 'January 7, 2027' })
  const cover = card.getByRole('button')
  for (const isSelected of [false, true]) {
    if (isSelected) await cover.click()
    await expect(card).toHaveAttribute('data-selected', String(isSelected))
    const [outer, inner] = [await box(card), await box(cover)]
    expect(inner.x - outer.x).toBeCloseTo(outer.x + outer.width - inner.x - inner.width, 1)
  }
})

test('tells the filled part of a slider by its thickness, in the reader and in the player', async ({ page }) => {
  const parts = (slider: Locator) => slider.evaluate(thumb => {
    const root = thumb.closest('[data-slot="slider"]')!
    const [line, filled] = ['track', 'range'].map(part => root.querySelector(`[data-slot="slider-${part}"]`)!.getBoundingClientRect())
    const middle = ({ top, height }: DOMRect) => top + height / 2

    return { empty: line.height, filled: filled.height, apart: middle(filled) - middle(line) }
  })
  const expected = { empty: 2, filled: 4, apart: 0 }
  await openIssue(page, { readPage: 6 })
  await wake(page)
  expect(await parts(reader(page).getByRole('slider'))).toEqual(expected)

  await page.goto('/')
  const player = page.getByRole('region', { name: 'Playback' })
  for (const name of ['Seek', 'Volume']) expect(await parts(player.getByRole('slider', { name }))).toEqual(expected)
})
