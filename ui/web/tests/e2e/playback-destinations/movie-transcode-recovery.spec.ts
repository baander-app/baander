import { expect, test, type Locator, type Page, type Request } from '@playwright/test'
import { FixtureClient, login, type FixtureManifest } from '../live-updates/capacity-fixtures'
import { VideoDiagnostics } from './video-diagnostics'
import {
  installRecoveryObserver,
  readRecoveryObservation,
  stableRecovery,
  type RecoveryTarget,
} from './movie-recovery-observer'

interface RecoveryManifest extends FixtureManifest {
  movie: { publicId: string }
  video: { publicId: string }
  recovery: {
    duration: number
    seekTarget: number
    backTarget: number
    cueStart: number
    cueEnd: number
    subtitleKey: string
    subtitleLabel: string
  }
}

interface SignedSource {
  ready?: boolean
  startTime?: number
  generation?: number
  revision?: number
  jobId?: string
  position?: number
  jobIds?: string[]
}

type BeforeCommit = (event: 'pointerup') => Promise<void>

async function seekWithTimeline(
  page: Page,
  player: Locator,
  position: number,
  duration: number,
  beforeCommit: BeforeCommit,
) {
  const slider = player.getByRole('slider', { name: 'Seek video', exact: true })
  await slider.scrollIntoViewIfNeeded()
  const track = slider.locator('xpath=ancestor::*[@data-slot="slider"]')
  const box = await track.boundingBox()
  if (!box) throw new Error('Movie timeline has no geometry.')
  const thumb = await slider.boundingBox()
  if (!thumb) throw new Error('Movie timeline thumb has no geometry.')
  await page.mouse.move(thumb.x + thumb.width / 2, thumb.y + thumb.height / 2)
  // Hidden controls take no press; the move brings them back with the next render.
  await expect(player).toHaveAttribute('data-idle', 'false')
  await page.mouse.down()
  await page.mouse.move(box.x + box.width * position / duration, box.y + box.height / 2)
  await expect(slider).toHaveAttribute('aria-valuenow', String(position))
  await beforeCommit('pointerup')
  await page.mouse.up()
}

/** Shows the controls, which hide while the movie plays and take no click until the pointer moves. */
async function showControls(page: Page, player: Locator) {
  await page.mouse.move(600, 300)
  await page.mouse.move(640, 320)
  await expect(player).toHaveAttribute('data-idle', 'false')
}

async function selectQuality(page: Page, player: Locator, label: string, beforeCommit?: BeforeCommit) {
  await showControls(page, player)
  await player.getByRole('button', { name: 'Settings', exact: true }).click()
  await player.getByRole('combobox', { name: 'Quality', exact: true }).click()
  await beforeCommit?.('pointerup')
  await page.getByRole('option', { name: label, exact: true }).click()
  await player.getByRole('button', { name: 'Close panel', exact: true }).click()
}

async function selectSubtitle(page: Page, player: Locator, label: string, beforeCommit: BeforeCommit) {
  await showControls(page, player)
  await player.getByRole('button', { name: 'Settings', exact: true }).click()
  await player.getByRole('combobox', { name: 'Subtitles', exact: true }).click()
  await beforeCommit('pointerup')
  await page.getByRole('option', { name: label === 'Off' ? label : new RegExp(label), exact: label === 'Off' }).click()
  await player.getByRole('button', { name: 'Close panel', exact: true }).click()
}

test('long movie controls recover to sustained picture and audio @firefox', async ({ browser, baseURL }, testInfo) => {
  test.slow()
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const characterize = process.env.BAANDER_RECOVERY_CHARACTERIZE === '1'
  const timeout = Number(process.env.BAANDER_RECOVERY_TIMEOUT_MS ?? 90_000)
  if (!Number.isFinite(timeout) || timeout < 12_000) throw new Error('Recovery timeout must be at least 12000 ms.')
  test.setTimeout(8 * timeout + 360_000)
  const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
  const run = `movie-recovery-${Date.now()}`
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
  const page = await context.newPage()
  const diagnostics = new VideoDiagnostics()
  diagnostics.observe(page, 'movie-recovery')
  const failures: unknown[] = []
  const trials: object[] = []
  const signing: (SignedSource & { at: number })[] = []
  const responseReads = new Set<Promise<void>>()
  const signingRequests = new WeakMap<Request, number>()
  const sourceByJob = new Map<string, SignedSource>()
  const videoPlaylists = new Map<string, { duration: number; complete: boolean }>()
  let signingSequence = 0
  let acceptedSigning = 0
  let currentSource: SignedSource = {}
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/stream/sign') {
      signingRequests.set(request, ++signingSequence)
    }
  })
  page.on('response', response => {
    if (!response.ok()) return
    const url = new URL(response.url())
    const videoJob = url.pathname.match(/^\/api\/transcode\/([^/]+)\/tracks\/video\/media\.m3u8$/)?.[1]
    const order = signingRequests.get(response.request())
    if (videoJob === undefined && order === undefined) return
    const read = (async () => {
      if (videoJob !== undefined) {
        const playlist = await response.text()
        const durations = Array.from(playlist.matchAll(/^#EXTINF:([0-9.]+),/gm), item => Number(item[1]))
        if (durations.length > 0 && /^#EXT-X-MEDIA-SEQUENCE:[01]$/m.test(playlist)) {
          videoPlaylists.set(`${videoJob}:${url.searchParams.get('generation')}`, {
            duration: durations.reduce((total, value) => total + value, 0),
            complete: playlist.includes('#EXT-X-ENDLIST'),
          })
        }
        return
      }
      if (order === undefined) return
      const body = await response.json() as SignedSource & { data?: SignedSource }
      const state = body.data ?? body
      if (order < acceptedSigning || typeof state.jobId !== 'string') return
      const previous = sourceByJob.get(state.jobId)
      if (previous && ((state.generation ?? 0) < (previous.generation ?? 0)
        || (state.generation === previous.generation && (state.revision ?? 0) < (previous.revision ?? 0)))) return
      acceptedSigning = order
      currentSource = {
        ready: state.ready, generation: state.generation, revision: state.revision, jobId: state.jobId,
        position: state.position, startTime: state.startTime, jobIds: state.jobIds,
      }
      sourceByJob.set(state.jobId, currentSource)
      signing.push({ ...currentSource, at: Date.now() })
      if (signing.length > 500) signing.shift()
      if (state.ready && typeof state.startTime === 'number') {
        await page.evaluate(origin => {
          if (window.movieRecoveryProbe) window.movieRecoveryProbe.origin = origin
        }, state.startTime)
      }
    })().catch(() => {})
    responseReads.add(read)
    read.finally(() => responseReads.delete(read))
  })
  try {
    const manifest = (await fixture.request<RecoveryManifest>({
      op: 'create', run, movieTranscodeRecovery: true, delivery: 'encoded', quality: true,
    })).receipt
    expect(manifest.recovery.duration).toBeGreaterThanOrEqual(960)
    const title = `Owned playback movie ${run}`
    await login(page, manifest.users[0]!)
    await page.goto(`/movies/${manifest.movie.publicId}`)
    await page.getByRole('heading', { name: title, exact: true }).locator('..')
      .getByRole('button', { name: 'Play', exact: true }).click()
    const player = page.getByRole('dialog', { name: title, exact: true })
    await expect(player).toBeVisible({ timeout: 60_000 })
    await expect.poll(() => page.locator('video').evaluate(video =>
      video instanceof HTMLVideoElement && video.readyState >= 2 && !video.paused,
    ), { timeout: 90_000 }).toBe(true)
    await diagnostics.instrument(page)
    await selectQuality(page, player, '720p')
    await expect.poll(() => page.locator('video').evaluate(video =>
      video instanceof HTMLVideoElement && video.videoHeight === 720 && !video.paused && video.readyState >= 2,
    ), { timeout: 90_000 }).toBe(true)
    await installRecoveryObserver(page)
    if (typeof currentSource.startTime === 'number') {
      await page.evaluate(origin => {
        if (window.movieRecoveryProbe) window.movieRecoveryProbe.origin = origin
      }, currentSource.startTime)
    }
    const target = (position: number, height: number, subtitle = false): RecoveryTarget => ({
      position, height, subtitle, cueStart: manifest.recovery.cueStart, cueEnd: manifest.recovery.cueEnd,
    })
    const measure = async (
      name: string,
      expected: RecoveryTarget,
      action: (commit: BeforeCommit) => Promise<void>,
      requireCueAtCommit = false,
    ) => {
      const sourceBefore = { ...currentSource }
      const playback = await page.locator('video').evaluate(video => {
        if (!(video instanceof HTMLVideoElement)) throw new Error('Movie playback element disappeared.')
        return { paused: video.paused, position: video.currentTime }
      })
      const remaining = manifest.recovery.duration - playback.position - (sourceBefore.startTime ?? 0)
      if (playback.paused || (expected.continuing && remaining <= 12)) {
        trials.push({ name, expected, sourceBefore, result: null, outcome: 'blocked-by-playback-state' })
        throw new Error(`${name} requires a playing source with enough movie remaining for the observation window.`)
      }
      const sourceIdentity = (source: SignedSource) => JSON.stringify([
        source.jobIds, source.generation, source.startTime,
      ])
      const commit: BeforeCommit = event => page.evaluate(eventName => {
        window.movieRecoveryProbe!.observation.committedPosition = undefined
        document.addEventListener(eventName, () => {
          const probe = window.movieRecoveryProbe!
          const video = document.querySelector('video') as HTMLVideoElement
          probe.begin()
          probe.observation.committedPosition = video.currentTime + probe.origin
        }, { once: true, capture: true })
      }, event)
      try {
        await action(commit)
        const committed = await readRecoveryObservation(page)
        if (committed.committedPosition === undefined) throw new Error('The control did not commit.')
        if (requireCueAtCommit && (committed.committedPosition < expected.cueStart || committed.committedPosition >= expected.cueEnd)) {
          throw new Error('The PGS cue was outside its active interval when Off was selected.')
        }
        if (expected.continuing) expected.position = committed.committedPosition
      } catch (error) {
        trials.push({ name, expected, sourceBefore, result: null, outcome: 'action-failed' })
        throw error
      }
      let result: ReturnType<typeof stableRecovery> = null
      try {
        await expect.poll(async () => {
          if (!currentSource.ready || sourceIdentity(currentSource) === sourceIdentity(sourceBefore)) return false
          const observation = await readRecoveryObservation(page)
          result = stableRecovery(observation, expected)
          return result !== null
        }, {
          timeout,
          intervals: [100],
          message: `${name} must produce twelve seconds of stable requested media.`,
        }).toBe(true)
      } catch (error) {
        if (!characterize) failures.push(error)
      }
      const observation = await readRecoveryObservation(page)
      trials.push({ name, expected, sourceBefore, result, outcome: result ? 'recovered' : 'timed-out', observation })
      await testInfo.attach(`recovery-${name}`, {
        body: JSON.stringify(trials.at(-1)), contentType: 'application/json',
      })
      expect(observation.observationErrors).toEqual([])
      return result !== null
    }
    const activePlaylist = () => videoPlaylists.get(`${currentSource.jobId}:${currentSource.generation}`)
    await expect.poll(() => activePlaylist()?.complete, {
      message: 'The current signed video playlist must still be growing.',
    }).toBe(false)
    const playlist = activePlaylist()!
    const publishedEnd = (currentSource.startTime ?? 0) + playlist.duration
    await testInfo.attach('recovery-before-long-seek', {
      body: JSON.stringify({ currentSource, publishedEnd, transport: 'hls' }),
      contentType: 'application/json',
    })
    expect(currentSource.jobIds?.length).toBeGreaterThan(0)
    expect(publishedEnd).toBeLessThan(manifest.recovery.seekTarget)
    await measure('seek-forward', target(manifest.recovery.seekTarget, 720), commit =>
      seekWithTimeline(page, player, manifest.recovery.seekTarget, manifest.recovery.duration, commit))
    await measure('quality-480', { ...target(0, 480), continuing: true }, commit =>
      selectQuality(page, player, '480p', commit))
    await measure('quality-720', { ...target(0, 720), continuing: true }, commit =>
      selectQuality(page, player, '720p', commit))
    await measure('seek-backward', target(manifest.recovery.backTarget, 720), commit =>
      seekWithTimeline(page, player, manifest.recovery.backTarget, manifest.recovery.duration, commit))
    await measure('seek-subtitle-target', target(manifest.recovery.seekTarget, 720), commit =>
      seekWithTimeline(page, player, manifest.recovery.seekTarget, manifest.recovery.duration, commit))
    await measure('burn-in-on', { ...target(0, 720, true), continuing: true }, commit =>
      selectSubtitle(page, player, manifest.recovery.subtitleLabel, commit))
    await measure('seek-inside-burn-in', target(manifest.recovery.seekTarget, 720, true), commit =>
      seekWithTimeline(page, player, manifest.recovery.seekTarget, manifest.recovery.duration, commit))
    await expect.poll(async () => {
      const frame = (await readRecoveryObservation(page)).frames.at(-1)
      return frame?.subtitle === true && frame.sourceTime >= manifest.recovery.cueStart
        && frame.sourceTime < manifest.recovery.cueEnd - 1
    }, { timeout: 4000, message: 'Burn-in must still be visible when Off is selected.' }).toBe(true)
    await measure('burn-in-off', { ...target(0, 720), continuing: true },
      commit => selectSubtitle(page, player, 'Off', commit), true)
  } catch (error) {
    failures.push(error)
  } finally {
    await Promise.allSettled(responseReads)
    await testInfo.attach('movie-transcode-recovery', {
      body: JSON.stringify({ characterize, timeout, trials, signing }), contentType: 'application/json',
    })
    await diagnostics.attach(testInfo, run).catch(error => failures.push(error))
    await page.evaluate(async () => window.movieRecoveryProbe?.stop()).catch(error => failures.push(error))
    await context.close().catch(error => failures.push(error))
    try {
      const cleanup = (await fixture.request({ op: 'cleanup', run })).receipt
      expect(cleanup.complete).toBe(true)
    } catch (error) {
      failures.push(error)
    }
    await fixture.close().catch(error => failures.push(error))
  }
  if (failures.length) throw new AggregateError(failures, 'Movie transcode recovery or cleanup failed.')
})
