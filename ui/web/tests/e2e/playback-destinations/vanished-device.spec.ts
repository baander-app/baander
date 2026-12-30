import { expect, test, type Page } from '@playwright/test'
import { FixtureClient, type FixtureManifest } from '../live-updates/capacity-fixtures'
import { openSlowLink } from './slow-link'
import {
  attachExchanges, destinationControl, fixtureSongRow, incarnationOf, nativeAudio, openSessionTab, playFixtureSong, sessionSnapshot,
  type SessionTab,
} from './session-tabs'

const footer = (page: Page) => page.getByRole('region', { name: 'Playback', exact: true })
const notice = (page: Page) => page.getByRole('group', { name: 'Playback on another device' })
/** Three seconds for the device, one for the relay's next round, and room for a busy machine. */
const NOTICE_WITHIN_MS = 6_000

for (const { name, reloads } of [
  { name: 'the tab that asked says so and plays on after Play here anyway', reloads: false },
  { name: 'a tab that was reloaded meanwhile does the same', reloads: true },
]) {
  test(`a browser that was killed while it played: ${name}`, async ({ browser, baseURL }, testInfo) => {
    test.setTimeout(180_000)
    const fixture = FixtureClient.start()
    const tabs: SessionTab[] = []
    const receipt: Record<string, unknown> = {}
    // A browser of its own, so that it can be killed without the tab that stays.
    const server = await browser.browserType().launchServer(testInfo.project.use.launchOptions)
    try {
      const manifest = (await fixture.request<FixtureManifest>({ op: 'create' })).receipt
      const doomed = await openSessionTab(await browser.browserType().connect(server.wsEndpoint()), baseURL, manifest.users[0], 'Doomed browser')
      const staying = await openSessionTab(browser, baseURL, manifest.users[0], 'Staying browser')
      tabs.push(staying)
      const { page } = staying
      await page.goto('/music/songs')
      await expect.poll(async () => (await sessionSnapshot(page)).destinations.filter(destination => destination.available).length).toBe(2)
      const runner = await playFixtureSong(doomed)
      await expect(destinationControl(page)).toHaveAttribute('title', 'Playing on Doomed browser')

      await server.kill()
      if (reloads) {
        await page.reload()
        await expect(destinationControl(page)).toHaveAttribute('title', 'Playing on Doomed browser')
      }
      // Until somebody wants something from it, the device counts as there.
      await expect(notice(page)).toHaveCount(0)
      const pressed = Date.now()
      await footer(page).getByRole('button', { name: 'Pause', exact: true }).click()
      await fixtureSongRow(page).dblclick()

      await expect(notice(page)).toContainText('Doomed browser does not answer. It may still be playing.', { timeout: NOTICE_WITHIN_MS })
      receipt.noticeAfterMs = Date.now() - pressed
      await expect(page.getByText('Stop it there, or choose Play here anyway.').first()).toBeVisible()
      // Nothing takes over by itself, and the song that was chosen did not reach the session.
      expect((await sessionSnapshot(page)).activeIncarnationId).toBe(runner)
      expect((await nativeAudio(page)).paused).toBe(true)
      expect(staying.requested('/api/session/override')).toBe(false)

      await notice(page).getByRole('button', { name: 'Play here anyway' }).click()

      await expect.poll(async () => (await nativeAudio(page)).paused, { timeout: 25_000 }).toBe(false)
      await expect(notice(page)).toHaveCount(0)
      await expect(footer(page).getByRole('button', { name: 'Pause', exact: true })).toBeFocused()
      const own = await incarnationOf(page, 'Staying browser')
      expect(own).not.toBeNull()
      await expect.poll(async () => (await sessionSnapshot(page)).activeIncarnationId).toBe(own)
    } finally {
      await server.kill()
      await attachExchanges(testInfo, tabs, receipt)
      await Promise.all(tabs.map(tab => tab.context.close()))
      try {
        if (fixture.run) expect((await fixture.request({ op: 'cleanup' })).receipt.complete).toBe(true)
      } finally { await fixture.close() }
    }
  })
}

test('a browser that was killed after it was sent a film: the film player says so and plays on here', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(240_000)
  const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
  const run = `video-${Date.now()}-${testInfo.retry}`
  const tabs: SessionTab[] = []
  const server = await browser.browserType().launchServer(testInfo.project.use.launchOptions)
  try {
    const manifest = (await fixture.request<FixtureManifest & { movie: { publicId: string } }>({ op: 'create', run, delivery: 'encoded' })).receipt
    const staying = await openSessionTab(browser, baseURL, manifest.users[0], 'Staying browser')
    tabs.push(staying)
    await openSessionTab(await browser.browserType().connect(server.wsEndpoint()), baseURL, manifest.users[0], 'Doomed browser')
    const { page } = staying
    await page.goto(`/movies/${manifest.movie.publicId}`)
    await page.getByRole('heading', { name: `Owned playback movie ${run}`, exact: true }).locator('..').getByRole('button', { name: 'Play', exact: true }).click()
    const player = page.getByRole('dialog', { name: /^Owned playback movie / })
    const isPlayingHere = () => page.locator('video').evaluateAll(videos => videos.some(video => !(video as HTMLVideoElement).paused && (video as HTMLVideoElement).currentTime > 0))
    await expect.poll(isPlayingHere, { timeout: 45_000 }).toBe(true)
    await player.getByRole('button', { name: 'Playback destination', exact: true }).click()
    await page.getByRole('menuitem', { name: 'Doomed browser', exact: true }).click()
    await expect.poll(async () => {
      const { activeIncarnationId, destinations, observedState, transfer } = await sessionSnapshot(page)
      return transfer === null && observedState === 'playing' && destinations.find(({ incarnationId }) => incarnationId === activeIncarnationId)?.name === 'Doomed browser'
    }, { timeout: 45_000 }).toBe(true)

    await server.kill()
    await player.getByRole('slider', { name: 'Seek video' }).press('ArrowRight')

    await expect(notice(page)).toContainText('Doomed browser does not answer.', { timeout: NOTICE_WITHIN_MS })
    expect(await isPlayingHere()).toBe(false)
    await notice(page).getByRole('button', { name: 'Play here anyway' }).click()
    await expect.poll(isPlayingHere, { timeout: 45_000 }).toBe(true)
    await expect(notice(page)).toHaveCount(0)
    await expect(player.getByRole('button', { name: 'Pause', exact: true })).toBeFocused()
  } finally {
    await server.kill()
    await attachExchanges(testInfo, tabs)
    await Promise.all(tabs.map(tab => tab.context.close()))
    try {
      if (fixture.run) expect((await fixture.request({ op: 'cleanup', run })).receipt.complete).toBe(true)
    } finally { await fixture.close() }
  }
})

/** How long the notice stood on the page each time, in milliseconds; the last one is null while it stands. */
async function watchNotice(page: Page) {
  await page.evaluate(() => {
    const seen: { from: number; to: number | null }[] = []
    Object.assign(window, { baanderNotices: seen })
    new MutationObserver(() => {
      const isShown = document.querySelector('[aria-label="Playback on another device"]') !== null
      const last = seen.at(-1)
      if (isShown && last?.to !== null) seen.push({ from: Date.now(), to: null })
      if (!isShown && last?.to === null) last.to = Date.now()
    }).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['aria-label'] })
  })
  return () => page.evaluate(() => (window as unknown as { baanderNotices: { from: number; to: number | null }[] }).baanderNotices
    .map(({ from, to }) => to === null ? null : to - from))
}

test.describe('a device that is only slow keeps playback', () => {
  test('over a link that needs 700 ms each way', async ({ browser, baseURL }, testInfo) => {
    test.setTimeout(180_000)
    const fixture = FixtureClient.start()
    const link = await openSlowLink()
    const tabs: SessionTab[] = []
    const receipt: Record<string, unknown> = {}
    try {
      const manifest = (await fixture.request<FixtureManifest>({ op: 'create' })).receipt
      const slow = await openSessionTab(browser, baseURL, manifest.users[0], 'Slow browser', undefined, { proxy: link.proxy })
      const asking = await openSessionTab(browser, baseURL, manifest.users[0], 'Asking browser')
      tabs.push(slow, asking)
      const runner = await playFixtureSong(slow)
      await expect(destinationControl(asking.page)).toHaveAttribute('title', 'Playing on Slow browser')
      const shown = await watchNotice(asking.page)
      link.delay = 700

      for (const [press, isPaused] of [['Pause', true], ['Play', false], ['Pause', true]] as const) {
        await footer(asking.page).getByRole('button', { name: press, exact: true }).click()
        await expect.poll(async () => (await nativeAudio(slow.page)).paused, { timeout: 15_000 }).toBe(isPaused)
        await expect.poll(async () => (await sessionSnapshot(asking.page)).observedState, { timeout: 15_000 }).toBe(isPaused ? 'paused' : 'playing')
        await expect(notice(asking.page)).toHaveCount(0, { timeout: 15_000 })
      }

      receipt.noticesMs = await shown()
      testInfo.annotations.push({ type: 'slow link', description: JSON.stringify(receipt) })
      expect((await sessionSnapshot(asking.page)).activeIncarnationId).toBe(runner)
      expect(asking.requested('/api/session/override')).toBe(false)
      expect((await nativeAudio(asking.page)).paused).toBe(true)
    } finally {
      await attachExchanges(testInfo, tabs, receipt)
      await Promise.all(tabs.map(tab => tab.context.close()))
      link.close()
      try {
        if (fixture.run) expect((await fixture.request({ op: 'cleanup' })).receipt.complete).toBe(true)
      } finally { await fixture.close() }
    }
  })

  test('while a title takes six seconds to load', async ({ browser, baseURL }, testInfo) => {
    test.setTimeout(180_000)
    const fixture = FixtureClient.start()
    const tabs: SessionTab[] = []
    const receipt: Record<string, unknown> = {}
    try {
      const manifest = (await fixture.request<FixtureManifest>({ op: 'create' })).receipt
      await fixture.request({ op: 'catalog', albums: 1, songs: 2 })
      const loading = await openSessionTab(browser, baseURL, manifest.users[0], 'Loading browser')
      const asking = await openSessionTab(browser, baseURL, manifest.users[0], 'Asking browser')
      tabs.push(loading, asking)
      await asking.page.goto('/music/songs')
      const runner = await playFixtureSong(loading)
      await expect(destinationControl(asking.page)).toHaveAttribute('title', 'Playing on Loading browser')
      const shown = await watchNotice(asking.page)
      await loading.context.route(url => url.pathname === '/api/stream/delivery', async route => {
        await new Promise(resolve => { setTimeout(resolve, 6_000) })
        return route.fallback()
      })
      const asked = Date.now()
      await fixtureSongRow(asking.page, 'Live song 00001').dblclick()

      // The song before plays until the next one is there, so only the answer tells them apart.
      await expect.poll(() => asking.exchanges.some(({ path, outcome }) => path === '/api/session/control' && outcome === 'applied'), { timeout: 20_000 }).toBe(true)
      receipt.playsAfterMs = Date.now() - asked
      expect(receipt.playsAfterMs).toBeGreaterThan(6_000)
      await expect(notice(asking.page)).toHaveCount(0)

      receipt.noticesMs = await shown()
      testInfo.annotations.push({ type: 'slow title', description: JSON.stringify(receipt) })
      // It says each second that it is there, so nobody takes it for gone.
      expect(receipt.noticesMs).toEqual([])
      expect((await sessionSnapshot(asking.page)).activeIncarnationId).toBe(runner)
      expect((await nativeAudio(loading.page)).paused).toBe(false)
      expect(asking.requested('/api/session/override')).toBe(false)
      expect((await nativeAudio(asking.page)).paused).toBe(true)
    } finally {
      await attachExchanges(testInfo, tabs, receipt)
      await Promise.all(tabs.map(tab => tab.context.close()))
      try {
        if (fixture.run) expect((await fixture.request({ op: 'cleanup' })).receipt.complete).toBe(true)
      } finally { await fixture.close() }
    }
  })
})
