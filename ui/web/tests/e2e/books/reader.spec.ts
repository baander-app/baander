import { expect, test, type Page } from '@playwright/test'
import {
  box,
  coveredWords,
  doubleTap,
  lastLineInSight,
  leaveFixture,
  openBook,
  pages,
  PHONE,
  press,
  pressTurn,
  reachFixture,
  reader,
  share,
  slider,
  wake,
  withNavigation,
  wordsInSight,
  wordsOutOfSight,
} from './book-page'
import { lighthouse, pictures } from './sample-book'
import { READER_PATH, serveSampleBooks } from './sample-library'

const HEADING = 'The Road North'

test.beforeEach(reachFixture)
test.afterEach(leaveFixture)

test('turns by key and by button, and reports where the member reads', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  await wordsInSight(page, HEADING)
  await page.keyboard.press('ArrowRight')
  await wordsOutOfSight(page, HEADING)
  await expect.poll(() => server.reports).toHaveLength(1)
  const [{ section, character, end }] = server.reports
  expect(section).toBe(2)
  expect(character).toBeGreaterThan(0)
  expect(end.section).toBe(2)
  expect(end.character).toBeGreaterThan(character)

  await pressTurn(page, 'Previous page')
  await wordsInSight(page, HEADING)
  await expect.poll(() => server.reports.at(-1)?.character).toBe(0)
})

test('has a ring around the pages once the Tab key led to them, and none as it opens', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  const ring = () => reader(page).evaluate(element => getComputedStyle(element.firstElementChild!, '::after').boxShadow)
  await expect(pages(page)).toBeFocused()
  expect(await ring()).toBe('none')
  await page.keyboard.press('Tab')
  await page.keyboard.press('Shift+Tab')
  await expect(pages(page)).toBeFocused()
  await expect.poll(ring).toContain('inset')
  await page.keyboard.press('ArrowRight')
  await expect(pages(page)).toBeFocused()
})

test('opens where the member stopped, also after a reload', async ({ page }) => {
  const server = await openBook(page)
  await page.keyboard.press('PageDown')
  await page.keyboard.press('PageDown')
  await expect.poll(() => server.reports.length).toBeGreaterThan(0)
  const read = await share(page).textContent()
  await page.reload()

  await expect(share(page)).toHaveText(read!)
})

test('counts as read on its last page, and not after a look there', async ({ page }) => {
  const server = await openBook(page, { place: { section: 4, character: 0 } })
  await page.keyboard.press('End')
  await expect(share(page)).toHaveText(/100/)
  await page.waitForTimeout(1300)
  expect(server.reports).toEqual([])

  await page.keyboard.press('ArrowLeft')
  await page.keyboard.press('ArrowRight')
  await expect.poll(() => server.reports.at(-1)?.end.section).toBe(4)
  await page.goto('/reading/books')
  await expect(page.getByRole('article', { name: /Fyrmesteren/ }).first()).toContainText('Read')
})

test('leads to a chapter from the contents, and back again', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  await page.keyboard.press('o')
  const chapter = page.getByRole('button', { name: /^The Road North/ })
  await expect(chapter).toBeFocused()
  await expect(chapter).toHaveAttribute('aria-current', 'location')
  await expect(page.getByText('Part one')).toBeVisible()
  // The pages beside the contents are narrower and hold less.
  const shown = await share(page).textContent()
  await page.getByRole('button', { name: /^The Lamp/ }).click()
  await wordsInSight(page, 'The Lamp')

  // The way back names the place as the lower bar did.
  await expect(page.getByRole('button', { name: `Back to The Road North, ${shown}`, exact: true })).toBeAttached()
  await page.keyboard.press('Backspace')
  await wordsInSight(page, 'The letter came on a Tuesday.')
  await expect(page.getByRole('button', { name: /^Back to/ })).toHaveCount(0)
})

test('marks a chosen chapter that begins on the right-hand page, until the next turn', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 800 })
  const text = lighthouse()
  const chapters = [...text.chapters.slice(0, 3), { title: 'The Museum', depth: 1, place: { section: 3, character: 2300 } }, ...text.chapters.slice(3)]
  await openBook(page, { text: { ...text, chapters }, place: { section: 2, character: 0 } })
  await page.keyboard.press('o')
  const museum = page.getByRole('button', { name: /^The Museum/ })
  await museum.click()
  await expect(museum).toHaveAttribute('aria-current', 'location')
  await expect(slider(page)).toHaveAttribute('aria-valuetext', /^The Museum, /)
  // Its first page has the chapter before it.
  expect((await wordsInSight(page, 'The Harbour')).x).toBeLessThan(500)

  await page.keyboard.press('ArrowRight')
  await page.keyboard.press('ArrowLeft')
  await wordsInSight(page, 'The Harbour')
  await expect(slider(page)).toHaveAttribute('aria-valuetext', /^The Harbour, /)
  await expect(page.getByRole('button', { name: /^The Harbour/ })).toHaveAttribute('aria-current', 'location')
})

test('gives the names in the lower bar their room before the slider, beside the panel', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 })
  await withNavigation(page)
  const { back } = await jumpFromLongChapter(page)
  await expect(back).toBeVisible()
  const track = await box(slider(page).locator('xpath=ancestor::*[@data-slot="slider"]'))
  const names = await box(back.locator('xpath=..'))
  expect(track.width).toBeGreaterThan(150)
  expect(track.width).toBeLessThan(190)
  expect(names.width).toBeGreaterThan(track.width)
  // A cut name takes its comma along, which would stand apart from it.
  await expect(back.locator(':scope > :last-child')).toHaveText(/^\s?\d+\s%$/)
  await expect(back).toHaveAccessibleName(/said, \d+\s%$/)
})

test('keeps the first words in sight when the text gets larger, and the choice after a reload', async ({ page }) => {
  await openBook(page, { place: { section: 3, character: 2500 } })
  const words = await page.evaluate(() => {
    const frame = [...document.querySelectorAll('iframe')].find(one => getComputedStyle(one).visibility !== 'hidden')!
    const text = frame.contentDocument!.body

    return getComputedStyle(text).fontSize
  })
  const before = await share(page).textContent()
  await page.keyboard.press('+')
  await page.keyboard.press('+')
  await expect.poll(() => share(page).textContent()).not.toBe(before)
  const size = () => page.evaluate(() => {
    const frame = [...document.querySelectorAll('iframe')].find(one => getComputedStyle(one).visibility !== 'hidden')

    return frame?.contentDocument?.body ? getComputedStyle(frame.contentDocument.body).fontSize : null
  })
  await expect.poll(size).not.toBe(words)
  const larger = await size()
  await expect(slider(page)).toHaveAttribute('aria-valuetext', /^The Harbour/)

  await page.reload()
  await expect.poll(size).toBe(larger)
})

test('goes on with the keys of the book after the help has closed', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  const before = await share(page).textContent()
  await page.keyboard.press('Shift+?')
  const help = page.getByRole('dialog', { name: 'Keyboard shortcuts' })
  await expect(help.getByRole('heading', { level: 3 }).first()).toHaveText('Reading')
  await help.getByRole('button', { name: 'Close' }).click()
  await expect(help).toHaveCount(0)
  await expect(pages(page)).toBeFocused()

  await page.keyboard.press('ArrowRight')
  await expect.poll(() => share(page).textContent()).not.toBe(before)
})

test('scrolls through the text, and goes on into the next chapter', async ({ page }) => {
  const server = await openBook(page, { place: { section: 2, character: 0 } })
  await press(page, page.getByRole('button', { name: 'View', exact: true }))
  await page.getByRole('radio', { name: 'Scroll' }).click()
  await page.keyboard.press('Escape')
  for (let step = 0; step < 12 && !(await share(page).textContent())!.includes('100'); step++) {
    await page.keyboard.press('PageDown')
    await page.waitForTimeout(160)
  }

  await expect(slider(page)).toHaveAttribute('aria-valuetext', /^The (?:Harbour|Lamp)/)
  await expect.poll(() => server.reports.at(-1)?.section ?? 0).toBeGreaterThan(2)
})

test('names chapter and share while the slider is dragged, and goes there when it is let go', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  await wake(page)
  const thumb = slider(page)
  const track = (await thumb.locator('xpath=../..').boundingBox())!
  const grip = (await thumb.boundingBox())!
  await page.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2)
  await page.mouse.down()
  await page.mouse.move(track.x + track.width * 0.8, grip.y + grip.height / 2, { steps: 6 })
  await expect(thumb).toHaveAttribute('aria-valuetext', /^The Lamp, (?:79|80)\s%$/)
  await wordsInSight(page, 'The letter came on a Tuesday.')
  await page.mouse.up()

  await wordsOutOfSight(page, 'The letter came on a Tuesday.')
  await expect(thumb).toHaveAttribute('aria-valuetext', /^The Lamp/)
})

test('goes through the whole book with the keys of the slider', async ({ page }) => {
  await openBook(page, { place: { section: 4, character: 0 } })
  await slider(page).focus()
  let before = ''
  for (let step = 0; step < 3; step++) {
    const now = (await share(page).textContent())!
    expect(now).not.toBe(before)
    before = now
    await page.keyboard.press('ArrowRight')
    if (now.startsWith('100')) break
    await expect(share(page)).not.toHaveText(now)
  }
})

test('has the bars out of the way while a member reads, and leaves the book with Escape', async ({ page }) => {
  await serveSampleBooks(page)
  await page.goto('/')
  await page.getByRole('link', { name: 'Open the book' }).click()
  await expect(reader(page)).toHaveAttribute('data-rested', 'true', { timeout: 6000 })
  await wake(page)
  await expect(reader(page)).not.toHaveAttribute('data-rested')

  await page.keyboard.press('Escape')
  await expect(page.getByRole('link', { name: 'Open the book' })).toBeVisible()
})

test('pauses the music with its own button, and keeps the player bar away', async ({ page }) => {
  await openBook(page)
  await expect(page.getByRole('region', { name: 'Playback' })).toHaveCount(0)
  await press(page, page.getByRole('button', { name: 'Pause Low Tide' }))

  await expect(page.getByText('Music is paused')).toBeAttached()
})

test('waits with cover and title until the server has prepared the book', async ({ page }) => {
  const server = await serveSampleBooks(page, { preparing: 1 })
  await page.goto(READER_PATH)
  await expect(page.getByText('Opening the book…')).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Fyrmesteren' })).toBeVisible()

  await expect(share(page)).toBeAttached()
  expect(server.filesAsked).toBeGreaterThan(1)
})

for (const [answer, failsEmpty] of [['a reason', false], ['nothing', true]] as const) {
  test(`asks for the address again when ${answer} comes in the place of the text, and offers another try`, async ({ page }) => {
    const server = await openBook(page, { place: { section: 2, character: 0 } })
    const asked = server.filesAsked
    server.failsEmpty = failsEmpty
    server.failing.add('4.xhtml')
    await page.keyboard.press('End')
    await expect(page.getByRole('alert')).toContainText('This part of the book could not be loaded.')
    expect(server.filesAsked).toBeGreaterThan(asked)

    const retry = page.getByRole('button', { name: 'Retry' })
    await retry.focus()
    // The ring has an edge that tells it from the blank sheet below.
    await expect.poll(() => retry.evaluate(button => getComputedStyle(button).boxShadow)).toMatch(/ 6px$/)
    server.failing.clear()
    await retry.click()
    await wordsInSight(page, 'Nobody but the glassblower')
    await expect(page.getByRole('alert')).toHaveCount(0)
  })
}

test('has one page on a phone, and every control inside of the window', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await openBook(page, { place: { section: 2, character: 0 } })
  await wake(page)
  for (const button of await reader(page).getByRole('button').all()) {
    const { x, width } = (await button.boundingBox())!
    expect(x).toBeGreaterThanOrEqual(0)
    expect(x + width).toBeLessThanOrEqual(PHONE.width)
  }
  const minutes = (await reader(page).getByText(/left in this chapter/).boundingBox())!
  expect(minutes.x + minutes.width).toBeLessThanOrEqual(PHONE.width)
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(PHONE.width)
})

for (const { name, viewport, hasTouch } of [
  { name: 'on a small phone', viewport: { width: 360, height: 667 }, hasTouch: true },
  { name: 'in a window of two pages', viewport: { width: 1160, height: 800 }, hasTouch: false },
]) {
  test.describe(name, () => {
    test.use({ viewport, hasTouch })

    test('keeps the bars and the turn buttons clear of the words', async ({ page }) => {
      // Words that slide past a button are not covered by it.
      await page.emulateMedia({ reducedMotion: 'reduce' })
      await openBook(page, { place: { section: 2, character: 0 } })
      await page.keyboard.press('PageDown')
      await wordsOutOfSight(page, HEADING)
      await wake(page)
      await expect(reader(page)).not.toHaveAttribute('data-rested')

      expect(await coveredWords(page)).toEqual([])
    })
  })
}

for (const { name, viewport, margins } of [
  { name: 'in the low window of a telephone on its side', viewport: { width: 844, height: 390 }, margins: 'Normal' },
  { name: 'in a wide window with narrow margins', viewport: { width: 1440, height: 900 }, margins: 'Narrow' },
]) {
  test(`ends the page above the lower bar ${name}`, async ({ page }) => {
    await page.setViewportSize(viewport)
    await page.emulateMedia({ reducedMotion: 'reduce' })
    await openBook(page, { place: { section: 3, character: 0 } })
    await press(page, page.getByRole('button', { name: 'View', exact: true }))
    const choice = page.getByRole('radio', { name: margins })
    await choice.scrollIntoViewIfNeeded()
    await choice.click()
    await page.keyboard.press('Escape')
    await expect(choice).toHaveCount(0)
    await expect(pages(page)).toBeFocused()
    await page.keyboard.press('PageDown')
    await wordsOutOfSight(page, 'The Harbour')
    await wake(page)
    const bar = await slider(page).evaluate(control => {
      let holder = control.parentElement!
      while (getComputedStyle(holder).position !== 'absolute' || getComputedStyle(holder).bottom !== '0px') holder = holder.parentElement!

      return holder.getBoundingClientRect().top
    })
    const last = await lastLineInSight(page)
    expect(last).toBeLessThanOrEqual(bar)
    // The page is no shorter than it has to be: another line would not fit.
    expect(bar - last).toBeLessThan(60)
  })
}

/** The way back from the last chapter to the second section, whose chapter has a long name. */
async function jumpFromLongChapter(page: Page) {
  const text = lighthouse()
  const chapters = text.chapters.map(chapter => (
    chapter.title === HEADING ? { ...chapter, title: 'In which the road north turns out to be longer than anybody in the harbour had said' } : chapter
  ))
  await openBook(page, { text: { ...text, chapters }, place: { section: 2, character: 0 } })
  const before = await share(page).textContent()
  await page.keyboard.press('o')
  await page.getByRole('button', { name: /^The Lamp/ }).click()
  await wordsInSight(page, 'The Lamp')
  const back = page.getByRole('button', { name: /^Back to In which the road north/ })
  await expect(back).toBeAttached()

  return { back, before }
}

for (const { name, viewport, hasTouch } of [
  { name: 'on a phone', viewport: PHONE, hasTouch: true },
  { name: 'in a wide window', viewport: { width: 1440, height: 900 }, hasTouch: false },
]) {
  test.describe(`the way back ${name}`, () => {
    test.use({ viewport, hasTouch })

    test('covers no words, keeps its share whole, and goes after five turns', async ({ page }) => {
      await page.emulateMedia({ reducedMotion: 'reduce' })
      const { back } = await jumpFromLongChapter(page)
      // On a phone the contents have gone with the choice.
      if (!hasTouch) {
        await page.keyboard.press('Escape')
        await wake(page)
      }
      await expect(reader(page)).not.toHaveAttribute('data-rested')
      expect(await coveredWords(page)).toEqual([])

      const bar = await box(back)
      const end = await box(back.locator(':scope > :last-child'))
      expect(end.x + end.width).toBeLessThanOrEqual(bar.x + bar.width)
      expect(bar.x + bar.width).toBeLessThan(viewport.width)
      const isCut = await back.getByText(/^Back to In which/).evaluate(words => words.scrollWidth > words.clientWidth)
      expect(isCut).toBe(true)

      for (let turn = 0; turn < 4; turn++) await page.keyboard.press(turn % 2 === 0 ? 'ArrowRight' : 'ArrowLeft')
      await expect(back).toBeAttached()
      await page.keyboard.press('ArrowRight')
      await expect(back).toHaveCount(0)
    })
  })
}

test('leads from find to find without the list, and back to where the search began', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  const before = await share(page).textContent()
  await page.keyboard.press('Control+f')
  const field = page.getByRole('textbox', { name: 'Words in the book' })
  await expect(field).toBeFocused()
  await field.fill('harbour')
  await page.keyboard.press('Enter')
  const strip = page.getByRole('group', { name: 'Finds' })
  await expect(strip.getByRole('status')).toHaveText(/^\d+ finds$/)
  await page.keyboard.press('Enter')
  await expect(strip.getByRole('status')).toHaveText(/^1 of \d+$/)
  await expect(page.locator('[data-chosen-find]').first()).toBeAttached()
  for (let step = 0; step < 3; step++) await page.keyboard.press('F3')
  await expect(strip.getByRole('status')).toHaveText(/^4 of \d+$/)
  // The first finds are on the pages where the search began, which leave no way back.
  const back = page.getByRole('button', { name: /^Back to/ })
  await expect(async () => {
    await page.keyboard.press('F3')
    await expect(back).toBeAttached({ timeout: 300 })
  }).toPass()

  await page.keyboard.press('Escape')
  await expect(page.getByRole('complementary')).toHaveCount(0)
  await expect(strip).toBeAttached()
  await page.keyboard.press('Escape')
  await expect(strip).toHaveCount(0)
  await expect(page.locator('[data-find], [data-chosen-find]')).toHaveCount(0)
  await expect(reader(page)).toBeVisible()
  await expect(back).toBeAttached()
  await page.keyboard.press('Backspace')
  await expect(share(page)).toHaveText(before!)
  await expect(back).toHaveCount(0)
})

test.describe('by touch', () => {
  test.use({ hasTouch: true, viewport: PHONE })

  test('covers the application, and has the contents above all that belongs to the pages', async ({ page }) => {
    await withNavigation(page)
    await openBook(page, { place: { section: 2, character: 0 } })
    expect(await reader(page).boundingBox()).toEqual({ x: 0, y: 0, ...PHONE })
    const { x, y, width, height } = (await slider(page).locator('xpath=..').boundingBox())!

    await page.keyboard.press('o')
    const panel = page.getByRole('complementary', { name: 'Contents, bookmarks and search' })
    await expect(panel).toBeVisible()
    // The covered pages take no press, which would hide from a hit test what is drawn on top.
    const isOnTop = await panel.evaluate((element, [left, top]) => {
      const covered = document.querySelector<HTMLElement>('section [inert]')!
      covered.inert = false
      const there = document.elementFromPoint(left, top)
      covered.inert = true

      return element.contains(there)
    }, [x + width / 2, y + height / 2])
    expect(isOnTop).toBe(true)
  })

  test('enlarges a page of a picture book by a double tap, and leads back with a button', async ({ page }) => {
    await openBook(page, { text: pictures() })
    await wordsInSight(page, 'Der var engang')
    const width = () => page.evaluate(() => document.querySelector('iframe')!.getBoundingClientRect().width)
    const whole = await width()
    await doubleTap(page, 195, 420)
    const back = page.getByRole('button', { name: 'Back to the page' })
    await expect(back).toBeVisible()
    await expect.poll(async () => await width() / whole).toBeCloseTo(2.5, 1)
    await expect(reader(page)).toHaveAttribute('data-rested', 'true')
    await back.tap()
    await expect(back).toHaveCount(0)
    await expect.poll(width).toBeCloseTo(whole, 0)
  })

  test('leads back with a tap on the upper edge of the way back, and the slider stays', async ({ page }) => {
    const { back } = await jumpFromLongChapter(page)
    if (await reader(page).getAttribute('data-rested')) await page.touchscreen.tap(195, 420)
    await expect(reader(page)).not.toHaveAttribute('data-rested')
    const { x, y, width } = await box(back)
    await page.touchscreen.tap(x + width / 2, y + 1)
    await wordsInSight(page, 'The letter came on a Tuesday.')
    await expect(back).toHaveCount(0)
  })

  test('has the strip of finds in the lower bar over no words, and the way back again after it', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' })
    const { back } = await jumpFromLongChapter(page)
    await page.keyboard.press('Control+f')
    await page.getByRole('textbox', { name: 'Words in the book' }).fill('harbour')
    await page.keyboard.press('Enter')
    await page.getByRole('complementary').getByRole('button', { name: /harbour/ }).first().click()
    await expect(page.getByRole('complementary')).toHaveCount(0)
    const strip = page.getByRole('group', { name: 'Finds' })
    await expect(strip.getByRole('status')).toHaveText(/^1 of/)
    await expect(back).toHaveCount(0)
    await strip.getByRole('button', { name: 'Next find' }).click()
    await expect(strip.getByRole('status')).toHaveText(/^2 of/)
    expect(await coveredWords(page)).toEqual([])
    await expect(share(page)).toBeInViewport()
    await strip.getByRole('button', { name: 'End the search' }).click()
    await expect(strip).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^Back to/ })).toBeVisible()
  })

  test('turns at the edges of the page, and shows the bars in its middle', async ({ page }) => {
    await openBook(page, { place: { section: 2, character: 0 } })
    await page.touchscreen.tap(370, 420)
    await wordsOutOfSight(page, 'The letter came on a Tuesday.')
    await page.touchscreen.tap(20, 420)
    await wordsInSight(page, 'The letter came on a Tuesday.')

    const rested = await reader(page).getAttribute('data-rested')
    await page.touchscreen.tap(195, 500)
    if (rested) await expect(reader(page)).not.toHaveAttribute('data-rested')
    else await expect(reader(page)).toHaveAttribute('data-rested', 'true')
  })
})

test('names the book for a screen reader, and says the place at a turn', async ({ page }) => {
  await openBook(page, { place: { section: 2, character: 0 } })
  await expect(pages(page)).toHaveAccessibleName('Fyrmesteren')
  const announced = reader(page).getByRole('status').first()
  await expect(announced).toHaveText(/^The Road North, \d+\s%\s?$/)
  const before = await announced.textContent()
  await page.keyboard.press('ArrowRight')

  await expect(announced).not.toHaveText(before!)
})
