import { expect, test, type Locator, type Page } from '@playwright/test'
import type { DeliveryResource } from '../../../src/shared/api-client/gen/endpoints'
import { FixtureClient, login, type FixtureManifest } from '../live-updates/capacity-fixtures'
import {
  armSkip,
  armStart,
  frameSignal,
  installPlaybackTiming,
  readSkip,
  readStart,
  reportTiming,
} from './playback-timing'
import { VideoDiagnostics } from './video-diagnostics'

interface TimingManifest extends FixtureManifest {
  movie: {
    publicId: string
  }
}

const TEN_MINUTES = 600
// The target keeps this much source after it, so its picture comes from steady playback.
const END_MARGIN = 30
// The encoder's CMAF segments and the stream copy's DASH segments are both six seconds long.
const SEGMENT_SECONDS = 6

const scenarios = [
  {
    delivery: 'copy',
    // The departure movie, 180 s of H.264 in Matroska, is the longest copy source the video
    // fixture makes. A skip near its end lies beyond what the copy has published a few seconds
    // into playback, so the worker restarts the copy near the target, as for a ten-minute skip.
    create: {
      delivery: 'copy',
      departure: true,
    },
  },
  {
    delivery: 'encoded',
    // 960 s of 4K HEVC: long enough for a ten-minute skip.
    create: {
      delivery: 'encoded',
      movieTranscodeRecovery: true,
    },
  },
] as const

/**
 * Drags the timeline thumb to `position` and leaves the pointer down; releasing it commits.
 * The idle overlay takes its controls out of the layout, so the pointer wakes it before the
 * thumb and track are measured.
 */
async function dragTimeline(
  page: Page,
  player: Locator,
  slider: Locator,
  position: number,
  duration: number,
) {
  const overlay = await player.boundingBox()
  if (!overlay) throw new Error('The movie player has no geometry.')
  await page.mouse.move(overlay.x + overlay.width / 2, overlay.y + overlay.height / 2)
  await expect(player).toHaveAttribute('data-idle', 'false')
  const track = slider.locator('xpath=ancestor::*[@data-slot="slider"]')
  const box = await track.boundingBox()
  const thumb = await slider.boundingBox()
  if (!box || !thumb) throw new Error('The movie timeline has no geometry.')
  await page.mouse.move(thumb.x + thumb.width / 2, thumb.y + thumb.height / 2)
  await page.mouse.down()
  await page.mouse.move(box.x + box.width * position / duration, box.y + box.height / 2)
}

async function sliderValue(slider: Locator, attribute: 'aria-valuenow' | 'aria-valuemax') {
  return Number(await slider.getAttribute(attribute))
}

for (const scenario of scenarios) {
  test(`${scenario.delivery} delivery reports play-to-picture and skip-to-picture time @firefox`, async ({
    browser,
    baseURL,
  }, testInfo) => {
    test.setTimeout(900_000)
    if (!baseURL) throw new Error('An explicit isolated preview URL is required.')

    const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
    const run = `timing-${scenario.delivery}-${Date.now()}`
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
    const page = await context.newPage()
    const diagnostics = new VideoDiagnostics()
    diagnostics.observe(page, scenario.delivery)
    const decisions: DeliveryResource[] = []
    const failures: unknown[] = []
    page.on('response', async (response) => {
      if (!response.ok() || new URL(response.url()).pathname !== '/api/stream/delivery') return
      try {
        decisions.push(await response.json() as DeliveryResource)
      } catch {
        // Closing the page can interrupt an in-flight delivery observation.
      }
    })
    const measured = {
      browser: testInfo.project.name,
      delivery: scenario.delivery,
      fixture: scenario.create,
      run,
    }

    try {
      const manifest = (await fixture.request<TimingManifest>({
        op: 'create',
        run,
        ...scenario.create,
      })).receipt
      const title = `Owned playback movie ${run}`
      await login(page, manifest.users[0]!)
      await page.goto(`/movies/${manifest.movie.publicId}`)
      await diagnostics.instrument(page)
      await installPlaybackTiming(page)

      await armStart(page)
      await page.getByRole('heading', { name: title, exact: true })
        .locator('..')
        .getByRole('button', { name: 'Play', exact: true })
        .click()
      const player = page.getByRole('dialog', { name: title, exact: true })
      await expect(player).toBeVisible({ timeout: 60_000 })
      await expect.poll(() => decisions[0]?.kind, { timeout: 60_000 }).toBe(scenario.delivery)
      await expect.poll(async () => (await readStart(page)).playingAt, {
        timeout: 180_000,
        message: 'The movie must start playing after Play.',
      }).not.toBeNull()
      const start = await readStart(page)
      const firstPlayingAfterLoadMs = start.playingAt! - start.clickAt!
      reportTiming(testInfo, {
        ...measured,
        metric: 'firstPlayingAfterLoadMs',
        valueMs: Math.round(firstPlayingAfterLoadMs),
      })
      expect(firstPlayingAfterLoadMs).toBeGreaterThan(0)

      const slider = player.getByRole('slider', { name: 'Seek video', exact: true })
      await expect.poll(() => sliderValue(slider, 'aria-valuenow'), {
        timeout: 60_000,
        message: 'The movie must play steadily before the skip.',
      }).toBeGreaterThanOrEqual(2)
      const duration = await sliderValue(slider, 'aria-valuemax')
      const from = await sliderValue(slider, 'aria-valuenow')
      const distance = Math.min(TEN_MINUTES, duration - END_MARGIN - from)
      await dragTimeline(page, player, slider, from + distance, duration)
      const target = await sliderValue(slider, 'aria-valuenow')
      await armSkip(page, (from + target) / 2)
      await page.mouse.up()

      await expect.poll(async () => (await readSkip(page))?.frame ?? null, {
        timeout: 240_000,
        message: 'A frame from the skip target must be presented.',
      }).not.toBeNull()
      const skip = (await readSkip(page))!
      const frame = skip.frame!
      const skipToPictureMs = frame.at - skip.inputAt!
      reportTiming(testInfo, {
        ...measured,
        metric: 'skipToPictureMs',
        valueMs: Math.round(skipToPictureMs),
        fromSeconds: from,
        targetSeconds: target,
        paintedSeconds: Number(frame.sourceTime.toFixed(3)),
        frameSignal: await frameSignal(page),
        sourceStartBefore: skip.originAtInput,
        sourceStartAfter: frame.origin,
        pictureHeight: frame.height,
      })
      expect(skipToPictureMs).toBeGreaterThan(0)
      expect(Math.abs(frame.sourceTime - target)).toBeLessThanOrEqual(SEGMENT_SECONDS)
    } catch (error) {
      failures.push(error)
    } finally {
      await testInfo.attach('playback-timing-delivery', {
        body: JSON.stringify(decisions),
        contentType: 'application/json',
      }).catch((error) => failures.push(error))
      await diagnostics.attach(testInfo, run).catch((error) => failures.push(error))
      // Leaving the page sends the close report; closing the context alone sends no pagehide.
      await page.goto('about:blank').catch((error) => failures.push(error))
      await context.close().catch((error) => failures.push(error))
      try {
        const cleanup = (await fixture.request({ op: 'cleanup', run })).receipt
        expect(cleanup.complete).toBe(true)
      } catch (error) {
        failures.push(error)
      }
      await fixture.close().catch((error) => failures.push(error))
    }
    if (failures.length > 0) {
      throw new AggregateError(failures, `${scenario.delivery} playback timing or fixture cleanup failed.`)
    }
  })
}
