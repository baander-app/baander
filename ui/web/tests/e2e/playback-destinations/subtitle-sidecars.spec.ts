import { expect, test } from '@playwright/test'
import { authenticatedGet, FixtureClient, login, type FixtureManifest } from '../live-updates/capacity-fixtures'
import { captureSubtitleFrame, compareSubtitleFrames, observeAdvancingVideo, inspectNativeSubtitleState } from './subtitle-pixels'

interface SidecarManifest extends FixtureManifest {
  movie: { publicId: string }
  video: { publicId: string }
}
interface Track {
  key: string
  sourceKind: string
  codec: string
  language: string
  isForced: boolean
  isSdh: boolean
}

test('viewer selects distinct indexed SRT, WebVTT and ASS sidecar marks @firefox', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(180_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
  const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
  const run = `sidecars-${Date.now()}`
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
  const page = await context.newPage()
  const network: unknown[] = []
  const pageErrors: string[] = []
  page.on('pageerror', error => pageErrors.push(error.message))
  page.on('response', async response => {
    const path = new URL(response.url()).pathname
    if (!path.startsWith('/api/')) return
    let body: unknown
    if (response.headers()['content-type']?.includes('json')) {
      try { body = await response.json() } catch { body = null }
    }
    if (path === '/api/stream/sign' && body && typeof body === 'object') {
      const signed = body as { startTime?: number; data?: { startTime?: number } }
      sourceStart = signed.data?.startTime ?? signed.startTime ?? sourceStart
    }
    network.push({ path, status: response.status(), body: JSON.parse(JSON.stringify(body ?? null,
      (key, value: unknown) => /token|password|dpop|authorization|secret|url|^sig$/i.test(key) ? '[redacted]' : value)) })
  })
  const socketFrames: unknown[] = []
  page.on('websocket', socket => {
    const record = (event: string, payload: string | Buffer) => {
      try {
        const packet = JSON.parse(payload.toString()) as unknown
        socketFrames.push({ event, packet: JSON.parse(JSON.stringify(packet, (key, value: unknown) =>
          /token|password|dpop|authorization|secret|url|^sig$/i.test(key) ? '[redacted]' : value)) })
      } catch { /* WebSocket ping frames carry no JSON. */ }
    }
    socket.on('framesent', frame => record('sent', frame.payload))
    socket.on('framereceived', frame => record('received', frame.payload))
  })
  const signedKeys: string[] = []
  const failures: unknown[] = []
  const observations: unknown[] = []
  const costs: unknown[] = []
  let sourceStart = 0
  page.on('request', request => {
    const path = new URL(request.url()).pathname
    if (/\/subtitle-assets\/[^/]+\/sign$/.test(path)) signedKeys.push(path.split('/').at(-2)!)
  })
  await page.route('**/api/stream/delivery', async route => {
    const body = route.request().postDataJSON() as { transports: string[] }
    expect(body.transports).toContain('hls')
    body.transports = ['hls']
    await route.continue({ postData: JSON.stringify(body) })
  })
  try {
    const manifest = (await fixture.request<SidecarManifest>({ op: 'create', run, subtitleMatrix: true })).receipt
    await login(page, manifest.users[0]!)
    await page.goto(`/movies/${manifest.movie.publicId}`)
    const information = await authenticatedGet<{ data: { subtitleTracks: Track[] } }>(page,
      `/api/videos/${manifest.video.publicId}/playback-information`)
    const tracks = information.data.subtitleTracks.filter(track => track.sourceKind === 'sidecar')
    expect(tracks).toHaveLength(3)
    expect(tracks.every(track => /^x[a-f0-9]{32}$/.test(track.key))).toBe(true)
    expect(tracks.map(track => track.language)).toEqual(['en', 'en', 'en'])
    await page.getByRole('heading', { name: `Owned playback movie ${run}`, exact: true })
      .locator('..').getByRole('button', { name: 'Play', exact: true }).click()
    const player = page.getByRole('dialog', { name: `Owned playback movie ${run}`, exact: true })
    await expect(player).toBeVisible({ timeout: 60_000 })
    await expect.poll(() => page.locator('video').evaluate(video =>
      video instanceof HTMLVideoElement && video.readyState >= 2 && !video.paused,
    ), { timeout: 60_000 }).toBe(true)
    observations.push({ phase: 'advancing-frames', frames: await observeAdvancingVideo(page) })
    await player.press('k')
    const timeline = player.getByRole('slider', { name: 'Seek video' })
    await timeline.focus()
    await timeline.press('Home')
    await timeline.press('ArrowRight')
    await timeline.press('ArrowRight')
    await expect(timeline).toHaveAttribute('aria-valuenow', '2')
    await expect.poll(() => page.locator('video').evaluate(video =>
      video instanceof HTMLVideoElement && video.paused && !video.seeking && video.readyState >= 2,
    )).toBe(true)
    const select = async (label: string) => {
      await player.getByRole('button', { name: 'Settings', exact: true }).click()
      await player.getByRole('combobox', { name: 'Subtitles', exact: true }).click()
      await page.getByRole('option', { name: label, exact: true }).click()
      await player.getByRole('button', { name: 'Close panel', exact: true }).click()
    }
    await select('Off')
    const off = await captureSubtitleFrame(page, 2, () => sourceStart)
    await testInfo.attach('sidecar-off', { body: off, contentType: 'image/png' })
    const before = (await fixture.request<{ jobs: { id: string; video_operation: string }[] }>({ op: 'inspect', run })).receipt
    costs.push({ phase: 'off', jobs: before.jobs })
    for (const [codec, label, mark] of [
      ['srt', 'en', 'SIDECAR SRT 1'],
      ['webvtt', 'en · Forced', 'SIDECAR VTT 1'],
      ['ass', 'en · SDH', null],
    ] as const) {
      const track = tracks.find(item => item.codec === codec || (codec === 'srt' && item.codec === 'subrip'))
      expect(track, codec).toBeDefined()
      await select(label)
      await expect.poll(() => signedKeys.includes(track!.key)).toBe(true)
      let displayed = off
      await expect.poll(async () => {
        displayed = await captureSubtitleFrame(page, 2, () => sourceStart)
        const pixels = await compareSubtitleFrames(page, off, displayed)
        return codec === 'ass' ? pixels.authoredMaskOverlap > 0.75 && pixels.tints.orange > 100 : pixels.changed > 40
      }, { timeout: 60_000 }).toBe(true)
      if (mark) {
        await expect.poll(() => page.locator('video').evaluate(video => {
          if (!(video instanceof HTMLVideoElement)) return []
          return Array.from(video.textTracks).flatMap(item => Array.from(item.activeCues ?? [])
            .map(cue => cue instanceof VTTCue ? cue.text : ''))
        })).toContain(mark)
      }
      observations.push({ codec, key: track!.key, label, mark, sourceSeconds: 2, sourceStart, state: await inspectNativeSubtitleState(page) })
      await testInfo.attach(`sidecar-${codec}`, { body: displayed, contentType: 'image/png' })
      await select('Off')
      await expect.poll(async () => (await compareSubtitleFrames(page, off,
        await captureSubtitleFrame(page, 2, () => sourceStart))).changed).toBeLessThan(20)
      await testInfo.attach(`sidecar-${codec}-off`, { body: await captureSubtitleFrame(page, 2, () => sourceStart), contentType: 'image/png' })
    }
    const after = (await fixture.request<{ jobs: { id: string; video_operation: string }[] }>({ op: 'inspect', run })).receipt
    costs.push({ phase: 'after-all-sidecars', jobs: after.jobs })
    expect(after.jobs.every(job => job.video_operation === 'copy')).toBe(true)
    expect(after.jobs.map(job => job.id)).toEqual(before.jobs.map(job => job.id))
    expect(pageErrors).toEqual([])
  } catch (error) {
    failures.push(error)
  } finally {
    await testInfo.attach('sidecar-http', { body: JSON.stringify(network), contentType: 'application/json' })
    await testInfo.attach('sidecar-protocol', { body: JSON.stringify(socketFrames), contentType: 'application/json' })
    await testInfo.attach('sidecar-choices', { body: JSON.stringify({ browser: testInfo.project.name, browserVersion: browser.version(), observations, signedKeys, costs, pageErrors }, null, 2), contentType: 'application/json' })
    await context.close().catch(error => failures.push(error))
    await fixture.request({ op: 'cleanup', run }).then(result => expect(result.receipt.complete).toBe(true))
      .catch(error => failures.push(error))
    await fixture.close().catch(error => failures.push(error))
  }
  if (failures.length) throw new AggregateError(failures, 'Sidecar subtitle qualification failed')
})
