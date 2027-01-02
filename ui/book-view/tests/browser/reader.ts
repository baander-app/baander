import { expect, type Page } from '@playwright/test'
import type { BookCommand, BookCommandOf, BookEvent, BookEventOf, Box, Place } from '../../src/messages.ts'

/** What a browser shows of a word: where it stands on the page, and whether the sheet shows that part of it. */
export interface SeenWord {
  readonly word: string
  readonly box: Box
  readonly isInSight: boolean
}

/** Drives the engine through its messages, and looks at the frames without it. */
export class Reader {
  readonly page: Page

  constructor(page: Page) {
    this.page = page
  }

  async open(command: BookCommandOf<'open'>): Promise<void> {
    await this.page.goto('/')
    await this.send(command)
    await this.next('place')
    await this.rest()
  }

  async send(command: BookCommand): Promise<void> {
    await this.page.evaluate(sent => window.send(sent), command)
  }

  /** Keeps a file of the book back until the answer is called. */
  async hold(file: string): Promise<() => void> {
    let release = () => {}
    const released = new Promise<void>(resolve => { release = resolve })
    await this.page.route(`**/signature/${file}`, async route => {
      await released
      await route.continue()
    })

    return release
  }

  /** The box of a section's sheet on the page. */
  async sheet(section: number): Promise<{ x: number; y: number; width: number; height: number }> {
    const box = await this.page.locator(`[data-section="${section}"]`).boundingBox()
    if (!box) throw new Error(`Section ${section} has no sheet`)

    return box
  }

  /** Forgets what has happened, sends a command and waits for the event that it leads to. */
  async after<Type extends BookEvent['type']>(type: Type, act: BookCommand | (() => Promise<void>)): Promise<BookEventOf<Type>> {
    await this.forget()
    if (typeof act === 'function') await act()
    else await this.send(act)

    return this.next(type)
  }

  async forget(): Promise<void> {
    await this.page.evaluate(() => { window.events.length = 0 })
  }

  async events<Type extends BookEvent['type']>(type: Type): Promise<BookEventOf<Type>[]> {
    const events = await this.page.evaluate(() => window.events)

    return events.filter((event): event is BookEventOf<Type> => event.type === type)
  }

  /** The last event of a type, once there is one. */
  async next<Type extends BookEvent['type']>(type: Type): Promise<BookEventOf<Type>> {
    await this.page.waitForFunction(name => window.events.some(event => event.type === name), type)

    return (await this.events(type)).at(-1) as BookEventOf<Type>
  }

  /** Lets a movement and the layout ahead come to an end. A slow computer draws the last frame of a movement much later. */
  async rest(): Promise<void> {
    await this.page.evaluate(async () => {
      const frame = () => new Promise(resolve => requestAnimationFrame(resolve))
      const places = () => [...document.querySelectorAll<HTMLElement>('[data-section]')].map(sheet => {
        // Firefox lets nobody look into the page that it shows for an error.
        const inside = sheet.querySelector('iframe')?.contentDocument?.defaultView

        return [sheet.style.cssText, inside?.scrollX, inside?.scrollY].join()
      }).join()
      await new Promise(resolve => setTimeout(resolve, 220))
      let before: string
      do {
        before = places()
        await frame()
      } while (places() !== before)
    })
  }

  async turn(by: 1 | -1 = 1): Promise<BookEventOf<'place'>> {
    const place = await this.after('place', { type: 'turn', by })
    await this.rest()

    return place
  }

  async go(to: BookCommandOf<'go'>['to']): Promise<BookEventOf<'place'>> {
    const place = await this.after('place', { type: 'go', to })
    await this.rest()

    return place
  }

  /**
   * Finds words in the frame of a section by the text of the document alone, without the engine's own count.
   *
   * @param words each is looked for behind the one before it
   */
  async find(section: number, words: readonly string[]): Promise<SeenWord[]> {
    return this.page.evaluate(({ section: number, words: wanted }) => {
      const sheet = document.querySelector<HTMLElement>(`[data-section="${number}"]`)
      const frame = sheet?.querySelector('iframe')
      const inside = frame?.contentDocument
      if (!sheet || !frame || !inside) throw new Error(`Section ${number} has no frame`)
      const scale = frame.getBoundingClientRect().width / frame.clientWidth
      const cut = sheet.getBoundingClientRect()
      const host = document.querySelector('main')?.getBoundingClientRect() ?? cut
      const walker = inside.createTreeWalker(inside.body, NodeFilter.SHOW_TEXT)
      let from = 0

      return wanted.map(word => {
        let node = walker.currentNode
        for (;;) {
          const at = node.nodeType === Node.TEXT_NODE ? (node as Text).data.indexOf(word, from) : -1
          if (at !== -1) {
            from = at + word.length
            const range = inside.createRange()
            range.setStart(node, at)
            range.setEnd(node, at + word.length)
            const rect = range.getClientRects()[0] ?? new DOMRect()
            const origin = frame.getBoundingClientRect()
            const box = {
              left: origin.left + rect.left * scale - host.left,
              top: origin.top + rect.top * scale - host.top,
              width: rect.width * scale,
              height: rect.height * scale,
            }
            const isInSight = getComputedStyle(sheet).visibility === 'visible'
              && box.width > 0
              && box.left >= Math.max(cut.left, host.left) - host.left - 1
              && box.left + box.width <= Math.min(cut.right, host.right) - host.left + 1
              && box.top >= Math.max(cut.top, host.top) - host.top - 1
              && box.top + box.height <= Math.min(cut.bottom, host.bottom) - host.top + 1

            return { word, box, isInSight }
          }
          const next = walker.nextNode()
          if (!next) throw new Error(`"${word}" is not in section ${number}`)
          node = next
          from = 0
        }
      })
    }, { section, words })
  }

  /** The middle of a word on the page. */
  async at(section: number, words: readonly string[]): Promise<{ x: number; y: number }> {
    const found = await this.find(section, words)
    const word = found[found.length - 1]
    if (!word.isInSight) throw new Error(`"${word.word}" is out of sight`)

    return { x: word.box.left + word.box.width / 2, y: word.box.top + word.box.height / 2 }
  }

  async click(section: number, words: readonly string[]): Promise<void> {
    const { x, y } = await this.at(section, words)
    await this.page.mouse.click(x, y)
  }

  async dragMouse(from: { x: number; y: number }, to: { x: number; y: number }): Promise<void> {
    await this.page.mouse.move(from.x, from.y)
    await this.page.mouse.down()
    await this.page.mouse.move((from.x + to.x) / 2, (from.y + to.y) / 2, { steps: 4 })
    await this.page.mouse.move(to.x, to.y, { steps: 4 })
    await this.page.mouse.up()
  }

  /**
   * What a finger does, as a browser says it. Playwright has fingers for Chromium alone.
   *
   * @param pause in ms after each step. Timers of a busy computer come late, so what has to be quick goes without one.
   */
  async finger(steps: readonly { type: 'down' | 'move' | 'up' | 'wait'; x?: number; y?: number; ms?: number }[], pause: number | null = 16): Promise<void> {
    await this.page.evaluate(async ([doing, rest]) => {
      const host = document.querySelector('main') as HTMLElement
      // A pointer that no hand holds cannot be captured.
      host.setPointerCapture = () => {}
      const origin = host.getBoundingClientRect()
      for (const { type, x = 0, y = 0, ms = 0 } of doing) {
        if (type === 'wait') {
          await new Promise(resolve => setTimeout(resolve, ms))
          continue
        }
        const at = { clientX: origin.left + x, clientY: origin.top + y }
        const target = document.elementFromPoint(at.clientX, at.clientY) ?? host
        target.dispatchEvent(new PointerEvent(`pointer${type}`, {
          ...at,
          pointerId: 7,
          pointerType: 'touch',
          bubbles: true,
          cancelable: true,
          isPrimary: true,
        }))
        if (rest !== null) await new Promise(resolve => setTimeout(resolve, rest))
      }
    }, [steps, pause] as const)
  }

  async swipe(from: number, to: number, y = 400): Promise<void> {
    const moves = Array.from({ length: 6 }, (_, step) => ({ type: 'move' as const, x: from + (to - from) * (step + 1) / 6, y }))
    await this.finger([{ type: 'down', x: from, y }, ...moves, { type: 'up', x: to, y }])
  }
}

/** The color that somebody sees at a point of the window. */
export async function colorAt(page: Page, x: number, y: number): Promise<[number, number, number]> {
  const picture = await page.screenshot({ clip: { x, y, width: 1, height: 1 } })

  return page.evaluate(async encoded => {
    const image = new Image()
    image.src = `data:image/png;base64,${encoded}`
    await image.decode()
    const canvas = document.createElement('canvas')
    const context = canvas.getContext('2d') as CanvasRenderingContext2D
    context.drawImage(image, 0, 0)

    return [...context.getImageData(0, 0, 1, 1).data.slice(0, 3)] as [number, number, number]
  }, picture.toString('base64'))
}

export const comesBefore = (one: Place, other: Place) => (
  one.section < other.section || (one.section === other.section && one.character < other.character)
)

export { expect }
