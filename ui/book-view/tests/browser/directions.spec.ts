import { test } from '@playwright/test'
import type { BookMark, BookSection, Look } from '../../src/messages.ts'
import { expect, Reader } from './reader.ts'
import { ARABIC, book, LOOK, NOTES, SHORT } from './sample.ts'

/** A section whose text runs the other way than its book turns, with a section behind it. */
const CASES: readonly { name: string; section: BookSection; rightToLeft: boolean; size: number }[] = [
  { name: 'Danish text in a book from right to left', section: NOTES, rightToLeft: true, size: 18 },
  { name: 'Arabic text in a book from left to right', section: ARABIC, rightToLeft: false, size: 34 },
]

/** A mark on every sixtieth character, by which the pages show what is in sight on them. */
const marksIn = ({ number, length }: BookSection): BookMark[] => (
  Array.from({ length: Math.floor((length - 10) / 60) }, (_, index) => ({
    id: String(index),
    section: number,
    start: index * 60,
    end: index * 60 + 4,
    color: 'yellow',
  }))
)

/** The marks whose lines lie on the pages in sight. */
const seenIn = (reader: Reader) => reader.page.evaluate(() => {
  const host = document.querySelector('main')?.getBoundingClientRect() ?? new DOMRect()

  return [...document.querySelectorAll<HTMLElement>('[data-highlight]')]
    .filter(mark => getComputedStyle(mark).visibility === 'visible')
    .filter(mark => [...mark.children].some(line => {
      const { left, right, top, bottom } = line.getBoundingClientRect()

      return left >= host.left && right <= host.right && top >= host.top && bottom <= host.bottom
    }))
    .map(mark => mark.dataset.highlight ?? '')
})

for (const { name, section, rightToLeft, size } of CASES) {
  test.describe(name, () => {
    const look: Look = { ...LOOK, size }

    for (const pages of ['one', 'two'] as const) {
      test(`shows all of its pages in turn, with ${pages} in sight`, async ({ page }) => {
        const reader = new Reader(page)
        await reader.open(book([section, SHORT].sort((one, other) => one.number - other.number), {
          rightToLeft,
          look: { ...look, pages },
          at: { section: section.number, character: 0 },
          marks: marksIn(section),
        }))
        let place = await reader.next('place')
        const starts = [place.start]
        const seen = new Set(await seenIn(reader))
        expect(place.start.character).toBe(0)

        for (;;) {
          await reader.forget()
          await reader.send({ type: 'turn', by: 1 })
          await reader.rest()
          if ((await reader.events('edge')).length > 0) break
          const next = await reader.next('place')
          if (next.start.section !== section.number) break
          expect(next.start).toEqual(place.end)
          for (const mark of await seenIn(reader)) seen.add(mark)
          const [first, second] = next.pages
          if (second) expect(first.box.left > second.box.left).toBe(rightToLeft)
          starts.push(next.start)
          place = next
        }

        expect(starts.length).toBeGreaterThan(3)
        expect(place.end).toEqual({ section: section.number, character: expect.closeTo(section.length, -1) })
        expect(marksIn(section).filter(({ id }) => !seen.has(id))).toEqual([])

        await reader.go({ section: section.number, character: place.start.character })
        for (const start of starts.toReversed().slice(1)) expect((await reader.turn(-1)).start).toEqual(start)
      })
    }

    test('turns with a finger and by key the way of the book, and reads the way of the text', async ({ page }) => {
      const reader = new Reader(page)
      await reader.open(book([section], { rightToLeft, look }))
      const first = await reader.next('place')
      const [from, to] = rightToLeft ? [300, 700] : [700, 300]
      const second = await reader.after('place', () => reader.swipe(from, to))
      expect(second.start).toEqual(first.end)
      await reader.rest()
      const back = await reader.after('place', { type: 'key', key: rightToLeft ? 'ArrowRight' : 'ArrowLeft', shift: false })
      expect(back.start).toEqual(first.start)
      await reader.rest()

      // The text itself has kept its direction, and so has the cursor in it.
      const cursorAt = async (key: string) => {
        await reader.after('cursor', { type: 'key', key, shift: false })

        return (await page.locator('[data-cursor]').first().boundingBox())?.x ?? 0
      }
      await cursorAt('Enter')
      const line = await cursorAt('ArrowDown')
      const textIsLeft = section === ARABIC
      expect(await cursorAt(textIsLeft ? 'ArrowLeft' : 'ArrowRight') < line).toBe(textIsLeft)
    })
  })
}

test('rules for the children of the body reach them in a book that turns the other way', async ({ page }) => {
  const reader = new Reader(page)
  for (const rightToLeft of [false, true]) {
    await reader.open(book([NOTES], { rightToLeft }))
    const { color, direction, left } = await page.evaluate(() => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="11"] iframe')
      const title = frame?.contentDocument?.querySelector('h2') as Element
      const style = frame?.contentWindow?.getComputedStyle(title) as CSSStyleDeclaration

      return { color: style.color, direction: style.direction, left: title.getBoundingClientRect().left }
    })

    expect({ color, direction }).toEqual({ color: 'rgb(10, 20, 30)', direction: 'ltr' })
    expect(left).toBeGreaterThan(0)
  }
})
