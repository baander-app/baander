import { test } from '@playwright/test'
import type { Look } from '../../src/messages.ts'
import { CHAPTERS } from './chapters.ts'
import { expect, Reader } from './reader.ts'
import {
  ARABIC,
  book,
  LOOK,
  NOTES,
  PICTURE_LEFT,
  PICTURE_RIGHT,
  PLATE,
  SHORT,
  STORY,
  VERTICAL,
  WILD,
} from './sample.ts'

const SCROLL: Look = { ...LOOK, flow: 'scroll' }

test.describe('a section on its way', () => {
  test('a turn waits for it, and passes nothing over', async ({ page }) => {
    const reader = new Reader(page)
    const release = await reader.hold('2.xhtml')
    await page.goto('/')
    await reader.send(book([PLATE, STORY, SHORT], { at: { section: 2, character: 1000 } }))
    await reader.next('section')
    await reader.send({ type: 'turn', by: 1 })
    await reader.swipe(700, 300)
    await page.waitForTimeout(400)
    expect(await reader.events('place')).toEqual([])

    release()
    // Fonts that come after the text lay it out once more.
    const ways = async () => (await reader.events('place')).filter(({ by }) => by !== 'layout')
    await expect.poll(async () => (await ways()).length).toBe(2)
    const [opened, turned] = await ways()
    expect(opened).toMatchObject({ by: 'open', start: { section: 2 } })
    expect(opened.end.character).toBeGreaterThan(1000)
    // One turn, however often it was asked for.
    expect(turned).toMatchObject({ by: 'turn', start: opened.end })
  })

  test('turning on from page to page opens each section at its beginning', async ({ page }) => {
    const reader = new Reader(page)
    const release = await reader.hold('9.xhtml')
    await reader.open(book([PLATE, SHORT, NOTES]))
    await reader.forget()
    for (let press = 0; press < 3; press++) {
      await reader.send({ type: 'key', key: 'ArrowRight', shift: false })
      await page.waitForTimeout(150)
    }
    expect(await reader.events('place')).toEqual([])
    release()
    await reader.next('place')
    expect((await reader.events('place'))[0].start).toEqual({ section: 9, character: 0 })
  })

  for (const [name, from, to] of [['pages', LOOK, SCROLL], ['scrolling text', SCROLL, LOOK]] as const) {
    test(`another way of reading goes where ${name} were going`, async ({ page }) => {
      const reader = new Reader(page)
      const release = await reader.hold('2.xhtml')
      await page.goto('/')
      await reader.send(book([PLATE, STORY, SHORT], { look: from, at: { section: 2, character: 1000 } }))
      await reader.next('section')
      await reader.send({ type: 'look', look: to })
      release()
      await reader.next('place')
      const [opened] = await reader.events('place')
      expect(opened).toMatchObject({ by: 'open', start: { section: 2 } })
      expect(opened.start.character).toBeLessThanOrEqual(1000)
      expect(opened.end.character).toBeGreaterThan(1000)
    })

    test(`another way of reading keeps a jump of ${name}`, async ({ page }) => {
      const reader = new Reader(page)
      const release = await reader.hold('9.xhtml')
      // Far enough from the first section that nothing loads it ahead.
      await reader.open(book([STORY, WILD, ARABIC, SHORT], { look: from }))
      await reader.forget()
      await reader.send({ type: 'go', to: { section: 9, character: 0 } })
      await reader.send({ type: 'look', look: to })
      release()
      await expect.poll(async () => (await reader.events('place')).at(-1)?.end.section).toBe(9)
    })
  }

  test('scrolling text that is gone lets go of nothing that the pages load', async ({ page }) => {
    const reader = new Reader(page)
    const release = await reader.hold('9.xhtml')
    await reader.open(book([STORY, WILD, ARABIC, SHORT], { look: SCROLL }))
    await reader.forget()
    await page.evaluate(look => {
      const scroller = document.querySelector('[data-scroller]')
      window.send({ type: 'go', to: { section: 9, character: 0 } })
      window.send({ type: 'look', look })
      // WebKit still says that text has scrolled after it has been taken out of the page.
      scroller?.dispatchEvent(new Event('scroll'))
    }, LOOK)
    release()
    await expect.poll(async () => (await reader.events('place')).at(-1)?.start).toEqual({ section: 9, character: 0 })
  })

  for (const look of [LOOK, SCROLL]) {
    test(`an address with a section that is not there opens the book at its start, with ${look.flow}`, async ({ page }) => {
      const reader = new Reader(page)
      await reader.open(book([STORY, SHORT], { look, at: { section: 99, character: 40 } }))

      expect((await reader.next('place')).start).toEqual({ section: 2, character: 0 })
      expect((await reader.find(2, ['Den lille']))[0].isInSight).toBe(true)
    })
  }
})

test.describe('what comes late into scrolling text', () => {
  for (const [name, file, other] of [
    ['a font', 'r/1.woff2', null],
    ['a picture', 'r/4.svg', null],
    ['a picture before the last one', 'r/4.svg', 'r/3.svg'],
  ] as const) {
    test(`${name} does not move the words in sight`, async ({ page }) => {
      const reader = new Reader(page)
      const release = await reader.hold(file)
      if (other) await reader.hold(other)
      await reader.open(book([STORY, SHORT], {
        look: SCROLL,
        at: { section: 2, element: 'prices' },
      }))
      const heading = async () => (await reader.find(2, ['Priser']))[0].box.top
      const before = { heading: await heading(), height: (await reader.sheet(2)).height }
      release()
      await expect.poll(async () => (await reader.sheet(2)).height).not.toBe(before.height)
      await reader.rest()

      expect(Math.abs(await heading() - before.heading)).toBeLessThan(3)
    })
  }

  for (const deviceScaleFactor of [1, 1.25]) {
    test.describe(`on a screen with a scale of ${deviceScaleFactor}`, () => {
      test.use({ deviceScaleFactor, viewport: { width: 1100, height: 760 } })

      test('a jump stands at its chapter while those around it come in any order', async ({ page }) => {
        const reader = new Reader(page)
        await page.route('**/signature/*.xhtml', async route => {
          const number = Number(/(\d+)\.xhtml$/.exec(route.request().url())?.[1])
          await new Promise(resolve => setTimeout(resolve, 40 + number * 53 % 200))
          await route.continue()
        })
        await reader.open(book(CHAPTERS, { look: SCROLL }))

        for (const section of [24, 29, 22, 27, 32, 25, 30, 23]) {
          await reader.forget()
          await reader.send({ type: 'go', to: { section, character: 0 } })
          await page.waitForTimeout(650)
          const place = await reader.next('place')

          expect(place.start).toEqual({ section, character: 0 })
          expect((await reader.sheet(section)).y).toBeCloseTo(0, 0)
        }
      })
    })
  }
})

test('vertical text says its pages while it scrolls', async ({ page }) => {
  const reader = new Reader(page)
  const command = book([VERTICAL, SHORT], { rightToLeft: true, language: 'ja', look: { ...LOOK, size: 30 } })
  await reader.open(command)
  const pages = [await reader.next('place')]
  while (pages.at(-1)?.end.section === 6 && (pages.at(-1)?.end.character ?? 0) < VERTICAL.length - 1) pages.push(await reader.turn())
  expect(pages.length).toBeGreaterThan(3)

  await reader.after('place', { type: 'look', look: { ...SCROLL, size: 30 } })
  for (const { start, end } of pages.slice(0, -1)) {
    const place = await reader.go({ section: 6, character: start.character + 5 })
    expect(place.start).toEqual(start)
    expect(place.end).toEqual(end)
  }
})

test.describe('the word cursor over the end of a section', () => {
  const presses = async (reader: Reader, key: string, times: number) => {
    const words: string[] = []
    for (let press = 0; press < times; press++) {
      words.push((await reader.after('cursor', { type: 'key', key, shift: false })).word)
    }

    return words
  }

  test('goes on to the other page of a pair, and then to the next one', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PICTURE_LEFT, PICTURE_RIGHT, SHORT], { look: { ...LOOK, pages: 'two' } }))

    expect(await presses(reader, 'Enter', 1)).toEqual(['Der'])
    expect(await presses(reader, 'ArrowRight', 6)).toEqual(['var', 'engang', 'en', 'lille', 'pige.', 'Hun'])
    expect(await reader.events('place')).toEqual([])
    expect(await presses(reader, 'ArrowRight', 7)).toEqual(['gik', 'med', 'bare', 'fødder', 'i', 'sneen.', 'Efterskrift'])
    expect((await reader.next('place')).start).toEqual({ section: 9, character: 0 })
    await reader.rest()
    expect(await presses(reader, 'ArrowLeft', 1)).toEqual(['sneen.'])
    expect((await reader.next('place')).start.section).toBe(4)
  })

  test('reads on in scrolling text without leaving words out', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, SHORT], { look: SCROLL, at: 'end' }))
    await reader.send({ type: 'select', passage: { section: 2, start: STORY.length - 20, end: STORY.length - 12 } })

    expect((await presses(reader, 'ArrowRight', 4)).slice(1)).toEqual(['op.', 'Efterskrift', 'Ove'])
    expect((await reader.find(9, ['Efterskrift']))[0].isInSight).toBe(true)
    expect(await presses(reader, 'ArrowLeft', 2)).toEqual(['Efterskrift', 'op.'])
  })

  test('brings a word of a scaled page into sight by as much as that needs', async ({ page }) => {
    await page.setViewportSize({ width: 1000, height: 400 })
    const reader = new Reader(page)
    await reader.open(book([PICTURE_LEFT, PICTURE_RIGHT, SHORT], { look: SCROLL }))
    await presses(reader, 'Enter', 1)
    expect((await presses(reader, 'ArrowRight', 6)).at(-1)).toBe('Hun')
    await reader.rest()
    const [{ box, isInSight }] = await reader.find(5, ['Hun'])

    expect(isInSight).toBe(true)
    // The margin of a page this high stays below the word.
    expect(400 - box.top - box.height).toBeCloseTo(32, -1)
  })
})
