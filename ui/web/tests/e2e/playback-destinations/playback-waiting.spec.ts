import { execFileSync } from 'node:child_process'
import { writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import { expect, test, type Browser, type BrowserContext, type Locator, type Page, type TestInfo } from '@playwright/test'
import type { PlaybackSnapshotResource } from '../../../src/shared/api-client/gen/endpoints'
import {
  authenticatedGet,
  FixtureClient,
  login,
  type FixtureManifest,
  type FixtureUser,
} from '../live-updates/capacity-fixtures'
import {
  clock,
  installWaitingProbe,
  readWaitingLog,
  sourcePosition,
  stageLineChecks,
  waitAfter,
  type WaitingLog,
} from './playback-waiting'
import { spaNavigate } from '../fixtures'
import { withVideoFixture, type VideoFixtureScope } from '../tv/fixtures'
import { VideoDiagnostics } from './video-diagnostics'

interface MovieManifest extends FixtureManifest {
  movie: { publicId: string }
  video: { publicId: string }
}

interface RecoveryManifest extends MovieManifest {
  recovery: { duration: number }
}

interface FixtureJob {
  outcome: string | null
}

// The skip, start and change acknowledgement, the spinner and the stage line, measured from the input.
const ACKNOWLEDGED_MS = 100
const SPINNER_DELAY_MS = 500
const LINE_DELAY_MS = 3000
// The encoder's CMAF segments and the stream copy's DASH segments are both six seconds long.
const SEGMENT_SECONDS = 6
const WAIT_TIMEOUT_MS = 180_000
const PAUSE_SETTLE_MS = 2_000

function reportWaiting(testInfo: TestInfo, measurement: Record<string, unknown>) {
  const line = JSON.stringify({ browser: testInfo.project.name, ...measurement })
  console.log(`PLAYBACK_WAITING ${line}`)
  testInfo.annotations.push({ type: 'playback-waiting', description: line })
}

const pageNow = (page: Page) => page.evaluate(() => performance.now())

function seekSlider(player: Locator) {
  return player.getByRole('slider', { name: 'Seek video', exact: true })
}

async function sliderValue(player: Locator, attribute: 'aria-valuenow' | 'aria-valuemax' = 'aria-valuenow') {
  return Number(await seekSlider(player).getAttribute(attribute))
}

/**
 * Drags the timeline thumb to `position` and releases it, which commits the skip. The idle overlay
 * takes its controls out of the layout, so the pointer wakes it before the thumb is measured.
 */
async function dragTimeline(page: Page, player: Locator, position: number) {
  const overlay = await player.boundingBox()
  if (!overlay) throw new Error('The movie player has no geometry.')
  await page.mouse.move(overlay.x + overlay.width / 2, overlay.y + overlay.height / 2)
  await expect(player).toHaveAttribute('data-idle', 'false')
  const slider = seekSlider(player)
  const duration = await sliderValue(player, 'aria-valuemax')
  const track = slider.locator('xpath=ancestor::*[@data-slot="slider"]')
  const box = await track.boundingBox()
  const thumb = await slider.boundingBox()
  if (!box || !thumb) throw new Error('The movie timeline has no geometry.')
  await page.mouse.move(thumb.x + thumb.width / 2, thumb.y + thumb.height / 2)
  await page.mouse.down()
  await page.mouse.move(box.x + box.width * position / duration, box.y + box.height / 2)
  const target = await sliderValue(player)
  await page.mouse.up()
  return target
}

/** Resumes a paused movie, also when the overlay still offers Pause for it. */
async function resume(page: Page, player: Locator) {
  const overlay = await player.boundingBox()
  if (overlay) await page.mouse.move(overlay.x + overlay.width / 2, overlay.y + overlay.height / 3)
  const play = player.getByRole('button', { name: 'Play', exact: true })
  if (await play.count() === 0) {
    await player.getByRole('button', { name: 'Pause', exact: true }).click()
    await expect(play).toBeVisible({ timeout: 30_000 })
  }
  await play.click()
}

async function startMovie(page: Page, title: string, publicId: string, diagnostics: VideoDiagnostics) {
  await page.goto(`/movies/${publicId}`)
  await diagnostics.instrument(page)
  await installWaitingProbe(page)
  const before = await pageNow(page)
  await page.getByRole('heading', { name: title, exact: true })
    .locator('..')
    .getByRole('button', { name: 'Play', exact: true })
    .click()
  const player = page.getByRole('dialog', { name: title, exact: true })
  await expect(player).toBeVisible({ timeout: 60_000 })
  const log = await readWaitingLog(page)
  const clickAt = inputAfter(log, before, 'click')
  const mounted = log.samples.find(sample => sample.at >= clickAt && sample.mounted)
  return { player, before, startAcknowledgedMs: mounted ? Math.round(mounted.at - clickAt) : null }
}

/** Playback runs with no wait on screen and has moved by a second of picture. */
async function playingSteadily(page: Page, player: Locator) {
  await expect.poll(async () => {
    const state = await sourcePosition(page)
    return state.readyState >= 2 && !state.paused
  }, { timeout: WAIT_TIMEOUT_MS, message: 'The movie must play.' }).toBe(true)
  await expect(player.locator('div[role="status"]')).toHaveCount(0, { timeout: WAIT_TIMEOUT_MS })
  const from = (await sourcePosition(page)).position
  await expect.poll(async () => (await sourcePosition(page)).position - from, {
    timeout: 30_000,
    message: 'The movie must play steadily.',
  }).toBeGreaterThan(1)
}

function inputAfter(log: WaitingLog, before: number, kind: string) {
  const input = log.inputs.find(stamp => stamp.at >= before && stamp.kind === kind)
  if (!input) throw new Error(`No ${kind} input was stamped.`)
  return input.at
}

/** Waits until the wait that began after `before` has ended and returns the page's record. */
async function waitEnded(page: Page, before: number) {
  await expect.poll(async () => {
    const wait = waitAfter((await readWaitingLog(page)).samples, before)
    return wait?.endedAt ?? null
  }, { timeout: WAIT_TIMEOUT_MS, intervals: [100], message: 'The wait must end with a picture.' }).not.toBeNull()
  const log = await readWaitingLog(page)
  return { log, wait: waitAfter(log.samples, before)! }
}

/** The first frame presented after `after` that shows the source within `tolerance` seconds of `target`. */
function frameAt(log: WaitingLog, after: number, target: number, tolerance = 1) {
  return log.frames.find(frame => frame.at >= after && Math.abs(frame.sourceTime - target) <= tolerance) ?? null
}

/** The skip's acknowledgement on screen, its wait and its picture, measured from the input. */
function measureSkip(log: WaitingLog, wait: NonNullable<ReturnType<typeof waitAfter>>, inputAt: number, target: number) {
  const atTarget = (slider: number | null) => slider !== null && Math.abs(slider - target) <= 1
  // The elapsed time in the readout; a timeline drag moves only the thumb until the release commits it.
  const moved = log.samples.find(sample => sample.at >= inputAt && sample.readout?.startsWith(`${clock(target)} /`))
  const frame = frameAt(log, inputAt, target)
  return {
    target,
    acknowledgedMs: Math.round(wait.mountedAt - inputAt),
    movedMs: moved ? Math.round(moved.at - inputAt) : null,
    readout: moved?.readout ?? null,
    heldTarget: wait.samples.every(sample => atTarget(sample.slider)),
    placeholder: wait.samples[0]!.placeholder,
    waitMs: Math.round(wait.endedAt! - wait.mountedAt),
    inputToPictureMs: frame ? Math.round(frame.at - inputAt) : null,
    paintedSeconds: frame ? Number(frame.sourceTime.toFixed(3)) : null,
    spinner: wait.spinnerAt !== null,
    spinnerAfterMs: wait.spinnerAt === null ? null : Math.round(wait.spinnerAt - inputAt),
    lines: [...new Set(wait.samples.map(sample => sample.line).filter(line => line !== ''))],
    alert: wait.samples.some(sample => sample.alert),
  }
}

/** The signing and seek control answers between two moments, relative to the first. */
function answersBetween(log: WaitingLog, from: number, until: number) {
  return {
    answers: log.signs.filter(answer => answer.at >= from && answer.at <= until).map(answer => ({
      sentMs: Math.round(answer.sentAt - from), afterMs: Math.round(answer.at - from), status: answer.status,
      ready: answer.ready, stage: answer.stage, namesStage: answer.namesStage, generation: answer.generation,
      revision: answer.revision,
    })),
    positions: log.positions.filter(answer => answer.at >= from && answer.at <= until).map(answer => ({
      afterMs: Math.round(answer.at - from), acceptedGeneration: answer.acceptedGeneration,
    })),
  }
}

async function cleanUp(
  page: Page,
  context: BrowserContext,
  fixture: FixtureClient,
  run: string,
  diagnostics: VideoDiagnostics,
  testInfo: TestInfo,
  failures: unknown[],
) {
  await diagnostics.attach(testInfo, run).catch(error => failures.push(error))
  const log = await readWaitingLog(page).catch(() => null)
  if (log) {
    const path = testInfo.outputPath('playback-waiting-log.json')
    try {
      await writeFile(path, JSON.stringify({ ...log, frames: log.frames.slice(-600) }))
      await testInfo.attach('playback-waiting-log', { path, contentType: 'application/json' })
    } catch (error) {
      failures.push(error)
    }
  }
  // Leaving the page sends the close report; closing the context alone sends no pagehide.
  await page.goto('about:blank').catch(error => failures.push(error))
  await context.close().catch(error => failures.push(error))
  try {
    const cleanup = (await fixture.request({ op: 'cleanup', run })).receipt
    expect(cleanup.complete).toBe(true)
  } catch (error) {
    failures.push(error)
  }
  await fixture.close().catch(error => failures.push(error))
}

async function step(failures: unknown[], name: string, body: () => Promise<void>) {
  try {
    await test.step(name, body)
  } catch (error) {
    failures.push(error)
  }
}

test('copy delivery: a skip moves its time and placeholder at once and lands without a spinner @firefox', async ({
  browser,
  baseURL,
}, testInfo) => {
  test.setTimeout(600_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
  const run = `waiting-copy-${Date.now()}`
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
  const page = await context.newPage()
  const diagnostics = new VideoDiagnostics()
  diagnostics.observe(page, 'copy')
  const failures: unknown[] = []

  try {
    // The departure movie, 180 s of H.264 in Matroska, is the longest copy source the video fixture makes.
    const manifest = (await fixture.request<MovieManifest>({ op: 'create', run, delivery: 'copy', departure: true })).receipt
    await login(page, manifest.users[0]!)
    const { player, startAcknowledgedMs } = await startMovie(page, `Owned playback movie ${run}`, manifest.movie.publicId, diagnostics)
    reportWaiting(testInfo, { delivery: 'copy', input: 'Play', acknowledgedMs: startAcknowledgedMs })
    await playingSteadily(page, player)

    const skips: ReturnType<typeof measureSkip>[] = []
    for (let index = 0; index < 3; index++) {
      await step(failures, `arrow-key skip ${index + 1}`, async () => {
        const before = await pageNow(page)
        await player.press('ArrowRight')
        const { log, wait } = await waitEnded(page, before)
        const inputAt = inputAfter(log, before, 'keydown:ArrowRight')
        const shownBefore = log.samples.filter(sample => sample.at < inputAt && sample.slider !== null).at(-1)?.slider ?? 0
        const target = Math.min(shownBefore + 10, await sliderValue(player, 'aria-valuemax'))
        const skip = measureSkip(log, wait, inputAt, target)
        skips.push(skip)
        reportWaiting(testInfo, { delivery: 'copy', input: 'ArrowRight', ...skip })
        expect.soft(skip.acknowledgedMs, 'The waiting screen must cover the skip within 100 ms.').toBeLessThanOrEqual(ACKNOWLEDGED_MS)
        expect.soft(skip.movedMs, 'The time must move to the target within 100 ms.').not.toBeNull()
        expect.soft(skip.movedMs ?? Infinity).toBeLessThanOrEqual(ACKNOWLEDGED_MS)
        expect.soft(['preview', 'live']).toContain(skip.placeholder)
        expect.soft(skip.heldTarget, 'The time must stay at the target for the whole wait.').toBe(true)
        expect.soft(skip.inputToPictureMs, 'A frame at the target must be presented.').not.toBeNull()
        expect.soft(skip.spinner, 'A copy skip must land before the spinner appears.').toBe(false)
        expect.soft(skip.alert).toBe(false)
        await playingSteadily(page, player)
      })
    }

    await step(failures, 'timeline skip past the published copy', async () => {
      const before = await pageNow(page)
      // A skip near the end lies beyond what the copy has published, so the worker restarts the copy near it.
      const target = await dragTimeline(page, player, 150)
      const { log, wait } = await waitEnded(page, before)
      const inputAt = inputAfter(log, before, 'pointerup')
      const skip = measureSkip(log, wait, inputAt, target)
      skips.push(skip)
      reportWaiting(testInfo, { delivery: 'copy', input: 'timeline', ...skip })
      expect.soft(skip.acknowledgedMs, 'The waiting screen must cover the skip within 100 ms.').toBeLessThanOrEqual(ACKNOWLEDGED_MS)
      expect.soft(skip.movedMs ?? Infinity, 'The time must move to the target within 100 ms.').toBeLessThanOrEqual(ACKNOWLEDGED_MS)
      expect.soft(skip.inputToPictureMs, 'A frame at the target must be presented.').not.toBeNull()
      expect.soft(skip.spinner, 'A copy skip must land before the spinner appears.').toBe(false)
      expect.soft(skip.alert).toBe(false)
    })
    expect(skips).toHaveLength(4)
  } catch (error) {
    failures.push(error)
  } finally {
    await cleanUp(page, context, fixture, run, diagnostics, testInfo, failures)
  }
  if (failures.length > 0) throw new AggregateError(failures, 'Copy skip waiting checks or fixture cleanup failed.')
})

test('encoded delivery: a wait names the server stage, keeps a burst to its last target, honours pause and dims a quality change @firefox', async ({
  browser,
  baseURL,
}, testInfo) => {
  test.setTimeout(1_200_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
  const run = `waiting-encoded-${Date.now()}`
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, viewport: { width: 1280, height: 800 } })
  const page = await context.newPage()
  const diagnostics = new VideoDiagnostics()
  diagnostics.observe(page, 'encoded')
  const failures: unknown[] = []

  try {
    // 960 s of 4K HEVC: no browser here decodes it, so every skip waits for the encoder.
    const manifest = (await fixture.request<RecoveryManifest>({
      op: 'create', run, delivery: 'encoded', movieTranscodeRecovery: true,
    })).receipt
    await login(page, manifest.users[0]!)
    const { player, startAcknowledgedMs } = await startMovie(page, `Owned playback movie ${run}`, manifest.movie.publicId, diagnostics)
    reportWaiting(testInfo, { delivery: 'encoded', input: 'Play', acknowledgedMs: startAcknowledgedMs })
    await playingSteadily(page, player)

    await step(failures, 'a long skip names the stage of the current signing answer', async () => {
      const before = await pageNow(page)
      const target = await dragTimeline(page, player, 600)
      const { log, wait } = await waitEnded(page, before)
      const inputAt = inputAfter(log, before, 'pointerup')
      const skip = measureSkip(log, wait, inputAt, target)
      const checks = stageLineChecks(log, { cause: 'skip', target, startedAt: inputAt, inputAt, endedAt: wait.endedAt! })
      const stages = [...new Set(log.signs.filter(answer => answer.at >= inputAt && answer.at <= wait.endedAt!)
        .map(answer => answer.stage))]
      reportWaiting(testInfo, {
        delivery: 'encoded', input: 'timeline', ...skip, stages, lineChecks: checks.length,
        mismatches: checks.filter(check => check.shown !== check.expected).length,
        ...answersBetween(log, inputAt, wait.endedAt!),
      })
      expect.soft(skip.acknowledgedMs, 'The waiting screen must cover the skip within 100 ms.').toBeLessThanOrEqual(ACKNOWLEDGED_MS)
      expect.soft(skip.movedMs ?? Infinity, 'The time must move to the target within 100 ms.').toBeLessThanOrEqual(ACKNOWLEDGED_MS)
      expect.soft(skip.heldTarget, 'The time must stay at the target for the whole wait.').toBe(true)
      expect(skip.waitMs, 'The skip must wait long enough for the stage line.').toBeGreaterThan(LINE_DELAY_MS + 500)
      expect.soft(skip.spinnerAfterMs, 'The spinner must appear once the wait passes 0.5 s.').not.toBeNull()
      expect.soft(skip.spinnerAfterMs ?? 0).toBeGreaterThanOrEqual(SPINNER_DELAY_MS - 50)
      expect.soft(skip.spinnerAfterMs ?? Infinity).toBeLessThanOrEqual(SPINNER_DELAY_MS + 400)
      const lineAt = wait.samples.find(sample => sample.line !== '')?.at ?? null
      expect.soft(lineAt === null ? null : lineAt - inputAt, 'The stage line must appear once the wait passes 3 s.')
        .toBeGreaterThanOrEqual(LINE_DELAY_MS - 50)
      expect(checks.length, 'The line must be compared with the server stage at least once.').toBeGreaterThan(0)
      expect.soft(checks.filter(check => check.shown !== check.expected)).toEqual([])
      expect.soft(checks.some(check => check.stage !== null), 'A signing answer must name a stage during the wait.').toBe(true)
      expect.soft(skip.inputToPictureMs, 'A frame at the target must be presented.').not.toBeNull()
      expect.soft(skip.alert).toBe(false)
      await playingSteadily(page, player)
    })

    await step(failures, 'three right-arrow presses during a wait play only the last target', async () => {
      const before = await pageNow(page)
      const first = await dragTimeline(page, player, 200)
      await player.press('ArrowRight')
      await player.press('ArrowRight')
      await player.press('ArrowRight')
      const last = first + 30
      const { log, wait } = await waitEnded(page, before)
      const inputAt = inputAfter(log, before, 'pointerup')
      const presses = log.inputs.filter(input => input.at >= inputAt && input.kind === 'keydown:ArrowRight')
      const lastPress = presses.at(-1)!.at
      const moved = log.samples.find(sample => sample.at >= lastPress && sample.slider !== null
        && Math.abs(sample.slider - last) <= 1)
      const earlier = log.frames.filter(frame => frame.at >= inputAt && frame.at <= wait.endedAt!
        && frame.sourceTime >= first - 1 && frame.sourceTime < last - SEGMENT_SECONDS)
      const picture = frameAt(log, inputAt, last)
      const mountedNodes = new Set(log.samples.filter(sample => sample.at >= inputAt && sample.at < wait.endedAt!)
        .map(sample => sample.statusNodes))
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: 'timeline then three ArrowRight',
        first,
        last,
        presses: presses.length,
        movedAfterLastPressMs: moved ? Math.round(moved.at - lastPress) : null,
        waitMs: Math.round(wait.endedAt! - wait.mountedAt),
        earlierTargetFrames: earlier.length,
        paintedSeconds: picture ? Number(picture.sourceTime.toFixed(3)) : null,
        remounts: mountedNodes.size - 1,
      })
      expect(presses).toHaveLength(3)
      expect.soft(presses.every(press => press.at < wait.endedAt!), 'The presses must land during the wait.').toBe(true)
      expect.soft(moved, 'The time must move to the last target.').toBeDefined()
      expect.soft(moved ? moved.at - lastPress : Infinity).toBeLessThanOrEqual(ACKNOWLEDGED_MS)
      expect.soft(mountedNodes.size, 'The waiting screen must stay up through the burst without remounting.').toBe(1)
      expect.soft(earlier, 'No frame from an earlier target may be presented.').toEqual([])
      expect.soft(picture, 'Playback must start at the last target.').not.toBeNull()
      expect.soft(wait.samples.some(sample => sample.alert)).toBe(false)
      await playingSteadily(page, player)
    })

    await step(failures, 'a pause during a wait brings the picture at the target paused', async () => {
      const before = await pageNow(page)
      const target = await dragTimeline(page, player, 450)
      await player.press('k')
      const { log, wait } = await waitEnded(page, before)
      const inputAt = inputAfter(log, before, 'pointerup')
      const pausedAt = inputAfter(log, inputAt, 'keydown:k')
      const picture = frameAt(log, inputAt, target)
      const state = await sourcePosition(page)
      // The element holds its first frame paused while the player applies the session's state, so
      // the pause is judged once that state has had time to land.
      await page.waitForTimeout(PAUSE_SETTLE_MS)
      const settled = await sourcePosition(page)
      const session = (await authenticatedGet<{ data: PlaybackSnapshotResource }>(page, '/api/session/snapshot')).data
      const control = await player.getByRole('button', { name: /^(Play|Pause)$/ }).first().getAttribute('aria-label')
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: 'timeline then k',
        control,
        session: { desired: session.desiredState, observed: session.observedState, playback: session.playbackState },
        target,
        pauseAfterInputMs: Math.round(pausedAt - inputAt),
        waitMs: Math.round(wait.endedAt! - wait.mountedAt),
        paintedSeconds: picture ? Number(picture.sourceTime.toFixed(3)) : null,
        paused: state.paused,
        position: Number(state.position.toFixed(3)),
        settled: { paused: settled.paused, position: Number(settled.position.toFixed(3)) },
      })
      expect.soft(pausedAt, 'The pause must land during the wait.').toBeLessThan(wait.endedAt!)
      expect.soft(picture, 'A frame at the target must be presented.').not.toBeNull()
      expect.soft(state.paused, 'The picture must arrive paused.').toBe(true)
      expect.soft(settled.paused, 'The picture must stay paused.').toBe(true)
      expect.soft(Math.abs(settled.position - target)).toBeLessThanOrEqual(1)
      expect.soft(session.desiredState, 'The session must hold the pause.').toBe('paused')
      await expect.soft(player.getByRole('button', { name: 'Play', exact: true }),
        'The overlay must offer Play once the paused picture arrives.').toBeVisible()
      expect.soft(wait.samples.some(sample => sample.alert)).toBe(false)
      await resume(page, player)
      await playingSteadily(page, player)
    })

    await step(failures, 'a quality change dims the captured frame until the new picture plays', async () => {
      const before = await pageNow(page)
      await player.getByRole('button', { name: 'Settings', exact: true }).click()
      const quality = player.getByRole('combobox', { name: 'Quality', exact: true })
      const current = (await quality.textContent()) ?? ''
      const choice = current.includes('720p') ? '480p' : '720p'
      const height = Number(choice.replace('p', ''))
      await quality.click()
      const chosen = await pageNow(page)
      await page.getByRole('option', { name: choice, exact: true }).click()
      await player.getByRole('button', { name: 'Close panel', exact: true }).click()
      const { log, wait } = await waitEnded(page, chosen)
      // A select item commits on pointer release.
      const inputAt = inputAfter(log, chosen, 'pointerup')
      const captured = wait.samples.findIndex(sample => sample.placeholder === 'captured')
      // The player has taken the change once the select shows the requested quality.
      const taken = log.samples.find(sample => sample.at >= inputAt && sample.quality?.includes(choice))
      const capture = log.captures.find(draw => draw.at >= inputAt)
      const replaced = log.frames.find(frame => frame.at >= inputAt && frame.height === height)
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: `quality ${choice}`,
        from: current,
        acknowledgedMs: Math.round(wait.mountedAt - inputAt),
        firstPlaceholder: wait.samples[0]!.placeholder,
        spinnerAfterMs: wait.spinnerAt === null ? null : Math.round(wait.spinnerAt - inputAt),
        selectShowsChoiceAfterMs: taken ? Math.round(taken.at - inputAt) : null,
        frameDrawAfterMs: capture ? Math.round(capture.at - inputAt) : null,
        frameDrawMs: capture ? Math.round(capture.durationMs) : null,
        capturedAfterMs: captured < 0 ? null : Math.round(wait.samples[captured]!.at - inputAt),
        placeholders: wait.samples.map(sample => sample.placeholder),
        waitMs: Math.round(wait.endedAt! - wait.mountedAt),
        newPictureAfterEndMs: replaced ? Math.round(replaced.at - wait.endedAt!) : null,
        lines: [...new Set(wait.samples.map(sample => sample.line).filter(line => line !== ''))],
        settingsOpenedBeforeMs: Math.round(chosen - before),
      })
      expect.soft(wait.mountedAt - inputAt, 'The waiting screen must cover the change within 100 ms.').toBeLessThanOrEqual(ACKNOWLEDGED_MS)
      expect.soft(captured, 'The captured frame must show during the change.').toBeGreaterThanOrEqual(0)
      expect.soft(wait.samples.slice(Math.max(captured, 0)).every(sample => sample.placeholder === 'captured'),
        'The captured frame must stay until the wait ends.').toBe(true)
      expect.soft(replaced, `A ${height}p frame must be presented.`).toBeTruthy()
      expect.soft(replaced ? Math.abs(replaced.at - wait.endedAt!) : Infinity, 'The wait must end at the new picture.')
        .toBeLessThanOrEqual(250)
      expect.soft(wait.samples.some(sample => sample.alert)).toBe(false)
      await playingSteadily(page, player)
      expect.soft((await sourcePosition(page)).height).toBe(height)
    })

  } catch (error) {
    failures.push(error)
  } finally {
    await cleanUp(page, context, fixture, run, diagnostics, testInfo, failures)
  }
  if (failures.length > 0) throw new AggregateError(failures, 'Encoded waiting checks or fixture cleanup failed.')
})

/** The preview's video slots, from the deployment profile its media workers run with. */
function videoSlots(): number {
  const output = execFileSync('php', [
    'scripts/dev-environment.php', 'exec', '--', 'php', 'bin/console', 'app:deployment:profile:show', '--json',
  ], { cwd: resolve(import.meta.dirname, '../../../../..'), encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], timeout: 120_000 })
  const profile = JSON.parse(output) as { limits: { videoSlots: number } }
  return profile.limits.videoSlots
}

/** Starts the movie for another member; its media takes one or more video slots once a worker accepts it. */
async function startHolder(browser: Browser, baseURL: string, user: FixtureUser, title: string, publicId: string) {
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
  const page = await context.newPage()
  await login(page, user)
  await page.goto(`/movies/${publicId}`)
  await page.getByRole('heading', { name: title, exact: true })
    .locator('..')
    .getByRole('button', { name: 'Play', exact: true })
    .click()
  await expect(page.getByRole('dialog', { name: title, exact: true })).toBeVisible({ timeout: 60_000 })
  return { context, page }
}

test('a start with every video slot busy says it is starting, then that it waits for a free slot @firefox', async ({
  browser,
  baseURL,
}, testInfo) => {
  test.setTimeout(1_200_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const slots = videoSlots()
  const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
  const run = `waiting-busy-${Date.now()}`
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
  const page = await context.newPage()
  const diagnostics = new VideoDiagnostics()
  diagnostics.observe(page, 'busy-start')
  const holders: { context: BrowserContext; page: Page }[] = []
  const failures: unknown[] = []
  const occupied = async () => {
    const jobs = (await fixture.request<{ jobs: FixtureJob[] }>({ op: 'inspect', run })).receipt.jobs
    return jobs.filter(job => job.outcome === 'accepted' || job.outcome === 'ready').length
  }
  const release = async () => {
    for (const holder of holders.splice(0)) {
      await holder.page.goto('about:blank').catch(error => failures.push(error))
      await holder.context.close().catch(error => failures.push(error))
    }
  }

  try {
    const manifest = (await fixture.request<RecoveryManifest>({
      op: 'create', run, delivery: 'encoded', movieTranscodeRecovery: true,
    })).receipt
    const title = `Owned playback movie ${run}`
    const others = manifest.users.slice(1)
    expect(others.length, 'The fixture must have a member for every slot.').toBeGreaterThanOrEqual(slots)
    // Other members' playback fills every video slot; each start encodes at least one rendition.
    const filling: { holder: number; occupied: number; plays: boolean }[] = []
    for (const user of others) {
      if (await occupied() >= slots) break
      const holder = await startHolder(browser, baseURL, user, title, manifest.movie.publicId)
      holders.push(holder)
      const plays = () => holder.page.evaluate(() => Array.from(document.querySelectorAll('video'))
        .some(video => video.readyState >= 2 && !video.paused))
      // A holder's session holds a slot once a media worker accepts its execution, before its picture plays.
      try {
        await expect.poll(occupied, {
          timeout: WAIT_TIMEOUT_MS,
          message: 'A slot holder\'s execution must be accepted.',
        }).toBeGreaterThanOrEqual(Math.min(slots, holders.length))
      } catch (error) {
        const jobs = (await fixture.request<{ jobs: FixtureJob[] }>({ op: 'inspect', run })).receipt.jobs
        reportWaiting(testInfo, {
          scenario: 'busy start',
          stalledHolder: holders.length,
          filling,
          holderStatus: await holder.page.locator('[role="status"], [role="alert"]').allTextContents(),
          jobs: jobs.map(job => job.outcome),
        })
        throw error
      }
      filling.push({ holder: holders.length, occupied: await occupied(), plays: await plays() })
    }
    const held = await occupied()
    reportWaiting(testInfo, { scenario: 'busy start', slots, holders: holders.length, occupiedByFixture: held, filling })
    expect(held, 'Every video slot must be held before the start.').toBeGreaterThanOrEqual(slots)

    await login(page, manifest.users[0]!)
    const { player, before } = await startMovie(page, title, manifest.movie.publicId, diagnostics)
    await expect.poll(async () => (await readWaitingLog(page)).signs.some(answer => answer.at >= before
      && answer.status === 503), {
      timeout: 60_000,
      message: 'The start must be answered busy while every video slot is held.',
    }).toBe(true)
    const busy = await readWaitingLog(page)
    const busyAnswer = busy.signs.find(answer => answer.at >= before && answer.status === 503)!
    reportWaiting(testInfo, {
      scenario: 'busy start',
      firstBusyAnswer: { afterMs: Math.round(busyAnswer.at - before), stage: busyAnswer.stage, namesStage: busyAnswer.namesStage },
    })
    expect.soft(busyAnswer.stage, 'The busy answer must name the slot wait.').toBe('awaiting_video_slot')
    await expect.soft(player.locator('div[role="status"]')).toHaveText('Waiting for a free video slot…', { timeout: 5_000 })
    await release()

    const { log, wait } = await waitEnded(page, before)
    const clickAt = inputAfter(log, before, 'click')
    const firstBusy = log.signs.find(answer => answer.at >= clickAt && answer.status === 503)!
    const checks = stageLineChecks(log, { cause: 'start', target: null, startedAt: clickAt, inputAt: clickAt, endedAt: wait.endedAt! })
    const startingLine = log.samples.find(sample => sample.at >= clickAt && sample.line === 'Starting the video…')
    reportWaiting(testInfo, {
      scenario: 'busy start',
      acknowledgedMs: Math.round(wait.mountedAt - clickAt),
      placeholder: wait.samples[0]!.placeholder,
      covered: wait.samples[0]!.covered,
      startingLineAfterMs: startingLine ? Math.round(startingLine.at - clickAt) : null,
      firstBusyAnswerAfterMs: Math.round(firstBusy.at - clickAt),
      ...answersBetween(log, clickAt, wait.endedAt!),
      lines: [...new Set(wait.samples.map(sample => sample.line).filter(line => line !== ''))],
      lineChecks: checks.length,
      waitMs: Math.round(wait.endedAt! - wait.mountedAt),
      busyAnswersBeforeRelease: busy.signs.filter(answer => answer.status === 503).length,
    })
    expect.soft(wait.mountedAt - clickAt, 'The player must open with the waiting screen within 100 ms of Play.')
      .toBeLessThanOrEqual(ACKNOWLEDGED_MS)
    expect.soft(wait.samples[0]!.covered, 'A start covers the player until its first picture.').toBe(true)
    expect.soft(startingLine, 'The line must say the video is starting before the slot wait is known.').toBeDefined()
    expect.soft(startingLine ? startingLine.at : Infinity).toBeLessThan(firstBusy.at)
    expect.soft(checks.filter(check => check.shown !== check.expected)).toEqual([])
    expect.soft(checks.some(check => check.stage === 'awaiting_video_slot')).toBe(true)
    expect.soft(wait.samples.some(sample => sample.alert)).toBe(false)
    await playingSteadily(page, player)
  } catch (error) {
    failures.push(error)
  } finally {
    await release()
    await cleanUp(page, context, fixture, run, diagnostics, testInfo, failures)
  }
  if (failures.length > 0) throw new AggregateError(failures, 'Busy start waiting checks or fixture cleanup failed.')
})

interface IntroSeason {
  seasonId: string
  seasonNumber: number
  seriesTitle: string
}

interface IntroRow {
  placementId: string
  episodeId: string
  videoFileId: string
}

/** Marks the fixture's first episode as having an intro from its start to `end`, as an administrator corrects it. */
async function markIntro({ manifest, admin }: VideoFixtureScope, end: number) {
  const settings = await authenticatedGet<{ data: { seasons: IntroSeason[] } }>(
    admin, `/api/admin/library/${manifest.library.publicId}/intro-analysis`,
  )
  const season = settings.data.seasons.find(value =>
    value.seasonNumber === manifest.season.number && value.seriesTitle === manifest.series.name)
  if (!season) throw new Error('The fixture season has no intro analysis.')
  const path = `/api/admin/library/${manifest.library.publicId}/season/${season.seasonId}/intro`
  const rows = await authenticatedGet<{ data: { episodes: IntroRow[] } }>(admin, path)
  const row = rows.data.episodes.find(value =>
    value.episodeId === manifest.episodes.first.publicId && value.videoFileId === manifest.span.videoPublicId)
  if (!row) throw new Error('The fixture episode has no intro row.')
  await admin.evaluate(async ({ path, body }) => {
    const modulePath = '/src/shared/api-client/axios-instance.ts'
    const { AXIOS_INSTANCE } = await import(/* @vite-ignore */ modulePath) as {
      AXIOS_INSTANCE: { put(path: string, body: unknown): Promise<unknown> }
    }
    await AXIOS_INSTANCE.put(path, body)
  }, { path: `${path}/${row.episodeId}/placements/${row.placementId}`, body: { noIntro: false, startSeconds: 0, endSeconds: end } })
}

test('Skip Intro moves the time and placeholder to the intro end at once @firefox', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(360_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const introEnd = 10
  await withVideoFixture(browser, baseURL, { delivery: 'encoded' }, async (scope) => {
    const { member, manifest } = scope
    await markIntro(scope, introEnd)
    await spaNavigate(member)(`/tv/shows?library=${manifest.library.publicId}`)
    await member.getByRole('link', { name: manifest.series.name, exact: true }).click()
    const row = member.getByRole('tabpanel').getByRole('listitem').filter({
      has: member.getByRole('link', { name: manifest.episodes.first.name, exact: true }),
    })
    await installWaitingProbe(member)
    await row.getByRole('button', { name: `Play ${manifest.episodes.first.name}`, exact: true }).click()
    const dialog = member.getByRole('dialog', { name: manifest.episodes.first.name, exact: true })
    await expect(dialog).toBeVisible({ timeout: 60_000 })
    await playingSteadily(member, dialog)
    const skip = dialog.getByRole('button', { name: 'Skip Intro', exact: true })
    await expect(skip).toBeEnabled()
    const before = await pageNow(member)
    await skip.click()
    const { log, wait } = await waitEnded(member, before)
    const inputAt = inputAfter(log, before, 'pointerup')
    const measured = measureSkip(log, wait, inputAt, introEnd)
    reportWaiting(testInfo, { delivery: 'encoded', input: 'Skip Intro', ...measured })
    expect.soft(measured.acknowledgedMs, 'The waiting screen must cover the skip within 100 ms.').toBeLessThanOrEqual(ACKNOWLEDGED_MS)
    expect.soft(measured.movedMs ?? Infinity, 'The time must move to the intro end within 100 ms.').toBeLessThanOrEqual(ACKNOWLEDGED_MS)
    expect.soft(['preview', 'live']).toContain(measured.placeholder)
    expect.soft(measured.heldTarget, 'The time must stay at the intro end for the whole wait.').toBe(true)
    expect.soft(measured.inputToPictureMs, 'A frame at the intro end must be presented.').not.toBeNull()
    expect.soft(measured.alert).toBe(false)
  })
})
