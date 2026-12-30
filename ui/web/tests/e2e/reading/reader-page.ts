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
    await route.fulfill({ response: await route.fetch({ url: target.href }) })
  })
}

export const reader = (page: Page) => page.getByRole('region', { name: /Sample Weekly/ })
export const announced = (page: Page) => reader(page).getByRole('status').first()
export const picture = (page: Page, number: number) => page.getByRole('img', { name: `Page ${number}`, exact: true })

export async function openIssue(page: Page, issue: SampleIssue = {}) {
  const server = await serveSampleIssue(page, issue)
  await page.goto(ISSUE_PATH)
  await expect(reader(page)).toBeVisible()

  return server
}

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
