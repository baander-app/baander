import { test, type Page } from '@playwright/test'
import { expect, Reader } from './reader.ts'
import { book, LOOK, PICTURE_LEFT, PLATE, STORY, WILD } from './sample.ts'

const PHONE = { width: 390, height: 844 }
const MIDDLE = { x: 195, y: 420 }

interface Seen {
  left: number
  top: number
  width: number
  height: number
}

/** Where an element of a section stands in the window, as large as it is seen. */
const seen = (page: Page, section: number, selector: string): Promise<Seen> => page.evaluate(([number, name]) => {
  const frame = document.querySelector<HTMLIFrameElement>(`[data-section="${number}"] iframe`)!
  const outer = frame.getBoundingClientRect()
  const scale = outer.width / frame.clientWidth
  // A table that goes on over pages has a box on each of them.
  const boxes = [...frame.contentDocument!.querySelector(name)!.getClientRects()]
  const { left, top, width, height } = boxes.find(box => box.left >= -1 && box.left < frame.clientWidth) ?? boxes[0]

  return { left: outer.left + left * scale, top: outer.top + top * scale, width: width * scale, height: height * scale }
}, [String(section), selector] as const)

const middle = ({ left, top, width, height }: Seen) => ({ x: left + width / 2, y: top + height / 2 })

/** Turns until an element is in sight, and says where it stands. */
async function reach(reader: Reader, page: Page, section: number, selector: string): Promise<Seen> {
  const { height } = page.viewportSize()!
  for (let turn = 0; turn < 12; turn++) {
    const box = await seen(page, section, selector)
    const sheet = await reader.sheet(section)
    if (box.left >= sheet.x - 1 && box.left < sheet.x + sheet.width && box.top >= 0 && box.top + Math.min(box.height, 120) < height) return box
    await reader.turn()
    await reader.rest()
  }
  throw new Error(`${selector} never came into sight`)
}

async function tap(reader: Reader, at: { x: number; y: number }) {
  await reader.finger([{ type: 'down', ...at }, { type: 'up', ...at }])
}

/** Sent together, so that a busy computer does not part the two taps. */
async function doubleTap(reader: Reader, at: { x: number; y: number }) {
  await reader.finger([{ type: 'down', ...at }, { type: 'up', ...at }, { type: 'down', ...at }, { type: 'up', ...at }])
}

/** Two fingers that move apart from a point. */
async function pinch(page: Page, { x, y }: { x: number; y: number }, from: number, to: number) {
  await page.evaluate(async ([centre, down, above, below]) => {
    const host = document.querySelector('main')!
    const layer = host.querySelector('[data-layer]')!
    host.setPointerCapture = () => undefined
    const say = (type: string, pointerId: number, clientX: number) => layer.dispatchEvent(new PointerEvent(type, {
      pointerId, clientX, clientY: down, pointerType: 'touch', bubbles: true, cancelable: true, isPrimary: pointerId === 11,
    }))
    say('pointerdown', 11, centre - above)
    say('pointerdown', 12, centre + above)
    for (let step = 1; step <= 5; step++) {
      const away = above + (below - above) * step / 5
      say('pointermove', 11, centre - away)
      say('pointermove', 12, centre + away)
      await new Promise(requestAnimationFrame)
    }
    say('pointerup', 12, centre + below)
    say('pointerup', 11, centre - below)
  }, [x, y, from, to] as const)
}

test.describe('on a phone', () => {
  test.use({ viewport: PHONE })

  test('a tap enlarges a picture to the width of the reader, and a tap, Escape and a turn lead back', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY], { enlarges: true }))
    const small = await reach(reader, page, 2, 'figure img')
    await reader.forget()
    await tap(reader, middle(small))
    expect(await reader.next('enlarged')).toEqual({ type: 'enlarged', part: 'picture' })
    await expect.poll(async () => (await seen(page, 2, 'figure img')).width).toBeCloseTo(PHONE.width, -1)
    const { left } = await seen(page, 2, 'figure img')
    expect(Math.abs(left)).toBeLessThan(3)

    await tap(reader, MIDDLE)
    await expect.poll(async () => (await seen(page, 2, 'figure img')).width).toBeCloseTo(small.width, 0)
    expect((await reader.events('enlarged')).map(({ part }) => part)).toEqual(['picture', null])
    expect(await reader.events('tap')).toEqual([])
    // Nothing of this is a place where somebody reads.
    expect(await reader.events('place')).toEqual([])

    await page.waitForTimeout(400)
    await tap(reader, middle(small))
    await reader.send({ type: 'key', key: 'Escape', shift: false })
    expect((await reader.events('enlarged')).at(-1)).toMatchObject({ part: null })
    await page.waitForTimeout(400)
    await tap(reader, middle(small))
    await reader.turn()
    expect((await reader.events('enlarged')).at(-1)).toMatchObject({ part: null })
  })

  test('a table that was made narrower has its own width, moves with the finger and keeps its marks', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([WILD], { enlarges: true }))
    const narrow = await reach(reader, page, 3, 'table')
    expect(narrow.width).toBeLessThan(PHONE.width)
    // How much narrower it was made depends on the browser and its fonts.
    const shrunk = await page.evaluate(() => (
      Number(document.querySelector<HTMLIFrameElement>('[data-section="3"] iframe')!.contentDocument!.querySelector('table')!.style.zoom)
    ))
    await reader.forget()
    await tap(reader, { x: narrow.left + narrow.width / 2, y: narrow.top + 20 })
    if (1 / shrunk < 1.1) {
      // Its own width is hardly more, which is no reason to keep the tap from the app.
      expect(await reader.next('tap')).toMatchObject({ zone: 'middle' })
      return
    }
    expect(await reader.next('enlarged')).toMatchObject({ part: 'table' })
    await expect.poll(async () => (await seen(page, 3, 'table')).width * shrunk).toBeCloseTo(narrow.width, -1)
    await reader.rest()

    const before = await seen(page, 3, 'table')
    await reader.finger([{ type: 'down', ...MIDDLE }, { type: 'move', x: 155, y: 420 }, { type: 'move', x: 115, y: 420 }, { type: 'up', x: 115, y: 420 }])
    const after = await seen(page, 3, 'table')
    expect(before.left - after.left).toBeGreaterThan(10)
    expect(await reader.events('place')).toEqual([])
    expect((await reader.events('enlarged')).at(-1)).toMatchObject({ part: 'table' })
  })

  test('a cover leaves a tap to the app, turns at its edge, and is enlarged by a double tap', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, STORY], { enlarges: true }))
    await reader.forget()
    await tap(reader, MIDDLE)
    expect(await reader.next('tap')).toMatchObject({ zone: 'middle', hand: 'finger' })
    await page.waitForTimeout(400)
    await tap(reader, { x: 380, y: 420 })
    expect((await reader.events('tap')).at(-1)).toMatchObject({ zone: 'right' })
    expect(await reader.events('enlarged')).toEqual([])

    await page.waitForTimeout(400)
    const whole = await seen(page, 1, 'img')
    await doubleTap(reader, MIDDLE)
    expect(await reader.next('enlarged')).toMatchObject({ part: 'picture' })
    await expect.poll(async () => (await seen(page, 1, 'img')).width / whole.width).toBeCloseTo(2.5, 1)
    // Two quick taps lead back once, and the second one is no press on the page.
    await page.waitForTimeout(400)
    await reader.forget()
    await doubleTap(reader, MIDDLE)
    expect((await reader.events('enlarged')).map(({ part }) => part)).toEqual([null])
    expect(await reader.events('tap')).toEqual([])
  })

  test('two fingers enlarge a fixed page around what lies between them, up to four times', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PICTURE_LEFT], { enlarges: true }))
    const whole = await seen(page, 4, '.line')
    const at = { x: 150, y: whole.top + whole.height / 2 }
    const share = (at.x - whole.left) / whole.width
    await reader.forget()
    await pinch(page, at, 30, 75)
    expect(await reader.next('enlarged')).toMatchObject({ part: 'page' })
    const larger = await seen(page, 4, '.line')
    expect(larger.width / whole.width).toBeCloseTo(2.5, 1)
    expect((at.x - larger.left) / larger.width).toBeCloseTo(share, 1)

    await pinch(page, at, 20, 140)
    expect((await seen(page, 4, '.line')).width / whole.width).toBeCloseTo(4, 1)
    await pinch(page, at, 120, 20)
    await expect.poll(async () => (await seen(page, 4, '.line')).width).toBeCloseTo(whole.width, 0)
    expect((await reader.events('enlarged')).at(-1)).toMatchObject({ part: null })
  })

  test('two quick taps at an edge turn twice, also where a double tap enlarges', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, PLATE, PLATE, STORY], { enlarges: true }))
    await reader.forget()
    await doubleTap(reader, { x: 380, y: 420 })
    expect((await reader.events('tap')).map(({ zone }) => zone)).toEqual(['right', 'right'])
    expect(await reader.events('enlarged')).toEqual([])
  })

  test('Down leads on from an enlarged picture, which has its own size then', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([PLATE, STORY], { enlarges: true }))
    await doubleTap(reader, MIDDLE)
    expect(await reader.next('enlarged')).toMatchObject({ part: 'picture' })
    await reader.send({ type: 'key', key: 'ArrowDown', shift: false })
    await expect.poll(async () => (await reader.events('enlarged')).at(-1)).toMatchObject({ part: null })
  })

  test('without the field a picture is a part of the page like any other', async ({ page }) => {
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const picture = await reach(reader, page, 2, 'figure img')
    await reader.forget()
    await tap(reader, middle(picture))
    expect(await reader.next('tap')).toMatchObject({ zone: 'middle' })
    await pinch(page, MIDDLE, 30, 90)
    expect(await reader.events('enlarged')).toEqual([])
  })
})

test('a picture is enlarged no further than the window is high, and then by a double click or the wheel', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 700 })
  const reader = new Reader(page)
  await reader.open(book([STORY], { enlarges: true }))
  const small = await reach(reader, page, 2, 'figure img')
  await page.mouse.click(middle(small).x, middle(small).y)
  expect(await reader.next('enlarged')).toMatchObject({ part: 'picture' })
  await expect.poll(async () => (await seen(page, 2, 'figure img')).height).toBeCloseTo(700, -1)
  await page.waitForTimeout(200)
  const large = await seen(page, 2, 'figure img')
  expect(large.top).toBeGreaterThan(-2)
  expect(large.top + large.height).toBeLessThan(702)
  expect(large.left).toBeGreaterThan(-1)
  expect(large.left + large.width).toBeLessThan(1441)
  await page.keyboard.down('Control')
  await page.mouse.wheel(0, -60)
  await page.keyboard.up('Control')
  expect((await seen(page, 2, 'figure img')).height).toBeGreaterThan(800)
  await reader.send({ type: 'key', key: 'Escape', shift: false })

  // In a low window it is nearly as high as the window already.
  await page.setViewportSize({ width: 1440, height: 470 })
  await reader.after('place', { type: 'look', look: { ...LOOK, size: 24, margins: 'narrow' } })
  await reader.go('start')
  const low = await reach(reader, page, 2, 'figure img')
  await page.waitForTimeout(500)
  await reader.forget()
  await page.mouse.click(middle(low).x, middle(low).y)
  expect(await reader.next('tap')).toMatchObject({ zone: 'middle' })
  await page.waitForTimeout(500)
  await page.mouse.dblclick(middle(low).x, middle(low).y)
  expect(await reader.next('enlarged')).toMatchObject({ part: 'picture' })
  await expect.poll(async () => (await seen(page, 2, 'figure img')).width / low.width).toBeCloseTo(2.5, 1)
})

test('a touchpad enlarges in many small steps', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([STORY], { enlarges: true }))
  const small = await reach(reader, page, 2, 'figure img')
  await page.mouse.move(middle(small).x, middle(small).y)
  await page.keyboard.down('Control')
  for (let step = 0; step < 30; step++) await page.mouse.wheel(0, -4)
  await page.keyboard.up('Control')
  await expect.poll(async () => (await seen(page, 2, 'figure img')).width / small.width).toBeGreaterThan(1.3)
  expect((await reader.events('enlarged')).map(({ part }) => part)).toEqual(['picture'])
})

test('the wheel with Ctrl enlarges a picture under the mouse in scrolling text, too', async ({ page }) => {
  const reader = new Reader(page)
  await reader.open(book([STORY], { enlarges: true, look: { ...LOOK, flow: 'scroll' } }))
  const small = await reach(reader, page, 2, 'figure img')
  const at = middle(small)
  await page.mouse.move(at.x, at.y)
  await page.keyboard.down('Control')
  await page.mouse.wheel(0, -240)
  await page.keyboard.up('Control')
  expect(await reader.next('enlarged')).toMatchObject({ part: 'picture' })
  expect((await seen(page, 2, 'figure img')).width / small.width).toBeCloseTo(2, 1)
  await page.mouse.click(at.x, at.y)
  await expect.poll(async () => (await seen(page, 2, 'figure img')).width).toBeCloseTo(small.width, 0)
})
