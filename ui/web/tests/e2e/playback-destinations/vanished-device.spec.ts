import { expect, test, type Page } from '@playwright/test'
import { FixtureClient, type FixtureManifest } from '../live-updates/capacity-fixtures'
import {
  attachExchanges, destinationControl, fixtureSongRow, incarnationOf, nativeAudio, openSessionTab, playFixtureSong, sessionSnapshot,
  type SessionTab,
} from './session-tabs'

const footer = (page: Page) => page.getByRole('region', { name: 'Playback', exact: true })
const notice = (page: Page) => page.getByRole('status', { name: 'Playback on another device' })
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
  } finally {
    await server.kill()
    await attachExchanges(testInfo, tabs)
    await Promise.all(tabs.map(tab => tab.context.close()))
    try {
      if (fixture.run) expect((await fixture.request({ op: 'cleanup', run })).receipt.complete).toBe(true)
    } finally { await fixture.close() }
  }
})
