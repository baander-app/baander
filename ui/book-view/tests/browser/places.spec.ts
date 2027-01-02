import { test } from '@playwright/test'
import { comesBefore, expect, Reader } from './reader.ts'
import { ARABIC, book, LONG, LOOK, PLATE, STORY, VERTICAL, WILD } from './sample.ts'

/** Words that stand once in the story. */
const WORDS = ['med svovlstikkerne', 'udgiveren', 'Huset,', 'København', 'Emoji', 'Ghita']

test('a place shows the same words at every size of the text', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([PLATE, STORY, WILD], { at: { section: 2, character: 0 } }))
  // The characters by the rule of the server, from the document alone.
  const text = await page.evaluate(() => {
    const body = document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')?.contentDocument?.body
    const copy = body?.cloneNode(true) as HTMLElement
    for (const picture of copy.querySelectorAll('img, svg, math')) picture.replaceWith('\uFFFC')

    return (copy.textContent ?? '').replace(/[\t\n\f\r ]+/g, ' ').trimStart()
  })

  for (const word of WORDS) {
    const character = [...text.slice(0, text.indexOf(word))].length
    await reader.go('start')
    for (const size of [13, 32, 18]) {
      await reader.send({ type: 'look', look: { ...LOOK, size } })
      await reader.rest()
      const { start, end } = size === 13 ? await reader.go({ section: 2, character }) : await reader.next('place')

      expect((await reader.find(2, [word]))[0].isInSight, `${word} at ${size} px`).toBe(true)
      expect(comesBefore({ section: 2, character }, start)).toBe(false)
      expect(comesBefore({ section: 2, character }, end)).toBe(true)
    }
  }
})

test('says which words stand beside a place', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([STORY]))

  const { around } = await reader.go({ section: 2, element: 'prices' })
  expect(around.before + around.after).toContain((await reader.next('place')).around.after)
  await reader.send({ type: 'look', look: { ...LOOK, size: 60 } })
  await reader.rest()
  // Another size begins the page at other words, and these are the ones beside its place.
  const larger = await reader.next('place')
  const letters = (text: string) => text.replaceAll(/\s/g, '')
  expect(letters(larger.around.after).startsWith(letters(larger.pages[0].text).slice(0, 12))).toBe(true)
  expect(larger.pages[0].text).toContain('Priser på')
})

test('names the chapter that a jump led to, also on the second page, until the next turn', async ({ page }) => {
  const reader = new Reader(page)
  const command = book([STORY, WILD], { look: { ...LOOK, pages: 'two' }, at: 'start' })
  await page.setViewportSize({ width: 1000, height: 760 })
  await reader.open(command)
  const { pages: [, second] } = await reader.next('place')
  const chapters = [{ title: 'Først', place: { section: 2, character: 0 } }, { title: 'Så', place: { section: 2, character: second.start.character + 40 } }]
  await reader.open({ ...command, chapters })
  expect((await reader.next('place')).chapter).toBe(0)
  const there = await reader.go(chapters[1].place)
  expect(there).toMatchObject({ start: { section: 2, character: 0 }, held: chapters[1].place, chapter: 1 })

  await reader.turn()
  expect((await reader.turn(-1)).chapter).toBe(0)
})

for (const pages of ['one', 'two'] as const) {
  test(`turning shows every character once, with ${pages} in sight`, async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, STORY, WILD], { look: { ...LOOK, pages } }))
    let last = await reader.next('place')
    const starts = [last.start]

    for (;;) {
      await reader.forget()
      await reader.send({ type: 'turn', by: 1 })
      await reader.rest()
      if ((await reader.events('edge')).length > 0) break
      const next = await reader.next('place')
      const length = { 1: PLATE.length, 2: STORY.length, 3: WILD.length }[last.end.section]
      if (next.start.section === last.end.section) expect(next.start).toEqual(last.end)
      else {
        expect(next.start).toEqual({ section: last.end.section + 1, character: 0 })
        // The end of a section is its length: what the server counts, but for a space at the end.
        expect(Math.abs(last.end.character - (length ?? 0))).toBeLessThanOrEqual(1)
      }
      expect(next.by).toBe('turn')
      expect(next.pages[0].text.replace(/\s+/g, '')).toContain(next.around.after.replace(/[\s\uFFFC]+/g, '').slice(0, 5))
      next.pages.slice(1).forEach((shown, index) => expect(shown.start).toEqual(next.pages[index].end))
      starts.push(next.start)
      last = next
    }
    expect(last.share.end).toBeCloseTo(1, 3)
    expect(starts.length).toBeGreaterThan(5)

    for (const start of starts.toReversed().slice(1)) expect((await reader.turn(-1)).start).toEqual(start)
    await reader.after('edge', { type: 'turn', by: -1 })
    expect((await reader.next('edge')).side).toBe('start')
  })
}

test('a section begins on a new sheet, and a picture has a whole one', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([PLATE, STORY], { look: { ...LOOK, pages: 'two' } }))

  expect((await reader.next('place')).pages).toHaveLength(1)
  const plate = await page.evaluate(() => {
    const frame = document.querySelector<HTMLIFrameElement>('[data-section="1"] iframe')
    const box = frame?.contentDocument?.querySelector('img')?.getBoundingClientRect()

    return { left: 0, width: 0, height: 0, ...box?.toJSON(), sheet: frame?.clientWidth ?? 0, window: frame?.clientHeight ?? 0 }
  })
  expect(plate.left + plate.width / 2).toBeCloseTo(plate.sheet / 2, -1)
  expect(plate.height).toBeGreaterThan(plate.window * 0.8)
  expect(plate.width / plate.height).toBeCloseTo(0.75, 1)

  // A box of the publisher around the picture draws nothing beside it, and the page keeps its color.
  const colors = await page.evaluate(() => {
    const inside = document.querySelector<HTMLIFrameElement>('[data-section="1"] iframe')!.contentDocument!

    return { box: getComputedStyle(inside.querySelector('.plate')!).backgroundColor, page: inside.body.style.background }
  })
  expect(colors).toEqual({ box: 'rgba(0, 0, 0, 0)', page: '' })

  const story = await reader.turn()
  expect(story.start).toEqual({ section: 2, character: 0 })
  expect(story.pages.map(({ box }) => Math.round(box.left))).toEqual([0, 500])
})

test('a jump leads to an element, a share, the start and the end', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([PLATE, STORY, ARABIC]))

  await reader.go({ section: 2, element: 'prices' })
  expect((await reader.find(2, ['Priser på'])).every(({ isInSight }) => isInSight)).toBe(true)

  const half = await reader.go({ share: 0.5 })
  expect(half.by).toBe('jump')
  expect(half.share.start).toBeLessThanOrEqual(0.5)
  expect(half.share.end).toBeGreaterThan(0.5)

  const end = await reader.go('end')
  expect(end.share.end).toBeCloseTo(1, 3)
  expect(end.chapter).toBe(2)
  expect((await reader.go('start')).start).toEqual({ section: 1, character: 0 })
})

test('a window of another size keeps the words, also after several changes', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([STORY], { look: { ...LOOK, pages: 'fitting' } }))
  const { start } = await reader.go({ section: 2, character: 1800 })

  for (const [width, height] of [[390, 700], [1400, 900], [700, 500], [1000, 760]]) {
    await reader.after('place', () => page.setViewportSize({ width, height }))
    await reader.rest()
    const place = await reader.next('place')

    expect(place.pages).toHaveLength(width >= 880 ? 2 : 1)
    expect(place.start.character).toBeLessThanOrEqual(1800)
    expect(place.end.character).toBeGreaterThan(1800)
    // Where a bookmark has to stand that is still there in the next size.
    expect(place.held).toEqual({ section: 2, character: 1800 })
  }
  expect((await reader.next('place')).start).toEqual(start)
})

test('vertical text shows one page at a time and leads to the left', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([VERTICAL, STORY], { rightToLeft: true, language: 'ja', look: { ...LOOK, pages: 'two', size: 26 } }))
  const first = await reader.next('place')

  expect(first.pages).toHaveLength(1)
  const second = await reader.after('place', { type: 'key', key: 'ArrowLeft', shift: false })
  expect(second.start).toEqual(first.end)
  // It stands there at once, without a movement.
  expect(await page.evaluate(() => {
    const frame = document.querySelector<HTMLIFrameElement>('[data-section="6"] iframe')

    return (frame?.contentWindow?.scrollY ?? 0) / (frame?.clientHeight ?? 1)
  })).toBe(1)
  expect((await reader.after('place', { type: 'key', key: 'ArrowRight', shift: false })).start).toEqual(first.start)
})

test('a book from right to left has its first page at the right', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([ARABIC, STORY], { rightToLeft: true, language: 'ar', look: { ...LOOK, pages: 'two', size: 22 } }))
  const first = await reader.next('place')

  expect(first.pages.map(({ box }) => box.left)).toEqual([500, 0])
  const [title] = await reader.find(7, ['بائعة'])
  expect(title.isInSight).toBe(true)
  expect(title.box.left).toBeGreaterThan(500)
  const next = await reader.after('place', { type: 'key', key: 'ArrowLeft', shift: false })
  expect(next.start).toEqual(first.end)
})

for (const flow of ['pages', 'scroll'] as const) {
  test(`a view that gets its size later says no place before, with ${flow}`, async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const { start } = await reader.go({ section: 2, character: 900 })
    await page.evaluate(sent => {
      const main = document.querySelector('main') as HTMLElement
      window.view.close()
      main.style.height = '0'
      window.view = new window.engine.BookView(main, event => window.events.push(event))
      window.events.length = 0
      window.view.send(sent)
    }, book([STORY], { at: { section: 2, character: 900 }, look: { ...LOOK, flow } }))
    await page.waitForFunction(() => document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')?.contentDocument?.readyState === 'complete')
    await reader.rest()
    expect(await reader.events('place')).toEqual([])

    await page.evaluate(() => { (document.querySelector('main') as HTMLElement).style.height = '' })
    const place = await reader.next('place')
    expect(place.by).toBe('open')
    expect(comesBefore({ section: 2, character: 900 }, place.start)).toBe(false)
    expect(comesBefore({ section: 2, character: 900 }, place.end)).toBe(true)
    if (flow === 'pages') expect(place.start).toEqual(start)
  })
}

test('a section of 300,000 characters is there within a second', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([STORY, LONG]))
  const open = () => page.evaluate(async sent => {
    const main = document.querySelector('main') as HTMLElement
    window.view.close()
    const { BookView } = window.engine
    window.view = new BookView(main, event => window.events.push(event))
    window.events.length = 0
    const begun = performance.now()
    window.view.send(sent)
    while (!window.events.some(({ type }) => type === 'place')) await new Promise(resolve => setTimeout(resolve, 4))

    return performance.now() - begun
  }, book([STORY, LONG], { at: { section: 8, character: 150_000 } }))

  // The best of three, since the computer may do something else meanwhile.
  expect(Math.min(await open(), await open(), await open())).toBeLessThan(1000)
  const { start, end } = await reader.next('place')
  expect(start.character).toBeLessThanOrEqual(150_000)
  expect(end.character).toBeGreaterThan(150_000)
})
