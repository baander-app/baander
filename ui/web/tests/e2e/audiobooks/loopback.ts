import type { BrowserContext } from '@playwright/test'

/** WebKit cannot map a host name to the loopback, so its fixture requests are answered from the loopback server. */
export async function reachLoopback(context: BrowserContext, baseURL: string) {
  const fixture = new URL(baseURL)
  await context.route(url => url.host === fixture.host, async route => {
    const target = new URL(route.request().url())
    target.hostname = '127.0.0.1'
    await route.fulfill({ response: await route.fetch({ url: target.href }) })
  })
}
