import { test, type Page } from '@playwright/test'
import { colorAt, expect, Reader } from './reader.ts'
import { book, DRAWN_COVER, LOOK, PICTURE_LEFT, PICTURE_RIGHT, PLATE, SHORT, STORY } from './sample.ts'

const LOADING = 'Loading the picture…'
const FAILED = 'This picture could not be loaded.'

/** A small cover, by its color. */
const SMALL_COVER = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="60" height="80"><rect width="60" height="80" fill="#2a78d8"/></svg>')}`

/** Lets a file of the book fail until the answer is called. */
async function lose(page: Page, file: string): Promise<() => void> {
  let isLost = true
  await page.route(`**/signature/${file}`, route => isLost ? route.fulfill({ status: 503, body: '{}' }) : route.continue())

  return () => { isLost = false }
}

const retry = (page: Page) => page.locator('[data-retry]')

/** Whether a picture of a section is there, and where it stands in the window. */
const pictureIn = (page: Page, section: number, selector: string) => page.evaluate(([number, name]) => {
  const frame = document.querySelector<HTMLIFrameElement>(`[data-section="${number}"] iframe`)!
  const outer = frame.getBoundingClientRect()
  const element = frame.contentDocument!.querySelector(name)!
  const { left, top, width, height } = element.getBoundingClientRect()
  const scale = outer.width / frame.clientWidth

  return {
    hasCome: 'naturalWidth' in element ? (element as HTMLImageElement).naturalWidth > 0 : null,
    opacity: frame.contentWindow!.getComputedStyle(element).opacity,
    left: outer.left + left * scale,
    top: outer.top + top * scale,
    width: width * scale,
    height: height * scale,
  }
}, [String(section), selector] as const)

test.describe('a page that is one picture', () => {
  for (const [name, section, selector] of [['a picture', PLATE, 'img'], ['a picture in a drawing', DRAWN_COVER, 'image']] as const) {
    test(`says after a second that ${name} is on its way, and shows it when it comes`, async ({ page }) => {
      const reader = new Reader(page)
      const release = await reader.hold('r/2.svg')
      await page.goto('/')
      const waited = await page.evaluate(async ({ command, text }) => {
        const begun = performance.now()
        window.send(command)
        while (!document.body.textContent.includes(text)) await new Promise(requestAnimationFrame)

        return performance.now() - begun
      }, { command: book([section, STORY]), text: LOADING })
      expect(waited).toBeGreaterThan(1000)
      await expect(page.getByText(LOADING)).toBeVisible()
      expect(await reader.next('pictures')).toEqual({ type: 'pictures', loading: 1, failed: 0 })

      release()
      await expect(page.getByText(LOADING)).toHaveCount(0)
      await expect.poll(async () => (await reader.events('pictures')).at(-1)).toEqual({ type: 'pictures', loading: 0, failed: 0 })
      const { width, height } = await pictureIn(page, section.number, selector)
      expect(height / width).toBeCloseTo(800 / 600, 1)
      expect(height).toBeGreaterThan(600)
    })

    test(`says that ${name} has failed, without the sign of the browser, and loads it again at a press`, async ({ page }) => {
      const reader = new Reader(page)
      const find = await lose(page, 'r/2.svg')
      await reader.open(book([section, STORY]))
      await expect(page.getByText(FAILED)).toBeVisible()
      expect((await pictureIn(page, section.number, selector)).opacity).toBe('0')
      expect(await reader.next('pictures')).toEqual({ type: 'pictures', loading: 0, failed: 1 })

      // Another try that fails says so again.
      const button = (await retry(page).boundingBox())!
      const middle = { x: button.x + button.width / 2, y: button.y + button.height / 2 }
      await page.mouse.click(middle.x, middle.y)
      await expect(page.getByText(LOADING)).toBeVisible()
      await expect(page.getByText(FAILED)).toBeVisible()

      find()
      await reader.forget()
      await page.waitForTimeout(450)
      await page.mouse.click(middle.x, middle.y)
      await expect(retry(page)).toHaveCount(0)
      await expect.poll(async () => (await reader.events('pictures')).at(-1)).toEqual({ type: 'pictures', loading: 0, failed: 0 })
      expect((await pictureIn(page, section.number, selector)).opacity).toBe('1')
      // The press was for the button alone, and a wait is no place where somebody reads.
      expect(await reader.events('tap')).toEqual([])
      expect((await reader.events('place')).filter(({ by }) => by !== 'layout')).toEqual([])
    })
  }

  test('shows the small cover at once, for as long as the large one is on its way', async ({ page }) => {
    const reader = new Reader(page)
    const [releaseSection, releasePicture] = [await reader.hold('1.xhtml'), await reader.hold('r/2.svg')]
    await page.goto('/')
    await reader.send(book([PLATE, STORY]))
    await reader.send({ type: 'cover', address: SMALL_COVER })
    const cover = page.locator('[data-section="1"] > img')
    await expect(cover).toBeVisible()
    const before = (await cover.boundingBox())!
    releaseSection()
    await reader.next('place')
    await page.waitForTimeout(1200)
    await expect(cover).toBeVisible()
    await expect(page.getByText(LOADING)).toHaveCount(0)
    expect(await reader.next('pictures')).toMatchObject({ loading: 1 })
    expect(await cover.boundingBox()).toEqual(before)

    releasePicture()
    await expect(cover).toBeHidden()
    expect((await pictureIn(page, 1, 'img')).hasCome).toBe(true)
  })

  test('has the button for the keys, and keeps the focus with the pages afterwards', async ({ page }) => {
    const reader = new Reader(page)
    const find = await lose(page, 'r/2.svg')
    await reader.open(book([PLATE, STORY]))
    await reader.send({ type: 'focus' })
    await expect(retry(page)).toHaveAccessibleName('Retry, En pige med en tændt svovlstik i sneen')
    await retry(page).focus()
    await page.keyboard.press('Enter')
    await expect(page.getByText(FAILED)).toHaveCount(0)
    expect(await page.evaluate(() => document.activeElement?.localName)).toBe('main')
    await expect(page.getByText(FAILED)).toBeVisible()

    // An app that keeps the focus sends the key alone.
    find()
    await reader.send({ type: 'key', key: 'Enter', shift: false })
    await expect.poll(async () => (await pictureIn(page, 1, 'img')).hasCome).toBe(true)
    await expect(retry(page)).toHaveCount(0)
  })

  for (const [name, section, selector] of [['a picture', PLATE, 'img'], ['a picture in a drawing', DRAWN_COVER, 'image']] as const) {
    test(`waits for ${name} that the app has given up and put in line, and asks for it nowhere else`, async ({ page }) => {
      const reader = new Reader(page)
      let makeRoom = () => {}
      const room = new Promise<void>(resolve => { makeRoom = resolve })
      const askedBy: boolean[] = []
      await page.route('**/signature/r/2.svg', async route => {
        askedBy.push(route.request().frame() === page.mainFrame())
        if (askedBy.length > 1) return route.continue()
        await room
        await route.abort()
      })
      await page.goto('/')
      await reader.send(book([section, STORY]))
      await expect(page.getByText(LOADING)).toBeVisible()
      await reader.forget()
      makeRoom()
      // The app hears of it in its own time.
      await page.waitForTimeout(100)
      const pictureOf = (run: 'wait' | 'load') => page.evaluate(([number, wanted, what]) => {
        const element = document.querySelector<HTMLIFrameElement>(`[data-section="${number}"] iframe`)!.contentDocument!.querySelector(wanted)!
        element.toggleAttribute('data-baander-waiting', what === 'wait')
        if (what === 'wait') return
        const name = element.localName === 'img' ? 'src' : 'href'
        const address = element.getAttribute(name) ?? element.getAttribute('xlink:href')!
        // WebKit takes the address that it has once more only after that was gone.
        element.removeAttribute(name)
        element.setAttribute(name, address)
      }, [String(section.number), selector, run] as const)
      await pictureOf('wait')
      await page.waitForTimeout(1500)
      await expect(page.getByText(LOADING)).toBeVisible()
      expect((await reader.events('pictures')).filter(({ failed }) => failed > 0)).toEqual([])
      expect(askedBy).toEqual([false])

      await pictureOf('load')
      await expect(page.getByText(LOADING)).toHaveCount(0)
      await expect.poll(async () => (await reader.events('pictures')).at(-1)).toEqual({ type: 'pictures', loading: 0, failed: 0 })
      expect(askedBy).toEqual([false, false])
    })
  }

  test('turns on from a picture that has failed, and is enlarged only once it is there', async ({ page }) => {
    const reader = new Reader(page)
    await lose(page, 'r/2.svg')
    await reader.open(book([STORY, PLATE, SHORT], { enlarges: true, at: { section: 1, character: 0 } }))
    await expect(page.getByText(FAILED)).toBeVisible()
    expect(await reader.next('pictures')).toMatchObject({ failed: 1 })
    await page.mouse.dblclick(500, 120)
    expect(await reader.events('enlarged')).toEqual([])
    expect((await reader.turn()).start).toEqual({ section: 9, character: 0 })
    await expect(page.getByText(FAILED)).toBeHidden()
    await expect.poll(async () => (await reader.events('pictures')).at(-1)).toMatchObject({ failed: 0 })
    expect((await reader.turn(-1)).start).toEqual({ section: 1, character: 0 })
    await expect(page.getByText(FAILED)).toBeVisible()
    await expect.poll(async () => (await reader.events('pictures')).at(-1)).toMatchObject({ failed: 1 })
  })

  test('has the words that the app sends, and loads everything again at its command', async ({ page }) => {
    const reader = new Reader(page)
    const find = await lose(page, 'r/2.svg')
    await reader.open(book([PICTURE_LEFT, PICTURE_RIGHT], {
      look: { ...LOOK, pages: 'two', paper: 'dimmed' },
      wording: { pictureFailed: 'Billedet kunne ikke hentes.', retry: 'Prøv igen' },
    }))
    await expect(page.getByText('Billedet kunne ikke hentes.')).toHaveCount(2)
    await expect(page.getByRole('button', { name: 'Prøv igen, Sneen om natten' })).toHaveCount(2)
    // Each of them stands in a frame of its own, and can be told a moment after the other.
    await expect.poll(async () => (await reader.events('pictures')).at(-1)).toMatchObject({ failed: 2 })
    find()
    await reader.send({ type: 'retry' })
    await expect(retry(page)).toHaveCount(0)
    await expect.poll(async () => (await pictureIn(page, 4, 'img')).hasCome).toBe(true)
  })
})

test('a section that takes long says so on its blank sheet', async ({ page }) => {
  const reader = new Reader(page)
  const release = await reader.hold('2.xhtml')
  await page.goto('/')
  await reader.send(book([STORY, SHORT]))
  await expect(page.getByText('Loading the page…')).toBeVisible({ timeout: 3000 })
  release()
  await reader.next('place')
  await expect(page.getByText('Loading the page…')).toHaveCount(0)
})

test.describe('a picture within the text', () => {
  test('stays on one page when the window and the text get another size', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 700 })
    const reader = new Reader(page)
    await reader.open(book([STORY]))
    const pieces = () => page.evaluate(() => (
      document.querySelector<HTMLIFrameElement>('[data-section="2"] iframe')!.contentDocument!.querySelector('figure img')!.getClientRects().length
    ))
    for (const [height, size] of [[470, 24], [620, 16], [430, 32], [700, 20]] as const) {
      await page.setViewportSize({ width: 1440, height })
      await reader.after('place', { type: 'look', look: { ...LOOK, size, margins: 'narrow' } })
      await reader.rest()
      expect(await pieces()).toBe(1)
    }
  })

  for (const look of [LOOK, { ...LOOK, flow: 'scroll' as const }]) {
    test(`keeps a place with its name while it is missing, with ${look.flow}`, async ({ page }) => {
      const reader = new Reader(page)
      const find = await lose(page, 'r/*.svg')
      await reader.open(book([STORY, SHORT], { look }))
      const isInSight = async () => {
        const button = await retry(page).isVisible() ? await retry(page).boundingBox() : null

        return button !== null && button.y > 0 && button.y + button.height < 760
      }
      for (let turn = 0; turn < 6 && !(await isInSight()); turn++) await reader.turn()
      const place = retry(page).locator('xpath=../..')
      await expect(place).toContainText('Huset og træet')
      // The small ornament between two paragraphs keeps what the browser shows for it.
      await expect(retry(page)).toHaveCount(1)
      const [box, missing] = [(await place.boundingBox())!, await pictureIn(page, 2, 'figure img')]
      for (const [side, key] of [['x', 'left'], ['y', 'top'], ['width', 'width'], ['height', 'height']] as const) {
        expect(box[side]).toBeCloseTo(missing[key], 0)
      }
      expect(box.height).toBeGreaterThan(140)

      const word = ['den pynt tænkte']
      const before = (await reader.find(2, word))[0].box
      find()
      await page.waitForTimeout(450)
      await page.mouse.click(box.x + box.width / 2, (await retry(page).boundingBox())!.y + 10)
      await expect(retry(page)).toHaveCount(0)
      await reader.rest()
      expect((await pictureIn(page, 2, 'figure img')).width).toBeCloseTo(box.width, 0)
      expect((await reader.find(2, word))[0].box.width).toBeCloseTo(before.width, 0)
    })
  }

  test('has no sign and no white hole on the inverted paper', async ({ page }) => {
    const reader = new Reader(page)
    await lose(page, 'r/*.svg')
    await reader.open(book([PLATE, STORY], { look: { ...LOOK, paper: 'inverted' } }))
    await expect(page.getByText(FAILED)).toBeVisible()
    expect(await colorAt(page, 500, 200)).toEqual([0, 0, 0])
  })
})
