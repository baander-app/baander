import { expect, type BrowserContext, type Locator, type Page, type TestInfo } from '@playwright/test'
import { ISSUE_PATH, serveSampleIssue, type SampleIssue } from './sample-issue'

export const PHONE = { width: 390, height: 844 }

interface FixtureContext {
  context: BrowserContext
  baseURL?: string
}

/** WebKit cannot map a host name to the loopback, so its fixture requests are answered from the loopback server. */
export async function reachFixture({ context, baseURL }: FixtureContext, testInfo: TestInfo) {
  if (testInfo.project.name !== 'webkit') return
  const fixture = new URL(baseURL!)
  await context.route(url => url.host === fixture.host, async route => {
    const target = new URL(route.request().url())
    target.hostname = '127.0.0.1'
    // A busy test server drops a connection now and then, which a browser that reaches it by itself tries again, too.
    await route.fulfill({ response: await route.fetch({ url: target.href, maxRetries: 3 }) })
  })
}

/** What a page still loads when its test ends gets no answer, and that is no failure of the test. */
export const leaveFixture = ({ context }: FixtureContext) => context.unrouteAll({ behavior: 'ignoreErrors' })

export const reader = (page: Page) => page.getByRole('region', { name: /Sample (?:Weekly|Tales)/ })
export const announced = (page: Page) => reader(page).getByRole('status').first()
export const picture = (page: Page, number: number) => page.getByRole('img', { name: `Page ${number}`, exact: true })

/** Brings the bars back, which rest while somebody reads, and for which a small movement is not enough. */
export async function wake(page: Page) {
  await page.mouse.move(400, 400)
  await page.mouse.move(440, 440)
}

/** Presses a button that turns the page, which shows only for a mouse near it. */
export async function pressTurn(page: Page, name: 'Next page' | 'Previous page') {
  const button = page.getByRole('button', { name })
  const { x, y, width, height } = await box(button)
  await page.mouse.move(x + width / 2, y - 60)
  await page.mouse.move(x + width / 2, y + height / 2)
  await button.click()
}

/** Two taps of a finger, sent together so that a busy computer does not part them. */
export async function doubleTap(page: Page, x: number, y: number) {
  await Promise.all([page.touchscreen.tap(x, y), page.touchscreen.tap(x, y)])
}

export async function openIssue(page: Page, issue: SampleIssue = {}) {
  const server = await serveSampleIssue(page, issue)
  await page.goto(ISSUE_PATH)
  // It listens to the keys from then on.
  await expect(reader(page)).toBeFocused()

  return server
}

/** Puts the navigation of the application beside the reader, 224 px wide as in a wide window. */
export const withNavigation = (page: Page) => page.addInitScript(() => { window.hasNavigation = true })

export async function box(locator: Locator) {
  const found = await locator.boundingBox()
  if (!found) throw new Error('The element has no box.')

  return found
}

/** Reads the box once nothing moves there any more, since a page that turns or zooms takes its time. */
export async function restingBox(locator: Locator) {
  await expect(locator).toBeVisible()
  await locator.evaluate(() => Promise.allSettled(
    document.getAnimations().filter(animation => animation instanceof CSSTransition).map(({ finished }) => finished),
  ))

  return box(locator)
}

/** That a point of the window has a color, give or take what a browser rounds. */
export async function expectColor(page: Page, { x, y }: { x: number; y: number }, color: readonly number[]) {
  const colorThere = async () => {
    const shot = await page.screenshot({ clip: { x, y, width: 1, height: 1 }, type: 'png' })

    return page.evaluate(async base64 => {
      const image = await createImageBitmap(await (await fetch(`data:image/png;base64,${base64}`)).blob())
      const canvas = new OffscreenCanvas(1, 1).getContext('2d')!
      canvas.drawImage(image, 0, 0)

      return [...canvas.getImageData(0, 0, 1, 1).data.slice(0, 3)]
    }, shot.toString('base64'))
  }
  await expect.poll(async () => {
    const there = await colorThere()

    return there.every((value, index) => Math.abs(value - color[index]) <= 4) ? color : there
  }).toEqual(color)
}
