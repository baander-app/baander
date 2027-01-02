import { expect, type Locator, type Page } from '@playwright/test'
import { wake } from '../reading/reader-page'
import { READER_PATH, serveSampleBooks, type SampleOptions } from './sample-library'

export { box, doubleTap, leaveFixture, PHONE, pressTurn, reachFixture, wake, withNavigation } from '../reading/reader-page'

export const reader = (page: Page) => page.locator('section[data-paper]')
/** The element of the engine, which has the pages and their keys. */
export const pages = (page: Page) => reader(page).getByRole('group').first()
/** The share that is read, in the lower bar. A book without chapters is announced by the same words. */
export const share = (page: Page) => reader(page).locator('span:not([role])').filter({ hasText: /^\d+\s%$/ }).first()
export const slider = (page: Page) => reader(page).getByRole('slider')

export async function openBook(page: Page, options: SampleOptions = {}, address = READER_PATH) {
  const server = await serveSampleBooks(page, options)
  await page.goto(address)
  await expect(share(page)).toBeAttached()

  return server
}

export async function press(page: Page, button: Locator) {
  await wake(page)
  await button.click()
}

interface WordBox {
  x: number
  y: number
  width: number
  height: number
}

/**
 * Where some words of a page stand in the window, or null when they are out of sight. The frames run no
 * script, so the page around them looks.
 */
export function find(page: Page, words: string): Promise<WordBox | null> {
  return page.evaluate(sought => {
    for (const frame of document.querySelectorAll('iframe')) {
      const inside = frame.contentDocument
      if (!inside?.body || getComputedStyle(frame).visibility === 'hidden') continue
      const outer = frame.getBoundingClientRect()
      const walker = inside.createTreeWalker(inside.body, NodeFilter.SHOW_TEXT)
      while (walker.nextNode()) {
        const node = walker.currentNode as Text
        for (let at = node.data.indexOf(sought); at !== -1; at = node.data.indexOf(sought, at + 1)) {
          const range = inside.createRange()
          range.setStart(node, at)
          range.setEnd(node, at + sought.length)
          const [line] = range.getClientRects()
          const x = outer.left + line.left
          const y = outer.top + line.top
          const isInFrame = line.left >= 0 && line.right <= outer.width && line.top >= 0 && line.bottom <= outer.height
          if (isInFrame && x >= 0 && x < innerWidth && y >= 0 && y < innerHeight) {
            return { x, y, width: line.width, height: line.height }
          }
        }
      }
    }

    return null
  }, words)
}

export async function wordsInSight(page: Page, words: string): Promise<WordBox> {
  await expect.poll(() => find(page, words)).not.toBeNull()

  return (await find(page, words))!
}

export async function wordsOutOfSight(page: Page, words: string) {
  await expect.poll(() => find(page, words)).toBeNull()
}

/** The words in sight that a control lies on, even in part. */
export function coveredWords(page: Page): Promise<string[]> {
  return pages(page).evaluate(engine => {
    const covered = new Set<string>()
    for (const frame of engine.querySelectorAll('iframe')) {
      const inside = frame.contentDocument
      if (!inside?.body || getComputedStyle(frame).visibility === 'hidden') continue
      const outer = frame.getBoundingClientRect()
      const walker = inside.createTreeWalker(inside.body, NodeFilter.SHOW_TEXT)
      while (walker.nextNode()) {
        const range = inside.createRange()
        range.selectNodeContents(walker.currentNode)
        for (const { left, right, top, bottom } of range.getClientRects()) {
          if (left < 0 || right > outer.width || top < 0 || bottom > outer.height) continue
          for (const x of [left + 1, right - 1]) {
            for (const y of [top + 1, bottom - 1]) {
              const above = document.elementFromPoint(outer.left + x, outer.top + y)
              if (above && !engine.contains(above)) covered.add(walker.currentNode.textContent!.trim().slice(0, 40))
            }
          }
        }
      }
    }

    return [...covered]
  })
}

/** Where the last line of text in sight ends, in the window. */
export function lastLineInSight(page: Page): Promise<number> {
  return pages(page).evaluate(engine => {
    let last = 0
    for (const frame of engine.querySelectorAll('iframe')) {
      const inside = frame.contentDocument
      if (!inside?.body || getComputedStyle(frame).visibility === 'hidden') continue
      const outer = frame.getBoundingClientRect()
      const range = inside.createRange()
      range.selectNodeContents(inside.body)
      for (const { left, right, bottom, width } of range.getClientRects()) {
        if (width > 0 && left >= 0 && right <= outer.width && bottom <= outer.height) last = Math.max(last, outer.top + bottom)
      }
    }

    return last
  })
}

/** Drags with the mouse from the start of some words to their end. */
export async function selectWords(page: Page, words: string) {
  const { x, y, width, height } = await wordsInSight(page, words)
  await page.mouse.move(x + 3, y + height / 2)
  await page.mouse.down()
  await page.mouse.move(x + width / 2, y + height / 2, { steps: 4 })
  await page.mouse.move(x + width - 3, y + height / 2, { steps: 4 })
  await page.mouse.up()
}
