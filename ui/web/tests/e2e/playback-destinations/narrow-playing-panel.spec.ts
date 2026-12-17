import { expect, test, type Browser, type BrowserContext, type Page } from '@playwright/test'
import { login, withFixtureRun, type FixtureUser } from '../live-updates/capacity-fixtures'
import { fixtureSongRow } from './session-tabs'

/**
 * On a narrow screen the context panel opens by itself for the listening session's track. These
 * cases sign the account in on a first, wide browser that plays, and on a second, narrow one that
 * opens its notification pane by keyboard before the track reaches it. The panel then opens over
 * the page, and focus and the pane stay where they were: the pane closes when focus leaves it.
 */

const NARROW = { width: 390, height: 700 }

/** Answers the notification routes with one unread notification, so the pane offers "Mark all read". */
async function serveOneUnreadNotification(context: BrowserContext) {
  await context.route('**/api/notifications/**', async (route) => {
    const path = new URL(route.request().url()).pathname
    if (path.endsWith('/unread-count')) {
      await route.fulfill({ json: { data: { count: 1 } } })
    } else if (path === '/api/notifications/') {
      await route.fulfill({
        json: {
          data: [{
            publicId: 'narrowPanelNotification01',
            category: 'media_changes',
            eventType: 'library.scan.completed',
            title: 'Music library scan finished',
            body: 'Your library is ready to browse.',
            parameters: null,
            isRead: false,
            createdAt: '2026-11-01T12:00:00Z',
          }],
          nextCursor: null,
        },
      })
    } else {
      await route.fallback()
    }
  })
}

/** Holds the page's first read of its saved layout until the returned function is called. */
async function holdLayoutRead(context: BrowserContext): Promise<() => void> {
  let release = () => {}
  const released = new Promise<void>((resolve) => {
    release = resolve
  })
  let held = false
  await context.route('**/api/user/layout-preferences/', async (route) => {
    if (route.request().method() !== 'GET' || held) return route.fallback()
    held = true
    await released
    // The page may have given the read up meanwhile; nothing is left to answer then.
    await route.fallback().catch(() => undefined)
  })
  return release
}

function isSessionFrame(message: string | Buffer): boolean {
  if (typeof message !== 'string') return false
  try {
    const type: unknown = JSON.parse(message).type
    return typeof type === 'string' && type.startsWith('session.')
  } catch {
    return false
  }
}

/**
 * Carries the page's live socket, and holds the listening session's frames back until `release`.
 * Every other frame passes: the page's theme and notification count wait for the live socket.
 */
class SessionFrameGate {
  private held: (() => void)[] | null = []

  static async install(context: BrowserContext): Promise<SessionFrameGate> {
    const gate = new SessionFrameGate()
    await context.routeWebSocket((url) => url.searchParams.has('ticket'), (socket) => {
      const server = socket.connectToServer()
      socket.onMessage((message) => server.send(message))
      server.onMessage((message) => {
        if (gate.held && isSessionFrame(message)) gate.held.push(() => socket.send(message))
        else socket.send(message)
      })
    })
    return gate
  }

  release(): void {
    const held = this.held ?? []
    this.held = null
    for (const deliver of held) deliver()
  }
}

async function openContext(browser: Browser, baseURL: string | undefined, viewport: { width: number; height: number }) {
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, viewport })
  return { context, page: await context.newPage() }
}

/** Signs `user` in on a wide browser and plays the first fixture song, so the account's session has a track. */
async function startListening(browser: Browser, baseURL: string | undefined, user: FixtureUser) {
  const first = await openContext(browser, baseURL, { width: 1280, height: 800 })
  await login(first.page, user)
  await first.page.goto('/music/songs')
  await fixtureSongRow(first.page).dblclick()
  const footer = first.page.getByRole('region', { name: 'Playback', exact: true })
  await footer.getByRole('button', { name: 'Pause', exact: true }).click()
  await expect(footer.getByRole('button', { name: 'Play', exact: true })).toBeVisible()
  return first
}

async function openNotificationsByKeyboard(page: Page) {
  const bell = page.locator('aside').first().getByRole('button', { name: '1 unread notifications', exact: true })
  await bell.focus()
  await page.keyboard.press('Enter')
  const pane = page.getByRole('dialog', { name: 'Notifications', exact: true })
  const markAll = pane.getByRole('button', { name: 'Mark all read', exact: true })
  await expect(markAll).toBeFocused()
  return { bell, pane, markAll }
}

const closeContextPanel = (page: Page) => page.getByRole('button', { name: 'Close context panel', exact: true })

test.describe('the context panel on a narrow screen', () => {
  test.setTimeout(120_000)

  test('opens for the session track without taking focus from the notification pane before the saved layout is read', async ({ browser, baseURL }) => {
    await withFixtureRun(async (manifest) => {
      const first = await startListening(browser, baseURL, manifest.users[0])
      const second = await openContext(browser, baseURL, NARROW)
      let releaseLayoutRead = () => {}
      try {
        await serveOneUnreadNotification(second.context)
        releaseLayoutRead = await holdLayoutRead(second.context)
        const sessionFrames = await SessionFrameGate.install(second.context)
        await login(second.page, manifest.users[0])
        await expect(closeContextPanel(second.page)).toBeHidden()
        const { pane, markAll } = await openNotificationsByKeyboard(second.page)

        sessionFrames.release()

        // The panel keeps its tab while the saved layout is unread, so the Queue tab shows.
        await expect(closeContextPanel(second.page)).toBeVisible()
        await expect(second.page.getByRole('tab', { name: 'Queue' })).toHaveAttribute('aria-selected', 'true')
        await expect(markAll).toBeFocused()
        await expect(pane).toBeVisible()
      } finally {
        releaseLayoutRead()
        await second.context.close()
        await first.context.close()
      }
    })
  })

  test('opens for the next track without taking focus from the notification pane, and moves focus in for q', async ({ browser, baseURL }) => {
    await withFixtureRun(async (manifest, fixture) => {
      await fixture.request({ op: 'catalog', albums: 1, songs: 2 })
      const first = await startListening(browser, baseURL, manifest.users[0])
      const second = await openContext(browser, baseURL, NARROW)
      try {
        await serveOneUnreadNotification(second.context)
        const layoutRead = second.page.waitForResponse((response) =>
          new URL(response.url()).pathname === '/api/user/layout-preferences/' && response.request().method() === 'GET')
        await login(second.page, manifest.users[0])
        await layoutRead
        // The first track opens the panel by itself; the user closes it.
        await closeContextPanel(second.page).click()
        await expect(closeContextPanel(second.page)).toBeHidden()
        const { bell, pane, markAll } = await openNotificationsByKeyboard(second.page)

        await first.page.getByRole('main').getByText('Live song 00001', { exact: true }).dblclick()

        await expect(closeContextPanel(second.page)).toBeVisible()
        await expect(second.page.getByRole('tab', { name: 'Details' })).toHaveAttribute('aria-selected', 'true')
        await expect(markAll).toBeFocused()
        await expect(pane).toBeVisible()

        // A user's open of the panel that opened by itself moves focus in, and closing returns it.
        await second.page.keyboard.press('Escape')
        await expect(pane).toBeHidden()
        await expect(bell).toBeFocused()
        await second.page.keyboard.press('q')
        await expect(closeContextPanel(second.page)).toBeFocused()
        await second.page.keyboard.press('Escape')
        await expect(closeContextPanel(second.page)).toBeHidden()
        await expect(bell).toBeFocused()
      } finally {
        await second.context.close()
        await first.context.close()
      }
    })
  })
})
