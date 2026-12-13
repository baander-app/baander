import { execFileSync } from 'node:child_process'
import { writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import { expect, test, type Browser, type BrowserContext, type Locator, type Page, type Route, type TestInfo } from '@playwright/test'
import type { PlaybackSnapshotResource } from '../../../src/shared/api-client/gen/endpoints'
import {
  FixtureClient,
  login,
  type FixtureManifest,
  type FixtureUser,
} from '../live-updates/capacity-fixtures'
import { appRequest, newAppContext, PRODUCTION_BUNDLE, serveProductionBundle } from '../production-bundle'
import {
  clock,
  expectedLine,
  installMediaHold,
  installWaitingProbe,
  readWaitingLog,
  sourcePosition,
  stageLineChecks,
  waitAfter,
  type HeldRequest,
  type LineCheck,
  type MediaHold,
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
const LONG_DELAY_MS = 30_000
const LONG_LINE = 'This is taking longer than usual…'
// The encoder's CMAF segments and the stream copy's DASH segments are both six seconds long.
const SEGMENT_SECONDS = 6
const WAIT_TIMEOUT_MS = 180_000
const PAUSE_SETTLE_MS = 2_000
// A playback session command lives 20 s; a seek held past that must already have been answered.
const COMMAND_LIFETIME_MS = 20_000
const HELD_SKIP_MS = 22_000
// How long an error may follow the end of a failed wait.
const ERROR_SETTLE_MS = 2_000
// The tolerance of a wait's end against the frame that ends it, as the quality change measures it.
const PICTURE_TOLERANCE_MS = 250

function reportWaiting(testInfo: TestInfo, measurement: Record<string, unknown>) {
  const line = JSON.stringify({
    browser: testInfo.project.name, bundle: PRODUCTION_BUNDLE ? 'production' : 'development', ...measurement,
  })
  console.log(`PLAYBACK_WAITING ${line}`)
  testInfo.annotations.push({ type: 'playback-waiting', description: line })
}

/**
 * Asserts an acknowledgement within 100 ms of its input with the production bundle only: on the
 * dev server React's development build alone takes longer than that per input. A missing
 * acknowledgement fails in both modes, and `reportWaiting` reports the time in both.
 */
function expectAcknowledged(milliseconds: number | null, message: string) {
  if (milliseconds === null) expect.soft(milliseconds, message).not.toBeNull()
  else if (PRODUCTION_BUNDLE) expect.soft(milliseconds, message).toBeLessThanOrEqual(ACKNOWLEDGED_MS)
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
  // The adapter diagnostics wrap the dev server's modules, which the production bundle does not export.
  if (!PRODUCTION_BUNDLE) await diagnostics.instrument(page)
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

test('copy delivery: a skip moves its time and placeholder at once and lands at its target @firefox', async ({
  browser,
  baseURL,
}, testInfo) => {
  test.setTimeout(600_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
  const run = `waiting-copy-${Date.now()}`
  const context = await newAppContext(browser, { baseURL, ignoreHTTPSErrors: true })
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
        expectAcknowledged(skip.acknowledgedMs, 'The waiting screen must cover the skip within 100 ms.')
        expectAcknowledged(skip.movedMs, 'The time must move to the target within 100 ms.')
        expect.soft(['preview', 'live']).toContain(skip.placeholder)
        expect.soft(skip.heldTarget, 'The time must stay at the target for the whole wait.').toBe(true)
        expect.soft(skip.inputToPictureMs, 'A frame at the target must be presented.').not.toBeNull()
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
      expectAcknowledged(skip.acknowledgedMs, 'The waiting screen must cover the skip within 100 ms.')
      expectAcknowledged(skip.movedMs, 'The time must move to the target within 100 ms.')
      expect.soft(skip.inputToPictureMs, 'A frame at the target must be presented.').not.toBeNull()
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
  const context = await newAppContext(browser, { baseURL, ignoreHTTPSErrors: true, viewport: { width: 1280, height: 800 } })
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
      expectAcknowledged(skip.acknowledgedMs, 'The waiting screen must cover the skip within 100 ms.')
      expectAcknowledged(skip.movedMs, 'The time must move to the target within 100 ms.')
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
      expectAcknowledged(moved ? moved.at - lastPress : null, 'The time must move to the last target within 100 ms.')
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
      const session = (await appRequest<{ data: PlaybackSnapshotResource }>(page, 'get', '/api/session/snapshot')).data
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
      expectAcknowledged(wait.mountedAt - inputAt, 'The waiting screen must cover the change within 100 ms.')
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
  const context = await newAppContext(browser, { baseURL, ignoreHTTPSErrors: true })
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
  const context = await newAppContext(browser, { baseURL, ignoreHTTPSErrors: true })
  const page = await context.newPage()
  const diagnostics = new VideoDiagnostics()
  diagnostics.observe(page, 'busy-start')
  const holders: { context: BrowserContext; page: Page }[] = []
  const failures: unknown[] = []
  const occupied = async () => {
    const jobs = (await fixture.request<{ jobs: FixtureJob[] }>({ op: 'inspect', run })).receipt.jobs
    return jobs.filter(job => job.outcome === 'accepted' || job.outcome === 'ready').length
  }
  // A holder leaves its page as a closed tab does: the close report and the stream release go out
  // as keepalive requests. Closing the context at once aborts them in flight, and the server then
  // frees the slot only when the holder's playback registration lapses, a minute or more later.
  const left: BrowserContext[] = []
  const release = async () => {
    for (const holder of holders.splice(0)) {
      await holder.page.goto('about:blank').catch(error => failures.push(error))
      left.push(holder.context)
    }
  }
  const closeHolders = async () => {
    for (const holder of left.splice(0)) await holder.close().catch(error => failures.push(error))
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
    expectAcknowledged(wait.mountedAt - clickAt, 'The player must open with the waiting screen within 100 ms of Play.')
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
    await closeHolders()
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
  const settings = await appRequest<{ data: { seasons: IntroSeason[] } }>(
    admin, 'get', `/api/admin/library/${manifest.library.publicId}/intro-analysis`,
  )
  const season = settings.data.seasons.find(value =>
    value.seasonNumber === manifest.season.number && value.seriesTitle === manifest.series.name)
  if (!season) throw new Error('The fixture season has no intro analysis.')
  const path = `/api/admin/library/${manifest.library.publicId}/season/${season.seasonId}/intro`
  const rows = await appRequest<{ data: { episodes: IntroRow[] } }>(admin, 'get', path)
  const row = rows.data.episodes.find(value =>
    value.episodeId === manifest.episodes.first.publicId && value.videoFileId === manifest.span.videoPublicId)
  if (!row) throw new Error('The fixture episode has no intro row.')
  await appRequest(admin, 'put', `${path}/${row.episodeId}/placements/${row.placementId}`,
    { noIntro: false, startSeconds: 0, endSeconds: end })
}

test('Skip Intro moves the time and placeholder to the intro end at once @firefox', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(360_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const introEnd = 10
  await withVideoFixture(browser, baseURL, { delivery: 'encoded', prepareMemberContext: serveProductionBundle }, async (scope) => {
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
    expectAcknowledged(measured.acknowledgedMs, 'The waiting screen must cover the skip within 100 ms.')
    expectAcknowledged(measured.movedMs, 'The time must move to the intro end within 100 ms.')
    expect.soft(['preview', 'live']).toContain(measured.placeholder)
    expect.soft(measured.heldTarget, 'The time must stay at the intro end for the whole wait.').toBe(true)
    expect.soft(measured.inputToPictureMs, 'A frame at the intro end must be presented.').not.toBeNull()
    expect.soft(measured.alert).toBe(false)
  })
})

const BACKDROP_URL = 'https://images.baander.app/playback-waiting/backdrop.svg'
const BACKDROP_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="720">'
  + '<rect width="1280" height="720" fill="#c2410c"/></svg>'

/** Answers with the server's JSON answer after `change`, keeping its status and headers. */
async function rewriteJson<T>(route: Route, change: (body: T) => T) {
  const response = await route.fetch()
  if (!response.ok()) {
    await route.fulfill({ response })
    return
  }
  // The new body has its own length, and the fetch has already decoded the old one.
  const headers = Object.fromEntries(Object.entries(response.headers())
    .filter(([name]) => !['content-length', 'content-encoding'].includes(name.toLowerCase())))
  await route.fulfill({ status: response.status(), headers, json: change(await response.json() as T) })
}

/**
 * Gives a fixture title a backdrop and takes its video's timeline preview away, as a disc title
 * has none. `titlePath` is the API path of the movie or series answer that carries the backdrop.
 * Both answers come from the preview with only those fields changed, and the backdrop is served
 * here, so no request leaves for the image host.
 */
async function presentWithBackdropWithoutPreview(page: Page, titlePath: string, videoPublicId: string) {
  let backdropRequests = 0
  await page.route(BACKDROP_URL, async (route) => {
    backdropRequests++
    await route.fulfill({ status: 200, contentType: 'image/svg+xml', body: BACKDROP_SVG })
  })
  await page.route(url => url.pathname === titlePath, async (route) => {
    if (route.request().method() !== 'GET') {
      await route.fallback()
      return
    }
    await rewriteJson<{ data: Record<string, unknown> }>(route, body => ({
      ...body, data: { ...body.data, backdropUrl: BACKDROP_URL },
    }))
  })
  await page.route(url => url.pathname === `/api/videos/${videoPublicId}/playback-information`, async (route) => {
    await rewriteJson<{ data: { preview: Record<string, unknown> } }>(route, body => ({
      ...body, data: { ...body.data, preview: { ...body.data.preview, state: 'unavailable', url: null, count: 0 } },
    }))
  })
  return () => backdropRequests
}

/** Ends the member's transcode session as another of its clients would: the server cancels it. */
async function cancelTranscodeSession(page: Page, sessionId: string) {
  await appRequest(page, 'delete', `/api/transcode/sessions/${encodeURIComponent(sessionId)}`)
}

/** How many media requests of each kind the hold held or failed, by outcome and file name. */
function heldSummary(requests: HeldRequest[]) {
  const counts: Record<string, number> = {}
  for (const { path, outcome } of requests) {
    const key = `${outcome} ${path.slice(path.lastIndexOf('/') + 1)}`
    counts[key] = (counts[key] ?? 0) + 1
  }
  return counts
}

/**
 * Polls until the line of the skip to `target` names a stage the server reported for that skip,
 * and returns that comparison, or null once the wait that began after `before` has ended first.
 */
async function namedStage(page: Page, before: number, target: number, inputAt: number): Promise<LineCheck | null> {
  const deadline = Date.now() + WAIT_TIMEOUT_MS
  while (Date.now() < deadline) {
    const log = await readWaitingLog(page)
    const named = stageLineChecks(log, { cause: 'skip', target, startedAt: inputAt, inputAt, endedAt: log.now })
      .findLast(check => check.stage !== null && check.shown === check.expected)
    if (named) return named
    if (waitAfter(log.samples, before)?.endedAt != null) return null
    await page.waitForTimeout(100)
  }
  return null
}

/** A wait that failed at `failedAt`: when its long line showed, and what replaced the screen. */
function measureFailure(log: WaitingLog, before: number, inputAt: number, failedAt: number) {
  const wait = waitAfter(log.samples, before)
  const longLine = wait?.samples.find(sample => sample.line === LONG_LINE) ?? null
  const alert = log.samples.find(sample => sample.at >= inputAt && sample.alert) ?? null
  return {
    longLineAfterMs: longLine ? Math.round(longLine.at - inputAt) : null,
    failedAfterMs: Math.round(failedAt - inputAt),
    waitEndedAfterFailureMs: wait?.endedAt == null ? null : Math.round(wait.endedAt - failedAt),
    alertAfterFailureMs: alert ? Math.round(alert.at - failedAt) : null,
    alertText: alert?.alertText ?? null,
    screenBesideAlert: log.samples.filter(sample => sample.at >= inputAt && sample.mounted && sample.alert).length,
    linesAfterAlert: alert
      ? [...new Set(log.samples.filter(sample => sample.at >= alert.at).map(sample => sample.line).filter(line => line !== ''))]
      : [],
  }
}

test('encoded delivery: a start shows the backdrop, a newer skip drops the older stage, a skip held past 20 s lands, and waits past 30 s give way to the error @firefox', async ({
  browser,
  baseURL,
}, testInfo) => {
  test.setTimeout(1_200_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
  const run = `waiting-long-${Date.now()}`
  const context = await newAppContext(browser, { baseURL, ignoreHTTPSErrors: true, viewport: { width: 1280, height: 800 } })
  const page = await context.newPage()
  const diagnostics = new VideoDiagnostics()
  diagnostics.observe(page, 'long-waits')
  const failures: unknown[] = []
  let media: MediaHold | null = null

  try {
    // 960 s of 4K HEVC: no browser here decodes it, so every skip waits for the encoder.
    const manifest = (await fixture.request<RecoveryManifest>({
      op: 'create', run, delivery: 'encoded', movieTranscodeRecovery: true,
    })).receipt
    const title = `Owned playback movie ${run}`
    const backdropRequests = await presentWithBackdropWithoutPreview(page, `/api/movies/${manifest.movie.publicId}`, manifest.video.publicId)
    const hold = await installMediaHold(page)
    media = hold
    await login(page, manifest.users[0]!)
    const start = await startMovie(page, title, manifest.movie.publicId, diagnostics)
    const player = start.player
    const status = () => player.locator('div[role="status"]')

    await step(failures, 'a start from the beginning shows the backdrop until the first picture', async () => {
      const { log, wait } = await waitEnded(page, start.before)
      const clickAt = inputAfter(log, start.before, 'click')
      const picture = log.frames.find(frame => frame.at >= clickAt) ?? null
      const waitMs = Math.round(wait.endedAt! - wait.mountedAt)
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: 'Play',
        scenario: 'start with backdrop',
        acknowledgedMs: Math.round(wait.mountedAt - clickAt),
        placeholders: [...new Set(wait.samples.map(sample => sample.placeholder))],
        pictures: [...new Set(wait.samples.map(sample => sample.pictureSource))],
        covered: wait.samples.every(sample => sample.covered),
        backdropRequests: backdropRequests(),
        spinnerAfterMs: wait.spinnerAt === null ? null : Math.round(wait.spinnerAt - clickAt),
        lines: [...new Set(wait.samples.map(sample => sample.line).filter(line => line !== ''))],
        waitMs,
        pictureAfterEndMs: picture ? Math.round(picture.at - wait.endedAt!) : null,
      })
      expect.soft(wait.samples.filter(sample => sample.pictureSource !== BACKDROP_URL),
        'The backdrop must show for the whole start.').toEqual([])
      expect.soft(wait.samples.every(sample => sample.covered), 'A start covers the player until its first picture.').toBe(true)
      expect.soft(waitMs, 'The start must wait long enough for the spinner.').toBeGreaterThan(SPINNER_DELAY_MS + 100)
      expect.soft(wait.spinnerAt, 'The spinner must show over the backdrop once the wait passes 0.5 s.').not.toBeNull()
      expect.soft(picture, 'A first picture must be presented.').not.toBeNull()
      expect.soft(picture ? Math.abs(picture.at - wait.endedAt!) : Infinity, 'The backdrop must give way at the first picture.')
        .toBeLessThanOrEqual(PICTURE_TOLERANCE_MS)
      expect.soft(wait.samples.some(sample => sample.alert)).toBe(false)
      await playingSteadily(page, player)
    })

    await step(failures, 'a newer skip during a wait never shows the older request\'s stage', async () => {
      const before = await pageNow(page)
      const first = await dragTimeline(page, player, 600)
      const firstInputAt = inputAfter(await readWaitingLog(page), before, 'pointerup')
      const named = await namedStage(page, before, first, firstInputAt)
      if (!named) throw new Error('The first skip ended before its line named a stage the server reported for it.')
      const between = await pageNow(page)
      const second = await dragTimeline(page, player, 300)
      const { log, wait } = await waitEnded(page, before)
      const secondInputAt = inputAfter(log, between, 'pointerup')
      const after = wait.samples.filter(sample => sample.at >= secondInputAt)
      const retargeted = after.find(sample => sample.readout?.startsWith(`${clock(second)} /`)) ?? null
      // The wait keeps the first input's start time; only answers after the second skip's acceptance count.
      const checks = stageLineChecks(log, {
        cause: 'skip', target: second, startedAt: firstInputAt, inputAt: secondInputAt, endedAt: wait.endedAt!,
      }).filter(check => check.at >= secondInputAt)
      const earlier = log.frames.filter(frame => frame.at >= firstInputAt && frame.at <= wait.endedAt!
        && Math.abs(frame.sourceTime - first) < SEGMENT_SECONDS)
      const picture = frameAt(log, secondInputAt, second)
      const nodes = new Set(wait.samples.map(sample => sample.statusNodes))
      const placeholders = [...new Set(wait.samples.map(sample => sample.placeholder))]
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: 'timeline, then timeline during the wait',
        scenario: 'newer skip',
        first,
        second,
        firstStage: { stage: named.stage, line: named.shown, afterMs: Math.round(named.at - firstInputAt) },
        secondAfterFirstMs: Math.round(secondInputAt - firstInputAt),
        retargetLine: retargeted?.line ?? null,
        retargetAfterMs: retargeted ? Math.round(retargeted.at - secondInputAt) : null,
        linesAfterSecond: [...new Set(after.map(sample => sample.line).filter(line => line !== ''))],
        lineChecks: checks.length,
        mismatches: checks.filter(check => check.shown !== check.expected),
        placeholders,
        spinnerAfterMs: wait.spinnerAt === null ? null : Math.round(wait.spinnerAt - firstInputAt),
        remounts: nodes.size - 1,
        waitMs: Math.round(wait.endedAt! - wait.mountedAt),
        earlierTargetFrames: earlier.length,
        paintedSeconds: picture ? Number(picture.sourceTime.toFixed(3)) : null,
        ...answersBetween(log, secondInputAt, wait.endedAt!),
      })
      expect(secondInputAt, 'The second skip must land while the first still waits.').toBeLessThan(wait.endedAt!)
      expect.soft(after.filter(sample => sample.line.includes(clock(first))), 'The line must never name the first target again.')
        .toEqual([])
      expect.soft(retargeted?.line, 'The line must name the new target at once, without the first request\'s stage.')
        .toBe(expectedLine('skip', null, second))
      expectAcknowledged(retargeted ? retargeted.at - secondInputAt : null, 'The line must name the new target within 100 ms.')
      expect(checks.length, 'The line must be compared with the server stage after the second skip.').toBeGreaterThan(0)
      expect.soft(checks.filter(check => check.shown !== check.expected)).toEqual([])
      expect.soft(nodes.size, 'The waiting screen must stay up through the second skip.').toBe(1)
      expect.soft(earlier, 'No frame from the first target may be presented.').toEqual([])
      expect.soft(picture, 'Playback must start at the second target.').not.toBeNull()
      // A disc title has no timeline preview; without one a skip dims the current frame.
      expect.soft(placeholders, 'Without a timeline preview a skip must show the dimmed current frame.').toEqual(['live'])
      expect.soft(wait.spinnerAt, 'The spinner must show over the dimmed frame.').not.toBeNull()
      expect.soft(wait.samples.some(sample => sample.alert)).toBe(false)
      await playingSteadily(page, player)
    })

    await step(failures, 'a skip whose wait passes 20 s ends at its target, with its seek answered applied in time', async () => {
      const before = await pageNow(page)
      const seen = hold.requests.length
      const target = await dragTimeline(page, player, 450)
      hold.hold()
      const inputAt = inputAfter(await readWaitingLog(page), before, 'pointerup')
      await page.waitForTimeout(Math.max(0, inputAt + HELD_SKIP_MS - await pageNow(page)))
      const session = (await appRequest<{ data: PlaybackSnapshotResource }>(page, 'get', '/api/session/snapshot')).data
      const held = waitAfter((await readWaitingLog(page)).samples, before)
      hold.release()
      const { log, wait } = await waitEnded(page, before)
      const applied = log.acks.find(ack => ack.at >= inputAt && ack.outcome === 'applied'
        && ack.position !== null && Math.abs(ack.position - target) <= 1.5) ?? null
      const picture = frameAt(log, inputAt, target)
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: 'timeline, media held',
        scenario: 'skip past 20 s',
        target,
        heldMs: HELD_SKIP_MS,
        waitingWhenReleased: held !== null && held.endedAt === null,
        waitMs: Math.round(wait.endedAt! - wait.mountedAt),
        acks: log.acks.filter(ack => ack.at >= inputAt)
          .map(ack => ({ afterMs: Math.round(ack.at - inputAt), outcome: ack.outcome, position: ack.position })),
        appliedAfterMs: applied ? Math.round(applied.at - inputAt) : null,
        pendingCommands: session.commands.map(command => command.type),
        heldRequests: heldSummary(hold.requests.slice(seen)),
        lines: [...new Set(wait.samples.map(sample => sample.line).filter(line => line !== ''))],
        inputToPictureMs: picture ? Math.round(picture.at - inputAt) : null,
        paintedSeconds: picture ? Number(picture.sourceTime.toFixed(3)) : null,
        alert: wait.samples.some(sample => sample.alert),
      })
      expect(held !== null && held.endedAt === null, 'The wait must still show when the media is let through.').toBe(true)
      expect.soft(wait.endedAt! - inputAt, 'The wait must pass 20 s.').toBeGreaterThan(COMMAND_LIFETIME_MS)
      expect.soft(applied, 'This tab must answer the seek applied, at its target.').not.toBeNull()
      expect.soft(applied ? applied.at - inputAt : Infinity, 'The seek must be answered within the command\'s lifetime.')
        .toBeLessThan(COMMAND_LIFETIME_MS)
      expect.soft(session.commands.filter(command => command.type === 'seek'), 'The session must hold no unanswered seek.')
        .toEqual([])
      expect.soft(picture, 'A frame at the target must be presented.').not.toBeNull()
      expect.soft(wait.samples.some(sample => sample.alert), 'The wait must end without a playback error.').toBe(false)
      await playingSteadily(page, player)
      await expect.soft(player.getByRole('alert', { includeHidden: true })).toHaveCount(0)
    })

    // The target of the skip whose transcode session ends; Retry starts it again.
    let failedTarget: number | null = null
    await step(failures, 'a wait past 30 s says so, and the error replaces it when its transcode session ends', async () => {
      const before = await pageNow(page)
      const seen = hold.requests.length
      const target = await dragTimeline(page, player, 750)
      failedTarget = target
      hold.hold()
      await expect(status()).toHaveText(LONG_LINE, { timeout: LONG_DELAY_MS + 30_000 })
      const sessionId = (await readWaitingLog(page)).signs.findLast(answer => answer.sessionId !== null)?.sessionId
      if (!sessionId) throw new Error('No signing answer named the transcode session.')
      const failedAt = await pageNow(page)
      await cancelTranscodeSession(page, sessionId)
      const alert = player.getByRole('alert', { includeHidden: true })
      await expect(alert).toHaveCount(1, { timeout: 30_000 })
      hold.release()
      const log = await readWaitingLog(page)
      const inputAt = inputAfter(log, before, 'pointerup')
      const failure = measureFailure(log, before, inputAt, failedAt)
      const retry = await player.getByRole('button', { name: 'Retry', exact: true }).count()
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: 'timeline, media held, transcode session cancelled',
        scenario: 'wait past 30 s, then the request ends',
        target,
        ...failure,
        alertVisible: await alert.isVisible(),
        retry: retry > 0,
        heldRequests: heldSummary(hold.requests.slice(seen)),
      })
      expect.soft(failure.longLineAfterMs ?? 0, 'The long-wait line must appear once the wait passes 30 s.')
        .toBeGreaterThanOrEqual(LONG_DELAY_MS - 50)
      expect.soft(failure.screenBesideAlert, 'The error must replace the waiting screen, never show beside it.').toBe(0)
      expect.soft(failure.linesAfterAlert, 'No waiting line may follow the error.').toEqual([])
      expect.soft(retry, 'The error must offer Retry.').toBeGreaterThan(0)
    })

    await step(failures, 'Retry starts the failed skip\'s target again as a start, and playback goes on', async () => {
      if (failedTarget === null) throw new Error('The failed skip named no target to retry.')
      const target = failedTarget
      hold.release()
      const before = await pageNow(page)
      await player.getByRole('button', { name: 'Retry', exact: true }).click()
      const clickAt = inputAfter(await readWaitingLog(page), before, 'click')
      // Retry replaces the failed player, so its wait is judged from the click to the first picture.
      await expect.poll(async () => {
        const current = await readWaitingLog(page)
        return current.frames.some(frame => frame.at >= clickAt) && current.samples.at(-1)?.mounted === false
      }, { timeout: WAIT_TIMEOUT_MS, intervals: [100], message: 'Retry must end with a picture.' }).toBe(true)
      const log = await readWaitingLog(page)
      const picture = log.frames.find(frame => frame.at >= clickAt)!
      const first = waitAfter(log.samples, clickAt)
      if (!first || first.mountedAt > picture.at) throw new Error('Retry showed no waiting screen before its picture.')
      const lastMount = log.samples.findLast(sample => sample.at <= picture.at && sample.mounted)?.at ?? first.mountedAt
      const endedAt = waitAfter(log.samples, lastMount)?.endedAt ?? log.now
      const during = log.samples.filter(sample => sample.at >= first.mountedAt && sample.at < endedAt)
      const checks = stageLineChecks(log, { cause: 'start', target, startedAt: clickAt, inputAt: clickAt, endedAt })
      const lines = [...new Set(during.map(sample => sample.line).filter(line => line !== ''))]
      const startLines = [null, 'awaiting_video_slot', 'preparing_subtitles', 'starting', 'producing']
        .map(stage => expectedLine('start', stage, target))
      const acknowledgedMs = Math.round(first.mountedAt - clickAt)
      const relative = (sample: { at: number }) => Math.round(sample.at - clickAt)
      const drops = during.filter(sample => !sample.mounted)
      const alerts = log.samples.filter(sample => sample.at >= clickAt && sample.at < endedAt && sample.alert)
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: 'Retry',
        scenario: 'Retry after the transcode session ended',
        target,
        acknowledgedMs,
        covered: during.every(sample => !sample.mounted || sample.covered),
        placeholders: [...new Set(during.map(sample => sample.placeholder))],
        spinnerAfterMs: first.spinnerAt === null ? null : Math.round(first.spinnerAt - clickAt),
        lines,
        lineChecks: checks.length,
        mismatches: checks.filter(check => check.shown !== check.expected),
        screenDropsAfterMs: drops.map(relative),
        alertsAfterMs: alerts.map(sample => ({ afterMs: relative(sample), text: sample.alertText })),
        remounts: new Set(during.filter(sample => sample.mounted).map(sample => sample.statusNodes)).size - 1,
        waitMs: Math.round(endedAt - first.mountedAt),
        pictureAfterEndMs: Math.round(picture.at - endedAt),
        paintedSeconds: Number(picture.sourceTime.toFixed(3)),
        ...answersBetween(log, clickAt, endedAt),
      })
      expectAcknowledged(acknowledgedMs, 'The waiting screen must cover Retry within 100 ms.')
      expect.soft(drops.map(relative), 'The waiting screen must stay up until the picture.').toEqual([])
      expect.soft(alerts.map(relative), 'The error must not show again during the wait.').toEqual([])
      expect.soft(during.every(sample => !sample.mounted || sample.covered),
        'Retry waits as a start, covering the player until its picture.').toBe(true)
      expect.soft(lines.filter(line => line !== LONG_LINE && !startLines.includes(line)),
        'The wait must show only the start line for the target.').toEqual([])
      expect.soft(checks.filter(check => check.shown !== check.expected)).toEqual([])
      expect.soft(Math.abs(picture.sourceTime - target), 'The picture must be at the failed skip\'s target.').toBeLessThanOrEqual(2)
      expect.soft(Math.abs(picture.at - endedAt), 'The wait must give way at the picture.').toBeLessThanOrEqual(PICTURE_TOLERANCE_MS)
      await playingSteadily(page, player)
      await expect.soft(player.getByRole('alert', { includeHidden: true }), 'No error may remain.').toHaveCount(0)
    })

    await step(failures, 'a wait past 30 s whose media then fails gives way to the error', async () => {
      const before = await pageNow(page)
      const seen = hold.requests.length
      const target = await dragTimeline(page, player, 120)
      hold.hold()
      await expect(status()).toHaveText(LONG_LINE, { timeout: LONG_DELAY_MS + 30_000 })
      const failedAt = await pageNow(page)
      hold.fail(404)
      const ended = await expect.poll(async () => waitAfter((await readWaitingLog(page)).samples, before)?.endedAt != null, {
        timeout: 60_000, intervals: [200],
      }).toBe(true).then(() => true, () => false)
      // An error may follow the end of the wait by a render.
      await page.waitForTimeout(ERROR_SETTLE_MS)
      const log = await readWaitingLog(page)
      const element = await sourcePosition(page).catch(() => null)
      hold.release()
      const inputAt = inputAfter(log, before, 'pointerup')
      const failure = measureFailure(log, before, inputAt, failedAt)
      const alert = player.getByRole('alert', { includeHidden: true })
      const retry = await player.getByRole('button', { name: 'Retry', exact: true }).count()
      reportWaiting(testInfo, {
        delivery: 'encoded',
        input: 'timeline, media held, then answered 404',
        scenario: 'wait past 30 s, then its media fails',
        target,
        ended,
        ...failure,
        alertVisible: await alert.isVisible(),
        retry: retry > 0,
        element: element && { paused: element.paused, readyState: element.readyState, position: Number(element.position.toFixed(3)) },
        heldRequests: heldSummary(hold.requests.slice(seen)),
      })
      expect.soft(failure.longLineAfterMs ?? 0, 'The long-wait line must appear once the wait passes 30 s.')
        .toBeGreaterThanOrEqual(LONG_DELAY_MS - 50)
      expect.soft(ended, 'The wait must end once its media fails.').toBe(true)
      expect.soft(failure.alertAfterFailureMs, 'The player must show its error once the media fails.').not.toBeNull()
      expect.soft(failure.screenBesideAlert, 'The error must replace the waiting screen, never show beside it.').toBe(0)
      expect.soft(failure.linesAfterAlert, 'No waiting line may follow the error.').toEqual([])
      expect.soft(retry, 'The error must offer Retry.').toBeGreaterThan(0)
    })
  } catch (error) {
    failures.push(error)
  } finally {
    media?.release()
    await cleanUp(page, context, fixture, run, diagnostics, testInfo, failures)
  }
  if (failures.length > 0) throw new AggregateError(failures, 'Long-wait checks or fixture cleanup failed.')
})

test('an episode without a still starts on black with the spinner @firefox', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(360_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  await withVideoFixture(browser, baseURL, { delivery: 'encoded', prepareMemberContext: serveProductionBundle }, async ({ member, manifest }) => {
    const episode = manifest.episodes.first
    const shown = await appRequest<{ data: { stillUrl: string | null } }>(member, 'get', `/api/tv/episodes/${episode.publicId}`)
    expect(shown.data.stillUrl, 'The fixture episode must have no still.').toBeNull()
    await spaNavigate(member)(`/tv/shows?library=${manifest.library.publicId}`)
    await member.getByRole('link', { name: manifest.series.name, exact: true }).click()
    const row = member.getByRole('tabpanel').getByRole('listitem').filter({
      has: member.getByRole('link', { name: episode.name, exact: true }),
    })
    await installWaitingProbe(member)
    const before = await pageNow(member)
    await row.getByRole('button', { name: `Play ${episode.name}`, exact: true }).click()
    const dialog = member.getByRole('dialog', { name: episode.name, exact: true })
    await expect(dialog).toBeVisible({ timeout: 60_000 })
    const { log, wait } = await waitEnded(member, before)
    const clickAt = inputAfter(log, before, 'click')
    const picture = log.frames.find(frame => frame.at >= clickAt) ?? null
    const waitMs = Math.round(wait.endedAt! - wait.mountedAt)
    const placeholders = [...new Set(wait.samples.map(sample => sample.placeholder))]
    reportWaiting(testInfo, {
      delivery: 'encoded',
      input: `Play ${episode.name}`,
      scenario: 'start without still',
      acknowledgedMs: Math.round(wait.mountedAt - clickAt),
      placeholders,
      covered: wait.samples.every(sample => sample.covered),
      spinnerAfterMs: wait.spinnerAt === null ? null : Math.round(wait.spinnerAt - clickAt),
      lines: [...new Set(wait.samples.map(sample => sample.line).filter(line => line !== ''))],
      waitMs,
      pictureAfterEndMs: picture ? Math.round(picture.at - wait.endedAt!) : null,
    })
    expect.soft(wait.samples.every(sample => sample.covered), 'A start covers the player until its first picture.').toBe(true)
    expect.soft(placeholders, 'An episode without a still must start on black.').toEqual(['live'])
    expect.soft(waitMs, 'The start must wait long enough for the spinner.').toBeGreaterThan(SPINNER_DELAY_MS + 100)
    expect.soft(wait.spinnerAt, 'The spinner must show on the black screen once the wait passes 0.5 s.').not.toBeNull()
    expect.soft(picture, 'A first picture must be presented.').not.toBeNull()
    expect.soft(picture ? Math.abs(picture.at - wait.endedAt!) : Infinity, 'Black must give way at the first picture.')
      .toBeLessThanOrEqual(PICTURE_TOLERANCE_MS)
    expect.soft(wait.samples.some(sample => sample.alert)).toBe(false)
  })
})

test('a series extra starts on its series backdrop @firefox', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(360_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  await withVideoFixture(browser, baseURL, { delivery: 'encoded', prepareMemberContext: serveProductionBundle }, async ({ member, manifest }) => {
    const extra = manifest.extra
    const backdropRequests = await presentWithBackdropWithoutPreview(
      member, `/api/tv/series/${manifest.series.publicId}`, extra.videoPublicId,
    )
    await spaNavigate(member)(`/tv/shows?library=${manifest.library.publicId}`)
    await member.getByRole('link', { name: manifest.series.name, exact: true }).click()
    await installWaitingProbe(member)
    const before = await pageNow(member)
    await member.getByRole('region', { name: 'Extras', exact: true })
      .getByRole('button', { name: `Play ${extra.name}`, exact: true }).click()
    const dialog = member.getByRole('dialog', { name: extra.name, exact: true })
    await expect(dialog).toBeVisible({ timeout: 60_000 })
    const { log, wait } = await waitEnded(member, before)
    const clickAt = inputAfter(log, before, 'click')
    const picture = log.frames.find(frame => frame.at >= clickAt) ?? null
    const waitMs = Math.round(wait.endedAt! - wait.mountedAt)
    reportWaiting(testInfo, {
      delivery: 'encoded',
      input: `Play ${extra.name}`,
      scenario: 'series extra start with series backdrop',
      acknowledgedMs: Math.round(wait.mountedAt - clickAt),
      placeholders: [...new Set(wait.samples.map(sample => sample.placeholder))],
      pictures: [...new Set(wait.samples.map(sample => sample.pictureSource))],
      covered: wait.samples.every(sample => sample.covered),
      backdropRequests: backdropRequests(),
      spinnerAfterMs: wait.spinnerAt === null ? null : Math.round(wait.spinnerAt - clickAt),
      lines: [...new Set(wait.samples.map(sample => sample.line).filter(line => line !== ''))],
      waitMs,
      pictureAfterEndMs: picture ? Math.round(picture.at - wait.endedAt!) : null,
    })
    expectAcknowledged(wait.mountedAt - clickAt, 'The player must open with the waiting screen within 100 ms of Play.')
    expect.soft(wait.samples.filter(sample => sample.pictureSource !== BACKDROP_URL),
      'The series backdrop must show for the whole start.').toEqual([])
    expect.soft(wait.samples.every(sample => sample.covered), 'A start covers the player until its first picture.').toBe(true)
    expect.soft(waitMs, 'The start must wait long enough for the spinner.').toBeGreaterThan(SPINNER_DELAY_MS + 100)
    expect.soft(wait.spinnerAt, 'The spinner must show over the backdrop once the wait passes 0.5 s.').not.toBeNull()
    expect.soft(picture, 'A first picture must be presented.').not.toBeNull()
    expect.soft(picture ? Math.abs(picture.at - wait.endedAt!) : Infinity, 'The backdrop must give way at the first picture.')
      .toBeLessThanOrEqual(PICTURE_TOLERANCE_MS)
    expect.soft(wait.samples.some(sample => sample.alert)).toBe(false)
  })
})
