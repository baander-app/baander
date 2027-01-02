import { test } from '@playwright/test'
import { expect, Reader } from './reader.ts'
import { ARABIC, book, ENDNOTES, LOOK, PLATE, STORY, UNMARKED, VERTICAL } from './sample.ts'

const TWO = { ...LOOK, pages: 'two' } as const

test.describe('selecting', () => {
  test('a mouse selects whole words, and a press elsewhere only ends that', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    await reader.forget()
    await reader.dragMouse(await reader.at(2, ['sneede']), await reader.at(2, ['sneede', 'begyndte']))
    const { selected } = await reader.next('selection')

    expect(selected).toMatchObject({ section: 2, text: 'sneede og det begyndte', hand: 'mouse', settled: true, asked: false })
    expect(selected?.around.before.endsWith('koldt; det ')).toBe(true)
    expect(selected?.around.after.startsWith(' at blive')).toBe(true)
    const [first] = await reader.find(2, ['sneede'])
    expect(selected?.box.top).toBeCloseTo(first.box.top, 0)
    await expect(page.locator('[data-selection] > div')).toHaveCount(1)
    expect((await reader.events('selection'))[0].selected?.settled).toBe(false)

    await reader.forget()
    await page.mouse.click(500, 740)
    expect((await reader.next('selection')).selected).toBeNull()
    expect(await reader.events('tap')).toEqual([])
    await page.mouse.click(500, 740)
    expect(await reader.next('tap')).toMatchObject({ zone: 'middle', hand: 'mouse' })
  })

  test('a double click selects the word below it, and one on a highlight opens that twice', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY], { marks: [{ id: 'small', section: 2, start: 0, end: 4, color: 'blue' }] }))
    await reader.forget()
    const word = await reader.at(2, ['sneede'])
    await page.mouse.dblclick(word.x, word.y)
    await reader.next('selection')
    expect((await reader.events('selection')).at(-1)?.selected).toMatchObject({ text: 'sneede', hand: 'mouse', settled: true })

    // Two clicks that are far apart in time are two clicks.
    await reader.send({ type: 'select', passage: null })
    await reader.forget()
    await page.mouse.click(word.x, word.y)
    await page.waitForTimeout(600)
    await page.mouse.click(word.x, word.y)
    expect(await reader.events('tap')).toHaveLength(2)
    expect(await reader.events('selection')).toEqual([])

    await reader.forget()
    const [marked] = await page.locator('[data-highlight="small"] > div').all()
    const { x, y, width, height } = (await marked.boundingBox())!
    await page.mouse.dblclick(x + width / 2, y + height / 2)
    expect(await reader.events('mark')).toHaveLength(2)
    expect(await reader.events('selection')).toEqual([])
  })

  test('a selection goes backwards, over lines and paragraphs, with a line for each paragraph', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    await reader.forget()
    await reader.dragMouse(await reader.at(2, ['gik nu den lille pige']), await reader.at(2, ['skyndte']))

    expect((await reader.next('selection')).selected?.text)
      .toMatch(/^skyndte sig over gaden\.1\nDer gik nu den lille/)
  })

  test('a selection reaches over both pages', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY], { look: TWO }))
    const { pages } = await reader.next('place')
    await reader.forget()
    await reader.dragMouse(await reader.at(2, ['sneede']), { x: 750, y: 300 })
    const { selected } = await reader.next('selection')

    expect(selected?.start).toBeLessThan(pages[0].end.character)
    expect(selected?.end).toBeGreaterThan(pages[1].start.character)
  })

  test('a finger selects the word it rests on, goes on to others, and moves the ends', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const from = await reader.at(2, ['sneede'])
    const to = await reader.at(2, ['sneede', 'begyndte'])
    await reader.forget()
    await reader.finger([{ type: 'down', ...from }, { type: 'wait', ms: 560 }, { type: 'up', ...from }])
    expect((await reader.next('selection')).selected).toMatchObject({ text: 'sneede', hand: 'finger', settled: true })
    expect(await reader.events('tap')).toEqual([])

    const knobAt = async (name: 'start' | 'end') => {
      const box = await page.locator(`[data-handle="${name}"]`).boundingBox()

      return { x: (box?.x ?? 0) + 9, y: (box?.y ?? 0) + 9 }
    }
    const knob = await knobAt('end')
    const way = { x: knob.x + to.x - from.x, y: knob.y + to.y - from.y }
    await reader.finger([{ type: 'down', ...knob }, { type: 'move', ...way }, { type: 'up', ...way }])
    expect((await reader.next('selection')).selected).toMatchObject({ text: 'sneede og det begyndte', settled: true })

    // An end that passes the other one becomes that end.
    const start = await knobAt('start')
    const far = await reader.at(2, ['begyndte at blive', 'aften;'])
    const back = { x: start.x + far.x - from.x + 20, y: start.y + far.y - from.y }
    await reader.finger([{ type: 'down', ...start }, { type: 'move', ...back }, { type: 'up', ...back }])
    expect((await reader.next('selection')).selected?.text).toMatch(/^begyndte at blive mørk aften;$/)
  })

  test('a passage that the app names is selected again, and leaves with its page', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const { selected } = await reader.after('selection', { type: 'select', passage: { section: 2, start: 40, end: 60 } })
    expect(selected?.start).toBeLessThanOrEqual(40)
    expect(selected?.end).toBeGreaterThanOrEqual(60)

    expect((await reader.after('selection', { type: 'turn', by: 1 })).selected).toBeNull()
  })
})

test.describe('marks', () => {
  /** The boxes of a highlight that are drawn, with whether the sheet shows them. */
  const drawn = (reader: Reader, id: string) => reader.page.evaluate(mark => {
    const host = document.querySelector('main')?.getBoundingClientRect() ?? new DOMRect()

    return [...document.querySelectorAll(`[data-highlight="${mark}"] > div`)]
      .map(element => element.getBoundingClientRect())
      .map(({ left, right, top, bottom }) => ({ left, right, top, bottom, seen: left >= host.left && right <= host.right }))
  }, id)

  test('a mark goes on over a page break, and stays inside of both pages', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const { end } = await reader.next('place')
    const mark = { id: 'broken', section: 2, start: end.character - 60, end: end.character + 60, color: 'green' } as const
    await reader.send({ type: 'marks', marks: [mark] })

    const before = await drawn(reader, 'broken')
    const seen = before.filter(box => box.seen)
    expect(seen.length).toBeGreaterThan(0)
    expect(seen.length).toBeLessThan(before.length)
    await reader.turn()
    const after = (await drawn(reader, 'broken')).filter(box => box.seen)
    expect(after.length + seen.length).toBe(before.length)
    const { pages: [{ box }] } = await reader.next('place')
    for (const line of [...seen, ...after]) {
      expect(line.left).toBeGreaterThan(box.left + 20)
      expect(line.right).toBeLessThan(box.left + box.width - 20)
    }
  })

  test('a mark covers its words at every size, and a press opens the smallest one', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY], {
      marks: [
        { id: 'large', section: 2, start: 33, end: 400, color: 'yellow' },
        { id: 'small', section: 2, start: 60, end: 74, color: 'pink' },
      ],
    }))
    for (const size of [18, 26]) {
      await reader.send({ type: 'look', look: { ...LOOK, size } })
      await reader.rest()
      const [word] = await reader.find(2, ['sneede'])
      const [line] = await drawn(reader, 'small')

      expect(line.top).toBeCloseTo(word.box.top, 0)
      expect(line.left).toBeLessThan(word.box.left + word.box.width)
      expect(line.right).toBeGreaterThan(word.box.left)
      await reader.forget()
      await reader.click(2, ['sneede'])
      expect((await reader.next('mark')).mark).toBe('small')
    }
    await reader.forget()
    await reader.click(2, ['kulde'])
    expect(await reader.next('mark')).toMatchObject({ mark: 'large', hand: 'mouse' })
    expect(await reader.events('tap')).toEqual([])
  })

  test('finds are outlined, and new ones take the place of the old', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    await reader.send({ type: 'finds', finds: [{ section: 2, start: 60, end: 66 }, { section: 2, start: 90, end: 96 }] })
    await expect(page.locator('[data-find]')).toHaveCount(2)
    await reader.send({ type: 'finds', finds: [{ section: 2, start: 60, end: 66 }, { section: 2, start: 90, end: 96, chosen: true }] })
    await expect(page.locator('[data-find]')).toHaveCount(1)
    await expect(page.locator('[data-chosen-find]')).toHaveCount(1)
    await reader.send({ type: 'finds', finds: [] })
    await expect(page.locator('[data-find], [data-chosen-find]')).toHaveCount(0)
  })
})

test.describe('links', () => {
  test('a note comes with its words, and other links with where they lead', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, ARABIC], { look: TWO }))
    const { x, y } = await reader.at(2, ['gaden.', '1'])
    await reader.forget()
    await page.mouse.click(x, y)
    const note = await reader.next('note')

    expect(note.label).toBe('1')
    expect(note.content.map(paragraph => paragraph.map(({ text }) => text).join(''))).toEqual([
      'Fortællingen blev trykt i Dansk Folkekalender for 1846. Se også den anden udgave.',
      'Ghita Nørby har læst den op.',
    ])
    expect(note.content[0].find(({ italic }) => italic)?.text).toBe('Dansk Folkekalender')
    expect(note.box.left).toBeLessThan(x)

    await reader.go(note.to)
    expect((await reader.find(2, ['Fortællingen blev']))[0].isInSight).toBe(true)

    await reader.go('start')
    await reader.forget()
    await reader.click(2, ['den arabiske'])
    const inside = await reader.next('link')
    expect(inside).toMatchObject({ to: { section: 7, element: 't3' }, label: 'den arabiske udgave', hand: 'mouse' })
    // The engine itself goes nowhere.
    expect(await reader.events('place')).toEqual([])
    const there = await reader.go(inside.to as { section: number; element: string })
    expect(there.start.section).toBe(7)

    await reader.go(inside.from)
    await reader.forget()
    await reader.click(2, ['udgiveren'])
    expect(await reader.next('link')).toMatchObject({ to: { address: 'https://books.baander.app/svovlstikker?side=2' } })
    expect(page.url()).toMatch(/^http:\/\/127\.0\.0\.1/)
  })

  test('a note that the book does not mark comes with its words, and its chapters and ways back are jumps', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([UNMARKED, ENDNOTES]))
    const say = async (words: readonly string[]) => {
      await reader.forget()
      await page.waitForTimeout(450)
      await reader.click(13, words)
    }
    const wordsOf = async () => (await reader.next('note')).content.map(runs => runs.map(({ text }) => text).join(''))

    await say(['hjemmefra,', '[2]'])
    expect(await wordsOf()).toEqual(['Hendes mor havde sidst brugt dem.'])
    expect(await reader.next('note')).toMatchObject({ label: '2', to: { section: 13 } })
    await say(['meget store.', '3'])
    expect(await wordsOf()).toEqual(['Ove Sprogøe læste det op.'])
    expect((await reader.next('note')).to.section).toBe(14)

    await say(['meget store.', '[2]'])
    expect(await reader.next('link')).toMatchObject({ to: { section: 13, element: 'FNanchor_2_2' } })
    await say(['[1]'])
    expect(await reader.next('link')).toMatchObject({ to: { section: 13, element: 'chapter' } })
    expect(await reader.events('note')).toEqual([])
  })

  test('a finger finds the small number of a note beside it', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const { x, y } = await reader.at(2, ['gaden.', '1'])
    await reader.forget()
    await reader.finger([{ type: 'down', x: x + 11, y: y + 9 }, { type: 'up', x: x + 11, y: y + 9 }])

    expect((await reader.next('note')).hand).toBe('finger')
  })

  test('a link and a note can be pressed in the frame, as a screen reader does it', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, ARABIC]))
    const press = (id: string) => page.evaluate(name => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')
      frame?.contentDocument?.getElementById(name)?.click()
    }, id)

    await reader.forget()
    await press('r1')
    expect((await reader.next('note')).content).toHaveLength(2)
    await press('inside')
    expect(await reader.next('link')).toMatchObject({ to: { section: 7, element: 't3' }, hand: 'keys' })
    // The same link again, and the section still stands in its frame.
    await reader.forget()
    await press('inside')
    expect((await reader.next('link')).to).toEqual({ section: 7, element: 't3' })
    expect((await reader.find(2, ['sneede']))[0].isInSight).toBe(true)
  })

  test('the text of the shown section alone is there for a screen reader, with its links', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, STORY, ARABIC], { at: { section: 2, character: 0 } }))
    // One frame, and nothing of the layers above it.
    await expect(page.locator('main')).toMatchAriaSnapshot(`
      - group "Den lille pige med svovlstikkerne":
        - /children: equal
        - iframe
    `)
    const shown = page.frameLocator('[data-section="2"] iframe')
    await expect(shown.getByRole('heading', { name: 'Den lille pige med svovlstikkerne', level: 1 })).toHaveCount(1)
    await expect(shown.getByRole('link', { name: 'udgiveren på nettet' })).toHaveCount(1)
    await expect(shown.getByRole('link', { name: 'den arabiske udgave' })).toHaveCount(1)
    await expect(shown.getByRole('img', { name: 'Huset og træet' })).toHaveCount(1)
    expect(await shown.locator('html').getAttribute('lang')).toBe('da')
    // The sections beside it are laid out, but hidden from everybody.
    await expect(page.locator('[data-section="7"]')).toBeHidden()
    await expect(page.locator('[data-section="1"]')).toBeHidden()
    await expect(page.locator('[data-section="2"] iframe')).toHaveAttribute('title', 'Kapitel 2')
  })

  test('a page that a screen reader has scrolled to becomes the page in sight', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const { end } = await reader.next('place')
    const place = await reader.after('place', async () => {
      await page.evaluate(() => {
        const frame = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')
        frame?.contentWindow?.scrollTo((frame?.clientWidth ?? 0) - 90, 0)
      })
    })

    expect(place.start).toEqual(end)
    expect(await page.evaluate(() => {
      const frame = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')

      return (frame?.contentWindow?.scrollX ?? 0) - (frame?.clientWidth ?? 0)
    })).toBe(0)
  })
})

test.describe('turning by hand', () => {
  test('a swipe turns after a fifth of the width, and goes back before that', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, STORY]))
    await reader.forget()
    await reader.finger([
      { type: 'down', x: 600, y: 400 },
      { type: 'move', x: 520, y: 400 },
      { type: 'wait', ms: 200 },
      { type: 'move', x: 519, y: 400 },
      { type: 'up', x: 519, y: 400 },
    ])
    await reader.rest()
    expect(await reader.events('place')).toEqual([])

    await reader.swipe(700, 400)
    expect((await reader.next('place')).start).toEqual({ section: 2, character: 0 })
    await reader.rest()
    await reader.forget()
    await reader.swipe(300, 700)
    expect((await reader.next('place')).start.section).toBe(1)
    await reader.rest()
    await reader.after('edge', () => reader.swipe(300, 700))
  })

  test('the pages follow the finger', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const [before] = await reader.find(2, ['sneede'])
    await reader.finger([{ type: 'down', x: 600, y: 400 }, { type: 'move', x: 500, y: 402 }, { type: 'move', x: 470, y: 402 }])
    const [after] = await reader.find(2, ['sneede'])

    expect(before.box.left - after.box.left).toBeCloseTo(130, 0)
  })

  test('a swipe to the right turns on in a book from right to left', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([ARABIC, STORY], { rightToLeft: true, language: 'ar', look: { ...LOOK, size: 26 } }))
    const { end } = await reader.next('place')

    expect((await reader.after('place', () => reader.swipe(300, 700))).start).toEqual(end)
  })

  test('a tap says where it lies', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    for (const [x, zone] of [[20, 'left'], [500, 'middle'], [980, 'right']] as const) {
      await reader.forget()
      await reader.finger([{ type: 'down', x, y: 745 }, { type: 'up', x, y: 745 }])
      expect(await reader.next('tap')).toMatchObject({ zone, hand: 'finger' })
    }
  })

  test('the wheel turns one page for a notch, and for a swipe on a touchpad', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const turns = async (deltas: readonly number[], ms: number) => {
      await reader.go('start')
      await reader.forget()
      await page.evaluate(async ({ deltas: all, ms: gap }) => {
        for (const deltaY of all) {
          document.querySelector('main')?.dispatchEvent(new WheelEvent('wheel', { deltaY, cancelable: true }))
          await new Promise(resolve => setTimeout(resolve, gap))
        }
      }, { deltas, ms })
      await reader.rest()

      return (await reader.events('place')).length
    }

    expect(await turns([120], 0)).toBe(1)
    expect(await turns([120, 120], 160)).toBe(2)
    expect(await turns([4, 12, 30, 40, 40, 34, 28, 20, 14, 9, 5, 2, 1], 12)).toBe(1)
  })
})

test.describe('keys', () => {
  test('keys turn, jump, and hand on what the pages have no use for', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, STORY]))
    await reader.send({ type: 'focus' })
    const press = async (key: string) => {
      const place = await reader.after('place', () => page.keyboard.press(key))
      await reader.rest()

      return place
    }

    expect((await press('ArrowRight')).start).toEqual({ section: 2, character: 0 })
    const second = await press('Space')
    expect(second.start.character).toBeGreaterThan(0)
    expect((await press('PageDown')).start).toEqual(second.end)
    expect((await press('PageUp')).start).toEqual(second.start)
    expect((await press('ArrowUp')).start).toEqual({ section: 2, character: 0 })
    expect((await press('ArrowLeft')).start.section).toBe(1)
    expect(await press('End')).toMatchObject({ by: 'jump', share: { end: expect.closeTo(1, 3) } })
    expect((await press('Home')).start).toEqual({ section: 1, character: 0 })

    await reader.forget()
    await page.keyboard.press('b')
    await page.keyboard.press('Control+k')
    expect((await reader.events('key')).map(({ key, control }) => [key, control])).toEqual([['b', false], ['k', true]])
  })

  test('the word cursor selects, crosses the end of the page, and presses links', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY, ARABIC], { at: { section: 2, element: 'r1' } }))
    const first = await reader.next('place')
    await reader.send({ type: 'focus' })
    const press = (key: string) => reader.after('cursor', () => page.keyboard.press(key))

    expect(await press('Enter')).toMatchObject({ word: 'Den', selected: 0 })
    expect((await press('ArrowRight')).word).toBe('lille')
    expect((await press('End')).word).toBe('svovlstikkerne')
    expect((await press('Home')).word).toBe('Den')
    expect((await press('ArrowDown')).word).toBe('Det')
    expect(await press('Shift+ArrowRight')).toMatchObject({ word: 'var', selected: 2 })
    expect((await reader.next('selection')).selected).toMatchObject({ text: 'Det var', hand: 'keys', asked: false })
    expect((await reader.after('selection', () => page.keyboard.press('Enter'))).selected?.asked).toBe(true)
    expect((await reader.after('selection', () => page.keyboard.press('Escape'))).selected).toBeNull()
    await expect(page.locator('[data-cursor]')).toHaveCount(1)

    // On to the last word of the page, and over its end.
    await reader.send({ type: 'select', passage: { section: 2, start: first.end.character - 6, end: first.end.character - 1 } })
    let shown = first
    for (let step = 0; step < 8 && shown.start.character === first.start.character; step++) {
      await press('Shift+ArrowRight')
      shown = (await reader.events('place')).at(-1) ?? shown
    }
    expect(shown.start).toEqual(first.end)
    const { selected } = await reader.next('selection')
    expect(selected?.start).toBeLessThan(first.end.character)
    expect(selected?.end).toBeGreaterThan(first.end.character)

    await page.keyboard.press('Escape')
    await page.keyboard.press('Escape')
    await expect(page.locator('[data-cursor]')).toHaveCount(0)
  })

  test('Enter opens the note under the word cursor', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    await reader.send({ type: 'focus' })
    await page.keyboard.press('Enter')
    for (let step = 0; step < 100; step++) {
      const { word } = await reader.after('cursor', () => page.keyboard.press('ArrowRight'))
      if (word === '1') break
    }

    expect(await reader.after('note', () => page.keyboard.press('Enter'))).toMatchObject({ label: '1', hand: 'keys' })
  })

  test('the arrows lead the word cursor the way they point in vertical text', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([VERTICAL], { rightToLeft: true, language: 'ja' }))
    await reader.send({ type: 'focus' })
    const cursorAfter = async (key: string) => {
      await reader.after('cursor', () => page.keyboard.press(key))
      const box = await page.locator('[data-cursor]').first().boundingBox()

      return { x: box?.x ?? 0, y: box?.y ?? 0 }
    }
    await cursorAfter('Enter')
    const line = await cursorAfter('ArrowLeft')
    const below = await cursorAfter('ArrowDown')
    expect(below.y).toBeGreaterThan(line.y)
    expect(below.x).toBeCloseTo(line.x, -1)
    const next = await cursorAfter('ArrowLeft')
    expect(next.x).toBeLessThan(line.x)
  })
})
