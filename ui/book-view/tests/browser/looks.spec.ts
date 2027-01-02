import { test } from '@playwright/test'
import type { BookEvent, Look } from '../../src/messages.ts'
import { WITH_HEADINGS } from './chapters.ts'
import { colorAt, expect, Reader } from './reader.ts'
import {
  ARABIC,
  book,
  HOSTILE,
  LONG,
  LOOK,
  NOTES,
  PICTURE_LEFT,
  PICTURE_RIGHT,
  PLATE,
  SHORT,
  STORY,
  WILD,
} from './sample.ts'

const SCROLL: Look = { ...LOOK, flow: 'scroll' }

test.describe('scrolling', () => {
  test('sections follow one another, and the place is the first whole line', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, WILD, SHORT], { look: SCROLL }))
    const top = await reader.next('place')
    expect(top.start).toEqual({ section: 2, character: 0 })
    expect(top.pages).toHaveLength(1)

    await reader.forget()
    await page.mouse.move(500, 400)
    await page.mouse.wheel(0, 300)
    await reader.next('place')
    await page.waitForTimeout(400)
    const place = await reader.next('place')
    expect(place).toMatchObject({ by: 'scroll', start: { section: 2 } })
    const first = place.around.after.trim().split(' ')[0]
    expect(place.start.character).toBeGreaterThan(0)
    expect(first.length).toBeGreaterThan(0)

    let last = place
    for (let step = 0; step < 40 && last.end.section === 2; step++) last = await reader.turn()
    expect(last.end.section).toBe(3)
    // Both are in sight, one below the other.
    const story = await page.locator('[data-section="2"]').boundingBox()
    const wild = await page.locator('[data-section="3"]').boundingBox()
    expect(wild?.y).toBeCloseTo((story?.y ?? 0) + (story?.height ?? 0), 0)
  })

  test('the end is that of the last character in sight, also of a short last section', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, SHORT], { look: SCROLL }))
    let place = await reader.next('place')
    for (let step = 0; step < 40 && place.share.end < 1; step++) place = await reader.turn()

    expect(place.start.section).toBe(2)
    expect(place.end).toEqual({ section: 9, character: SHORT.length })
    await reader.after('edge', { type: 'turn', by: 1 })

    // With nothing but the margin of the short section in sight, the end is that of the story.
    const edge = await page.locator('[data-section="9"]').boundingBox()
    const above = await reader.after('place', async () => {
      await page.mouse.move(500, 300)
      await page.mouse.wheel(0, (edge?.y ?? 0) - 760 + 20)
    })
    await page.waitForTimeout(400)
    expect(above.type).toBe('place')
    expect((await reader.next('place')).end).toEqual({ section: 2, character: STORY.length })
  })

  test('a jump stands still when the sections above it get their height', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, STORY, WILD, LONG, SHORT], { look: SCROLL }))
    const { start } = await reader.go({ section: 3, element: 'after-box' })
    await page.waitForTimeout(600)
    const [before] = await reader.find(3, ['Vilde regler', 'Der gik nu', 'Der gik nu'])
    expect(before.word).toBe('Vilde regler')
    expect((await reader.next('place')).start).toEqual(start)

    await reader.send({ type: 'turn', by: -1 })
    await page.waitForTimeout(400)
    const moved = (await reader.find(3, ['Vilde regler']))[0].box.top - before.box.top
    // WebKit scrolls to whole pixels, and a line can lie between two of them.
    expect(Math.abs(moved - 760 * 0.85)).toBeLessThanOrEqual(1)
  })

  test('a book keeps its place between pages and scrolling', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, WILD]))
    const { start } = await reader.go({ section: 2, character: 1800 })
    const scrolled = await reader.after('place', { type: 'look', look: SCROLL })
    expect(scrolled.start.character).toBeLessThanOrEqual(1800)
    expect(scrolled.end.character).toBeGreaterThan(1800)

    const back = await reader.after('place', { type: 'look', look: LOOK })
    expect(back).toMatchObject({ by: 'layout', start })
  })

  test('marks and presses keep to the words', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, WILD], {
      look: SCROLL,
      marks: [{ id: 'one', section: 2, start: 60, end: 74, color: 'yellow' }],
    }))
    await reader.after('place', { type: 'key', key: 'ArrowDown', shift: false })
    await reader.rest()
    await reader.forget()
    await reader.click(2, ['sneede'])
    expect((await reader.next('mark')).mark).toBe('one')

    await reader.dragMouse(await reader.at(2, ['kulde']), await reader.at(2, ['kulde', 'fattig']))
    expect((await reader.next('selection')).selected?.text).toBe('kulde og i dette mørke gik på gaden en lille, fattig')
  })
})

test.describe('the rules of a publisher', () => {
  for (const [name, width, look] of [
    ['on a wide page', 1000, LOOK],
    ['on two pages', 1100, { ...LOOK, pages: 'two' }],
    ['on a phone with large text', 390, { ...LOOK, size: 30 }],
  ] as const) {
    test(`no words are cut off, covered or outside of the page ${name}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 760 })
      const reader = new Reader(page)
      await reader.open(book([WILD], { look }))
      const { pages: [{ box }] } = await reader.next('place')

      const faults = await page.evaluate(sheet => {
        const frame = document.querySelector<HTMLIFrameElement>('[data-section="3"] iframe')
        const inside = frame?.contentDocument
        const view = frame?.contentWindow
        if (!inside || !view) return ['no frame']
        const found: string[] = []
        const lines: { box: DOMRect; text: string; paragraph: Element | null }[] = []
        const walker = inside.createTreeWalker(inside.body, NodeFilter.SHOW_TEXT)
        while (walker.nextNode()) {
          const node = walker.currentNode as Text
          for (const { index, 0: text } of node.data.matchAll(/\S+/g)) {
            const range = inside.createRange()
            range.setStart(node, index)
            range.setEnd(node, index + text.length)
            for (const rect of range.getClientRects()) {
              const left = (rect.left + view.scrollX) % sheet.width
              if (left < 10 || left + rect.width > sheet.width - 10) found.push(`outside: ${text}`)
              if (rect.top < 0 || rect.bottom > frame.clientHeight) found.push(`above or below: ${text}`)
              lines.push({ box: rect, text, paragraph: node.parentElement?.closest('p, pre, td, h2, div') ?? null })
            }
          }
        }
        lines.forEach((one, index) => lines.slice(index + 1).forEach(other => {
          const across = Math.min(one.box.bottom, other.box.bottom) - Math.max(one.box.top, other.box.top)
          const along = Math.min(one.box.right, other.box.right) - Math.max(one.box.left, other.box.left)
          const isCovered = across > one.box.height / 2 && along > 2 && one.paragraph !== other.paragraph
          if (isCovered) found.push(`${one.text} lies on ${other.text}`)
        }))
        for (const element of inside.querySelectorAll('.box, .scroller')) {
          if (element.scrollHeight > element.clientHeight + 2 && view.getComputedStyle(element).overflowY !== 'visible') {
            found.push(`cut off: ${element.className}`)
          }
        }

        return [...new Set(found)]
      }, { width: box.width })

      expect(faults).toEqual([])
      await reader.go('end')
      expect((await reader.find(3, ['Slutningen af', 'det tænkte hun på', 'det tænkte hun på'])).at(-1)?.isInSight).toBe(true)
    })
  }
})

test.describe('what goes on over pages', () => {
  test('blank pages before a chapter are passed over', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([SHORT, NOTES, SHORT]))
    const first = await reader.turn()
    expect(first.around.after).toMatch(/^Første kapitel/)
    expect((await reader.find(11, ['Første']))[0].isInSight).toBe(true)
    const second = await reader.turn()
    expect(second.around.after).toMatch(/^Andet kapitel/)
    const [heading] = await reader.find(11, ['Andet'])
    expect(heading.isInSight).toBe(true)
    // It begins the page, also where the browser has no break for columns.
    expect(heading.box.top).toBeLessThan(120)
    expect((await reader.turn(-1)).start).toEqual(first.start)
    expect((await reader.turn(-1)).start.section).toBe(9)
  })

  test('the number of a note stands beside its first line, also far behind the start', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([NOTES]))
    const away = await page.evaluate(() => {
      const inside = document.querySelector<HTMLIFrameElement>('[data-section="11"] iframe')?.contentDocument

      return [...inside?.querySelectorAll('.label') ?? []].map(label => {
        const range = label.ownerDocument.createRange()
        range.selectNodeContents(label.nextSibling as Text)
        const [line] = range.getClientRects()
        const number = label.getBoundingClientRect()

        return { below: Math.abs(number.top - line.top), beside: line.left - number.right }
      })
    })

    expect(away).toHaveLength(39)
    expect(Math.max(...away.map(({ below }) => below))).toBeLessThan(3)
    expect(Math.min(...away.map(({ beside }) => beside))).toBeGreaterThan(-6)
    expect(Math.max(...away.map(({ beside }) => beside))).toBeLessThan(60)
  })

  test('a long table and a long box go on over pages with all of their words', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([NOTES]))
    const outside = await page.evaluate(() => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="11"] iframe')
      const inside = frame?.contentDocument
      const cells = [...inside?.querySelectorAll('td, .tall p') ?? []]

      return cells
        .filter(cell => [...cell.getClientRects()].some(({ top, bottom }) => top < 0 || bottom > (frame?.clientHeight ?? 0)))
        .map(cell => cell.textContent?.slice(0, 20))
    })
    expect(outside).toEqual([])

    await reader.go('end')
    expect((await reader.find(11, ['Slut på bogen'])).every(({ isInSight }) => isInSight)).toBe(true)
  })
})

test.describe('a fixed layout', () => {
  test('shows whole pages in their pairs, and one at a time in a narrow window', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PICTURE_LEFT, PICTURE_RIGHT, SHORT], { look: { ...LOOK, pages: 'fitting' } }))
    const pair = await reader.next('place')

    expect(pair.start).toEqual({ section: 4, character: 0 })
    expect(pair.end).toEqual({ section: 5, character: PICTURE_RIGHT.length })
    expect(pair.pages.map(({ start }) => start.section)).toEqual([4, 5])
    const [left, right] = pair.pages.map(({ box }) => box)
    expect(left.left + left.width).toBeCloseTo(right.left, 0)
    expect(left.width / left.height).toBeCloseTo(0.75, 2)
    expect(left.top).toBeGreaterThanOrEqual(0)
    expect(right.left + right.width).toBeLessThanOrEqual(1000)
    for (const [section, word] of [[4, 'engang'], [5, 'fødder']] as const) {
      expect((await reader.find(section, [word]))[0].isInSight).toBe(true)
    }

    await reader.after('place', () => page.setViewportSize({ width: 390, height: 760 }))
    await reader.rest()
    expect((await reader.next('place')).end).toEqual({ section: 4, character: PICTURE_LEFT.length })
    expect((await reader.turn()).start).toEqual({ section: 5, character: 0 })
  })

  test('words are selected at the scale of the page', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PICTURE_LEFT]))
    await reader.forget()
    await reader.dragMouse(await reader.at(4, ['engang']), await reader.at(4, ['lille']))
    const { selected } = await reader.next('selection')
    expect(selected?.text).toBe('engang en lille')
    const [first] = await reader.find(4, ['engang'])
    expect(selected?.box.left).toBeCloseTo(first.box.left, 0)
    const line = await page.locator('[data-selection] > div').boundingBox()
    expect(line?.x).toBeCloseTo(first.box.left, 0)
  })
})

test.describe('the look', () => {
  test('the inverted paper turns the page and leaves pictures alone', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, STORY, PICTURE_LEFT], { look: { ...LOOK, paper: 'inverted' } }))
    const sky = [31, 58, 95]
    const near = (color: readonly number[], other: readonly number[]) => color.every((value, index) => Math.abs(value - other[index]) <= 3)

    expect(await colorAt(page, 100, 380)).toEqual([0, 0, 0])
    expect(near(await colorAt(page, 300, 200), sky)).toBe(true)

    await reader.go({ section: 2, character: 0 })
    expect(Math.max(...await colorAt(page, 120, 740))).toBeLessThan(20)

    // A page with a fixed layout is one picture.
    await reader.go({ section: 4, character: 0 })
    expect(near(await colorAt(page, 300, 30), sky)).toBe(true)
  })

  test('warm paper takes in the whole page', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE], { look: { ...LOOK, paper: 'warm' } }))

    expect(await colorAt(page, 100, 380)).toEqual([0xF6, 0xE6, 0xC8])
  })

  test('simple text leaves the fonts and colors of the publisher out, and comes back', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const styleOf = () => page.evaluate(() => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')
      const title = frame?.contentDocument?.querySelector('h1')
      const { color, fontFamily, fontWeight } = frame?.contentWindow?.getComputedStyle(title as Element) as CSSStyleDeclaration
      const fonts = [...frame?.contentDocument?.fonts ?? []].map(({ family }) => family.replaceAll('"', ''))

      return { color, fontFamily, fontWeight, fonts }
    })
    const printed = await styleOf()
    expect(printed).toMatchObject({ color: 'rgb(122, 46, 29)', fontWeight: '700' })

    await reader.after('place', { type: 'look', look: { ...LOOK, simple: true, simpleFont: '"Reader Sans", sans-serif' } })
    const simple = await styleOf()
    expect(simple).toMatchObject({ color: 'rgb(0, 0, 0)', fontWeight: '700' })
    expect(simple.fontFamily).toContain('Reader Sans')
    // The font of the page around the frame is taken along.
    expect(simple.fonts).toContain('Reader Sans')

    await reader.after('place', { type: 'look', look: LOOK })
    expect(await styleOf()).toMatchObject({ color: printed.color, fontFamily: printed.fontFamily })
  })

  test('simple text can have room between letters and words, and keeps its first word and its scripts whole', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, ARABIC]))
    const { start } = await reader.turn()
    const spacing = (section: number, element: string) => page.evaluate(({ number, name }) => {
      const frame = document.querySelector<HTMLIFrameElement>(`[data-section="${number}"] iframe`)!
      const inside = frame.contentDocument!
      const added = inside.body.appendChild(inside.createElement(name))
      const { letterSpacing, wordSpacing, fontSize } = frame.contentWindow!.getComputedStyle(added)
      const size = parseFloat(fontSize)
      added.remove()

      return [letterSpacing, wordSpacing].map(space => Number((parseFloat(space) / size || 0).toFixed(3)))
    }, { number: section, name: element })
    const look: Look = { ...LOOK, simple: true, simpleFont: '"Reader Sans", sans-serif' }

    const plain = await reader.after('place', { type: 'look', look })
    expect(await spacing(2, 'p')).toEqual([0, 0])
    const wide = await reader.after('place', { type: 'look', look: { ...look, simpleSpacing: { letters: 0.05, words: 0.18 } } })
    expect(await spacing(2, 'p')).toEqual([0.05, 0.18])
    expect(await spacing(2, 'h1')).toEqual([0.05, 0.18])
    expect(await spacing(2, 'pre')).toEqual([0, 0])
    for (const { start: first, end } of [plain, wide]) {
      expect(first.character).toBeLessThanOrEqual(start.character)
      expect(end.character).toBeGreaterThan(start.character)
    }

    await reader.go({ section: 7, character: 0 })
    expect(await spacing(7, 'p')).toEqual([0, 0])
  })

  test('text with room between its words begins its lines at one edge and keeps its words whole', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const styleOf = (element: string) => page.evaluate(name => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')!
      const { textAlign, hyphens } = frame.contentWindow!.getComputedStyle(frame.contentDocument!.querySelector(name)!)

      return [textAlign, hyphens]
    }, element)
    /** How far the spaces of a whole line of the second paragraph differ from each other, in sizes of the type. */
    const raggedness = () => page.evaluate(() => {
      const inside = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')!.contentDocument!
      const text = inside.querySelectorAll('p')[1].firstChild as Text
      const range = inside.createRange()
      const widths = [...text.data.slice(0, 220).matchAll(/ /g)].map(({ index }) => {
        range.setStart(text, index)
        range.setEnd(text, index + 1)

        return range.getBoundingClientRect().width
      }).filter(width => width > 0)

      return Math.max(...widths) - Math.min(...widths)
    })
    const look: Look = { ...LOOK, simple: true, simpleFont: '"Reader Sans", sans-serif' }
    expect(await styleOf('p')).toEqual(['justify', 'manual'])

    for (const [width, size, hyphens] of [[820, 18, 'manual'], [390, 18, 'manual'], [390, 27, 'auto']] as const) {
      await page.setViewportSize({ width, height: 844 })
      await reader.after('place', { type: 'look', look: { ...look, size, simpleSpacing: { letters: 0.05, words: 0.18 } } })
      await reader.rest()
      expect(await styleOf('p'), `${width} px`).toEqual(['start', hyphens])
      expect(await styleOf('h1')).toEqual(['center', 'manual'])
      // WebKit rounds the place of each word, and a stretched line has several pixels more between its words.
      expect(await raggedness()).toBeLessThan(2)
      expect(await page.evaluate(() => (
        document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')!.contentDocument!.documentElement.scrollLeft
      ))).toBe(0)
    }

    await reader.after('place', { type: 'look', look })
    expect((await styleOf('p'))[0]).toBe('justify')
  })

  test('a heading stays on the page of its text, whatever the window and the size', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([WITH_HEADINGS, SHORT]))
    for (const [height, size] of [[470, 24], [620, 16], [430, 24], [700, 20], [390, 20], [844, 18]] as const) {
      await page.setViewportSize({ width: 1000, height })
      await reader.after('place', { type: 'look', look: { ...LOOK, size } })
      await reader.rest()
      const headings = await page.evaluate(() => {
        const inside = document.querySelector<HTMLIFrameElement>('[data-section="15"] iframe')!.contentDocument!
        const width = parseFloat(inside.documentElement.style.columnWidth)
        const pageOf = ({ left }: DOMRect) => Math.floor((left + inside.defaultView!.scrollX) / width)
        const lines = (element: Element) => {
          const range = inside.createRange()
          range.selectNodeContents(element.querySelector('p') ?? element)

          return [...range.getClientRects()].filter(box => box.width > 0 && box.height > 0)
        }

        return [...inside.querySelectorAll('h1, h2, h3, h4')].map(heading => {
          const [own, next] = [lines(heading), lines(heading.nextElementSibling!)]

          return { name: heading.textContent, pages: [pageOf(own[0]), pageOf(own.at(-1)!), pageOf(next[0])], above: own.at(-1)!.bottom <= next[0].top + 1 }
        })
      })
      for (const { name, pages: [first, last, next], above } of headings) {
        expect([name, last, next, above], `${height} px high, text of ${size} px`).toEqual([name, first, first, true])
      }
    }
  })

  test('another size lays a table over several pages out as a book that opens with that size', async ({ page }) => {
    const reader = new Reader(page)
    const at = { section: 11, character: 0 }
    const rows = () => page.evaluate(() => {
      const inside = document.querySelector<HTMLIFrameElement>('[data-section="11"] iframe')!.contentDocument!

      return [...inside.querySelectorAll('tr, td')].map(cell => [...cell.getClientRects()].map(({ top, height }) => [Math.round(top), Math.round(height)]))
    })
    for (const [height, size] of [[470, 24], [390, 22], [430, 32]] as const) {
      const look: Look = { ...LOOK, size, margins: 'narrow' }
      await page.setViewportSize({ width: 1440, height: 700 })
      await reader.open(book([NOTES], { at }))
      await page.setViewportSize({ width: 1440, height })
      await reader.after('place', { type: 'look', look })
      await reader.rest()
      const again = await rows()
      await reader.open(book([NOTES], { at, look }))
      expect(await rows(), `${height} px high, text of ${size} px`).toEqual(again)
    }
  })

  test('words are divided in a narrow column alone, and never in headings and code', async ({ page, browserName }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const look = () => page.evaluate(() => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')!
      const inside = frame.contentDocument!
      const of = (element: Element | null) => element && frame.contentWindow!.getComputedStyle(element).hyphens
      const code = inside.body.appendChild(inside.createElement('code'))
      const styles = { text: of(inside.querySelector('p')), heading: of(inside.querySelector('h1, h2, h3')), code: of(code) }
      code.remove()
      const divided: { word: string; x: number; y: number }[] = []
      const { left, top } = frame.getBoundingClientRect()
      const words = inside.createTreeWalker(inside.body, NodeFilter.SHOW_TEXT)
      while (words.nextNode()) {
        for (const { 0: word, index } of words.currentNode.textContent!.matchAll(/\p{L}{6,}/gu)) {
          const range = inside.createRange()
          range.setStart(words.currentNode, index)
          range.setEnd(words.currentNode, index + word.length)
          const parts = [...range.getClientRects()]
          if (new Set(parts.map(part => Math.round(part.top))).size < 2) continue
          divided.push({ word, x: left + parts[0].left + parts[0].width / 2, y: top + parts[0].top + parts[0].height / 2 })
        }
      }

      return { ...styles, divided, hasSoftHyphen: inside.body.textContent!.includes('\u00ad') }
    })
    const narrow = await look()
    expect(narrow).toMatchObject({ text: 'auto', heading: 'manual', code: 'manual', hasSoftHyphen: false })
    // The browsers of the test image differ in the dictionaries that they bring.
    if (browserName === 'chromium') {
      const [{ word, x, y }] = narrow.divided.filter(part => part.x < 390 && part.y < 700)
      await reader.forget()
      await page.mouse.dblclick(x, y)
      await reader.next('selection')
      // The selection lies on both parts, and its text has no hyphen. A word takes the sign behind it along.
      expect((await reader.events('selection')).at(-1)?.selected?.text).toMatch(new RegExp(`^${word}[.,;:!?]?$`))
      await expect(page.locator('[data-selection] > div')).toHaveCount(2)
    }

    await reader.after('place', () => page.setViewportSize({ width: 1000, height: 800 }))
    expect(await look()).toMatchObject({ text: 'manual', divided: [] })
  })

  test('the choices for lines and margins count, and text in rem grows', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const measure = () => page.evaluate(() => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')
      const paragraph = frame?.contentDocument?.querySelectorAll('p')[1] as Element
      const { fontSize, lineHeight } = frame?.contentWindow?.getComputedStyle(paragraph) as CSSStyleDeclaration

      return { size: parseFloat(fontSize), line: parseFloat(lineHeight), width: paragraph.getClientRects()[0].width }
    })
    const normal = await measure()
    await reader.after('place', { type: 'look', look: { ...LOOK, lines: 'wider' } })
    expect((await measure()).line / normal.line).toBeCloseTo(2.1 / 1.5, 1)
    await reader.after('place', { type: 'look', look: { ...LOOK, size: 36 } })
    expect((await measure()).size / normal.size).toBeCloseTo(2, 1)
    await reader.after('place', () => page.setViewportSize({ width: 500, height: 760 }))
    await reader.after('place', { type: 'look', look: { ...LOOK, margins: 'narrow' } })
    const narrow = await measure()
    await reader.after('place', { type: 'look', look: { ...LOOK, margins: 'wide' } })
    expect((await measure()).width).toBeLessThan(narrow.width - 60)
  })
})

test.describe('safety and failures', () => {
  test('nothing in a section runs or asks another address', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([HOSTILE]))
    // Pictures are drawn once more outside of the frame then.
    await reader.send({ type: 'look', look: { ...LOOK, paper: 'inverted' } })
    await page.evaluate(() => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="10"] iframe')
      frame?.contentDocument?.getElementById('hostile')?.click()
    })
    await page.waitForTimeout(300)

    expect(await page.evaluate(() => 'harmed' in window)).toBe(false)
    await expect(page.locator('iframe').first()).toHaveAttribute('sandbox', 'allow-same-origin')
    expect(await (await page.request.get('/outside')).json()).toEqual([])
  })

  test('a section that fails says so, and comes with another try at its place', async ({ page }) => {
    const reader = new Reader(page)
    const busy = { status: 503, headers: { 'Retry-After': '2' }, json: { code: 'book_busy' } }
    await page.route('**/signature/2.xhtml', route => route.fulfill(busy), { times: 1 })
    await page.goto('/')
    await reader.send(book([PLATE, STORY, SHORT], { at: { section: 2, character: 1800 } }))
    await page.waitForFunction(() => window.events.some(event => event.type === 'section' && event.state === 'failed'))
    expect(await reader.events('place')).toEqual([])

    // The other sections still turn.
    expect((await reader.turn(-1)).start.section).toBe(1)
    await reader.send({ type: 'go', to: { section: 2, character: 1800 } })
    await reader.rest()
    await reader.after('place', { type: 'retry' })
    const { start, end } = await reader.next('place')
    expect(start.character).toBeLessThanOrEqual(1800)
    expect(end.character).toBeGreaterThan(1800)
    expect((await reader.events('section')).at(-1)).toMatchObject({ section: 2, state: 'shown' })
  })

  for (const [number, status] of [[98, 404], [99, 503]] as const) {
    test(`an empty answer with ${status} is a failure as well`, async ({ page }) => {
      const reader = new Reader(page)
      await reader.open(book([STORY, { ...SHORT, number }]))
      await reader.forget()
      await reader.send({ type: 'go', to: { section: number, character: 0 } })

      await expect.poll(async () => (await reader.events('section')).at(-1), { timeout: 3000 })
        .toMatchObject({ section: number, state: 'failed' })
      expect((await reader.turn(-1)).start.section).toBe(2)
    })
  }

  test('a book closes without a trace, and another one opens', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const place = await reader.after('place', book([ARABIC], { rightToLeft: true, language: 'ar' }))
    expect(place).toMatchObject({ by: 'open', start: { section: 7 } })
    await expect(page.locator('iframe')).toHaveCount(1)
    await page.evaluate(() => window.view.close())
    expect(await page.evaluate(() => document.querySelector('main')?.childElementCount)).toBe(0)
  })
})

test.describe('the page for the browser views', () => {
  const open = book([STORY, SHORT])

  test('speaks to an app that is there before it', async ({ page }) => {
    await page.addInitScript(() => {
      const heard: string[] = []
      Object.assign(window, { heard, baanderBookBridge: { postMessage: (text: string) => heard.push(text) } })
    })
    await page.goto('/host.html')
    await page.evaluate(command => window.baanderBook.send(command), JSON.stringify(open))
    const heard = () => page.evaluate(() => (window as unknown as { heard: string[] }).heard.map(text => JSON.parse(text) as BookEvent))
    await expect.poll(async () => (await heard()).map(({ type }) => type)).toContain('place')

    expect((await heard())[0]).toEqual({ type: 'ready' })
    // The app says who has the keys.
    expect(await page.evaluate(() => document.activeElement?.localName)).toBe('body')
    await page.evaluate(() => window.baanderBook.send({ type: 'focus' }))
    await page.keyboard.press('ArrowRight')
    await expect.poll(async () => (await heard()).filter(event => event.type === 'place').at(-1)).toMatchObject({ by: 'turn' })
  })

  test('takes the fonts of simple text from the app, and does without them', async ({ page }) => {
    for (const [address, isThere] of [['/host.html?fonts', true], ['/host.html', false]] as const) {
      await page.goto(address)
      const look = { ...LOOK, simple: true, simpleFont: '"App Sans", sans-serif' }
      await page.evaluate(command => window.baanderBook.send(command), { ...open, look })
      const titleFont = () => page.evaluate(() => {
        const frame = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')
        const title = frame?.contentDocument?.querySelector('h1')
        const families = [...frame?.contentDocument?.fonts ?? []].map(({ family }) => family.replaceAll('"', ''))

        return {
          asked: title ? frame?.contentWindow?.getComputedStyle(title).fontFamily.replaceAll('"', '') : '',
          isThere: families.includes('App Sans'),
        }
      })

      await expect.poll(titleFont).toEqual({ asked: 'App Sans, sans-serif', isThere })
    }
  })

  test('tells an app that comes later what has happened', async ({ page }) => {
    await page.goto('/host.html')
    await page.evaluate(command => window.baanderBook.send(command), open)
    await page.waitForFunction(() => document.querySelector('iframe') !== null)
    const types = await page.evaluate(async () => {
      const heard: string[] = []
      const bridge: Parameters<typeof window.baanderBook.connect>[0] = { postMessage: text => heard.push(text) }
      window.baanderBook.connect(bridge)
      bridge.onmessage?.({ data: JSON.stringify({ type: 'go', to: 'end' }) })
      await new Promise(resolve => setTimeout(resolve, 800))

      return heard.map(text => (JSON.parse(text) as BookEvent).type)
    })

    expect(types[0]).toBe('ready')
    expect(types.filter(type => type === 'place').length).toBeGreaterThan(0)
  })
})
