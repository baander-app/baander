import { expect, test } from '@playwright/test'
import { authenticatedGet, FixtureClient, login, type FixtureManifest } from '../live-updates/capacity-fixtures'
import { captureSubtitleFrame, compareSubtitleFrames, inspectNativeSubtitleState, observeAdvancingVideo, captureViewerFrame, cinemaGeometry } from './subtitle-pixels'

interface VideoCost { jobs: { id: string; video_operation: string | null; selected_subtitle_key: string | null; generation: number | null; session_public_id: string | null }[] }

interface SubtitleManifest extends FixtureManifest {
  movie: { publicId: string }
  video: { publicId: string }
  subtitles: { cueWindows: number[][] }
}

const cases = [
  ['Native SRT', 'native'], ['Forced WebVTT', 'native'],
  ['Attached font ASS', 'authored'], ['Legacy SSA', 'authored'],
  ['PGS staircase', 'bitmap'], ['VobSub staircase', 'bitmap'],
] as const

for (const transport of ['hls', 'dash', 'file'] as const) {
  for (const [title, kind] of cases) {
    if (transport === 'file' && title !== 'Native SRT') continue
    const tint = title === 'Attached font ASS' ? 'yellow' : title === 'Legacy SSA' ? 'green'
      : title === 'PGS staircase' ? 'white' : 'cyan'
    test(`${transport}: viewer selects, reads, clears and seeks ${title} @firefox`, async ({ browser, baseURL }, testInfo) => {
      test.setTimeout(180_000)
      if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
      const fixture = FixtureClient.start('tests/Fixtures/Playback/video-fixture.php')
      const run = `subtitles-${transport}-${Date.now()}`
      const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true })
      const page = await context.newPage()
      const wire: { url: string; status: number; method: string; atMs: number; retryAfter?: string }[] = []
      const failures: unknown[] = []
      const deliveryRequests: unknown[] = []
      const deliveryDecisions: { kind: string; selectedSubtitleKey?: string | null; subtitleDelivery?: string }[] = []
      const selectedAssets: string[] = []
      const controlRequests: unknown[] = []
      const sockets: unknown[] = []
      page.on('websocket', socket => {
        const path = new URL(socket.url()).pathname
        sockets.push({ event: 'open', path })
        const record = (direction: string, payload: string | Buffer) => {
          let packet: unknown
          try { packet = JSON.parse(payload.toString()) } catch { packet = payload.toString().slice(0, 1000) }
          const redacted = JSON.parse(JSON.stringify(packet, (key, value: unknown) =>
            /password|token|authorization|dpop|secret|url/i.test(key) ? '[redacted]' : value,
          )) as unknown
          sockets.push({ direction, path, packet: redacted })
        }
        socket.on('framesent', frame => record('sent', frame.payload))
        socket.on('framereceived', frame => record('received', frame.payload))
        socket.on('socketerror', error => sockets.push({ event: 'error', path, error }))
        socket.on('close', () => sockets.push({ event: 'close', path }))
      })
      const responseReads = new Set<Promise<void>>()
      const assetGrants: unknown[] = []
      const browserErrors: string[] = []
      const pageErrors: string[] = []
      page.on('requestfailed', request => browserErrors.push(`${new URL(request.url()).pathname}: ${request.failure()?.errorText}`))
      page.on('pageerror', error => {
        pageErrors.push(error.message)
        if (!browserErrors.includes(error.message)) browserErrors.push(error.message)
      })
      page.on('console', message => { if (message.type() === 'error' && !browserErrors.includes(message.text())) browserErrors.push(message.text()) })
      page.on('response', response => {
        if (response.status() >= 400) {
          const message = `${response.status()} ${new URL(response.url()).pathname}`
          if (!browserErrors.includes(message)) browserErrors.push(message)
        }
      })
      const costs: { phase: string; inspection: VideoCost }[] = []
      page.on('request', request => {
        const path = new URL(request.url()).pathname
        if (request.method() === 'POST' && /\/api\/session\//.test(path)) controlRequests.push({ path, body: request.postDataJSON() })
        if (path === '/api/stream/delivery') deliveryRequests.push(request.postDataJSON())
        if (/\/subtitle-assets\/[^/]+\/sign$/.test(path)) selectedAssets.push(path.split('/').at(-2)!)
      })
      page.on('response', response => {
        const path = new URL(response.url()).pathname
        if (!response.ok() || !/\/subtitle-assets\/[^/]+\/sign$/.test(path)) return
        const read = response.json().then(body => {
          assetGrants.push({ path, body: JSON.parse(JSON.stringify(body, (key, value: unknown) =>
            /token|url|password|secret|signature|^sig$/i.test(key) ? '[redacted]' : value)) })
        }).catch(error => { failures.push(error) })
        responseReads.add(read)
        read.finally(() => responseReads.delete(read))
      })
      page.on('response', response => {
        if (!response.ok() || new URL(response.url()).pathname !== '/api/stream/delivery') return
        const read = response.json().then(value => { deliveryDecisions.push(value) })
          .catch(error => { failures.push(error) })
        responseReads.add(read)
        read.finally(() => responseReads.delete(read))
      })
      const timingSamples: unknown[] = []
      const signedPresentations: unknown[] = []
      let sourceStart = 0
      page.on('response', async response => {
        if (!response.ok() || new URL(response.url()).pathname !== '/api/stream/sign') return
        try {
          const body = await response.json() as { startTime?: number; data?: { startTime?: number } }
          signedPresentations.push(JSON.parse(JSON.stringify(body, (key, value: unknown) => /token|url|signature|^sig$/i.test(key) ? '[redacted]' : value)))
          sourceStart = body.data?.startTime ?? body.startTime ?? sourceStart
        } catch {
          // Closing the context may cancel a pending response.
        }
      })
      page.on('response', response => {
        const url = new URL(response.url())
        if (url.pathname.startsWith('/api/') && (/\.(m3u8|mpd|m4s|ts|vtt)$/.test(url.pathname) || url.pathname.includes('/subtitle-assets/'))) {
          wire.push({ url: url.pathname, status: response.status(), method: response.request().method(), atMs: Date.now(), retryAfter: response.headers()['retry-after'] })
        }
      })
      await page.route('**/api/stream/delivery', async route => {
        const request = route.request().postDataJSON() as { transports: string[] }
        expect(request.transports).toContain(transport)
        request.transports = [transport]
        await route.continue({ postData: JSON.stringify(request) })
      })
      try {
        const manifest = (await fixture.request<SubtitleManifest>({ op: 'create', run, subtitleMatrix: true, subtitleContainer: transport === 'file' ? 'mp4' : 'mkv' })).receipt
        expect(manifest.subtitles.cueWindows).toEqual([[1, 3], [5, 7]])
        await login(page, manifest.users[0]!)
        await page.goto(`/movies/${manifest.movie.publicId}`)
        const movie = await authenticatedGet<{ data: { videos: { publicId: string }[]; defaultVideoPublicId: string | null } }>(page, `/api/movies/${manifest.movie.publicId}`)
        await testInfo.attach('movie-availability', { body: JSON.stringify(movie), contentType: 'application/json' })
        expect(movie.data.defaultVideoPublicId).toBe(manifest.video.publicId)
        expect(movie.data.videos.some(video => video.publicId === manifest.video.publicId)).toBe(true)
        await page.getByRole('heading', { name: `Owned playback movie ${run}`, exact: true })
          .locator('..').getByRole('button', { name: 'Play', exact: true }).click()
        const player = page.getByRole('dialog', { name: `Owned playback movie ${run}`, exact: true })
        await expect(player).toBeVisible({ timeout: 60_000 })
        await expect.poll(() => page.locator('video').evaluate(video =>
          video instanceof HTMLVideoElement && video.readyState >= 2 && !video.paused,
        ), { timeout: 60_000 }).toBe(true)
        const advancingFrames = await observeAdvancingVideo(page)
        await player.press('k')
        const timeline = player.getByRole('slider', { name: 'Seek video' })
        let sampleTime = 2
        const frame = () => captureSubtitleFrame(page, sampleTime, () => sourceStart)
        const seek = async (second: number) => {
          sampleTime = second
          await timeline.focus()
          await timeline.press('Home')
          for (let n = 0; n < second; n++) await timeline.press('ArrowRight')
          await expect(timeline).toHaveAttribute('aria-valuenow', String(second))
          await expect.poll(() => page.locator('video').evaluate(video =>
            video instanceof HTMLVideoElement && video.paused && !video.seeking && video.readyState >= 2,
          )).toBe(true)
          await expect.poll(() => page.locator('video').evaluate((video, origin) =>
            video instanceof HTMLVideoElement ? video.currentTime + origin : -1, sourceStart,
          ), { timeout: 60_000 }).toBeCloseTo(second, 1)
        }
        const select = async (label: string) => {
          await player.getByRole('button', { name: 'Settings', exact: true }).click()
          await player.getByRole('combobox', { name: 'Subtitles', exact: true }).click()
          await page.getByRole('option', { name: label === 'Off' ? 'Off' : new RegExp(label) }).click()
          await player.getByRole('button', { name: 'Close panel', exact: true }).click()
        }
        await seek(2)
        await select('Off')
        const off = await frame()
        const baseline = (await fixture.request<VideoCost>({ op: 'inspect', run })).receipt
        costs.push({ phase: 'off', inspection: baseline })
        if (kind !== 'bitmap') {
          expect(baseline.jobs.every(job => job.video_operation === 'copy')).toBe(true)
          if (transport === 'file') expect(baseline.jobs).toHaveLength(0)
          else expect(baseline.jobs.length).toBeGreaterThan(0)
        }
        await select(title)
        let on = off
        await expect.poll(async () => {
          on = await frame()
          const pixels = await compareSubtitleFrames(page, off, on)
          return kind === 'authored' ? pixels.authoredMaskOverlap > 0.75 && pixels.tints[tint] > 100
            : kind === 'bitmap' ? pixels.bitmapMaskOverlap > 0.75 && pixels.tints[tint] > 100
              : pixels.changed > 40 && (pixels.bounds?.y ?? 0) > 0.65
        }, { timeout: 60_000 }).toBe(true)
        const shown = await compareSubtitleFrames(page, off, on)
        const pausedGeometry = await cinemaGeometry(page)
        expect(pausedGeometry.content.top).toBeGreaterThanOrEqual(pausedGeometry.header.bottom - 1)
        expect(pausedGeometry.content.bottom).toBeLessThanOrEqual(pausedGeometry.footer.top + 1)
        await testInfo.attach('viewer-paused-geometry', { body: JSON.stringify(pausedGeometry), contentType: 'application/json' })
        const pausedViewer = await captureViewerFrame(page, sampleTime, () => sourceStart)
        const pausedPixels = await compareSubtitleFrames(page, off, pausedViewer)
        expect(pausedPixels.changed).toBeGreaterThan(40)
        await testInfo.attach('viewer-paused-with-controls', { body: await page.screenshot({ scale: 'css' }), contentType: 'image/png' })
        await testInfo.attach('viewer-paused-cue', { body: pausedViewer, contentType: 'image/png' })
        timingSamples.push({ phase: 'shown-at-source-2', sourceStart, state: await inspectNativeSubtitleState(page) })
        if (kind === 'native') {
          await expect.poll(() => page.locator('video').evaluate(video => {
            if (!(video instanceof HTMLVideoElement)) return []
            return Array.from(video.textTracks).flatMap(track =>
              Array.from(track.activeCues ?? []).map(cue => cue instanceof VTTCue ? cue.text : ''),
            )
          })).toContain(title === 'Native SRT' ? 'NATIVE MARK 1' : 'WEBVTT MARK 1')
        }
        if (kind !== 'native') {
          expect(shown.tints[tint]).toBeGreaterThan(100)
          expect(kind === 'authored' ? shown.authoredMaskOverlap : shown.bitmapMaskOverlap).toBeGreaterThan(0.75)
          expect(shown.bounds!.x).toBeGreaterThan(0.07)
          expect(shown.bounds!.x).toBeLessThan(0.15)
          expect(shown.bounds!.y).toBeGreaterThan(0.12)
          expect(shown.bounds!.y).toBeLessThan(0.22)
        }
        if (kind === 'native') {
          const appearance = async (control: string, value: string) => {
            await player.getByRole('button', { name: 'Settings', exact: true }).click()
            await player.getByRole('combobox', { name: control, exact: true }).click()
            await page.getByRole('option', { name: value, exact: true }).click()
            await player.getByRole('button', { name: 'Close panel', exact: true }).click()
          }
          const recordAppearance = async (label: string) => {
            const picture = await frame()
            const geometry = await page.locator('video').evaluate(video => {
              if (!(video instanceof HTMLVideoElement)) return null
              const styleId = video.dataset.subtitleStyle ?? ''
              return { rect: video.getBoundingClientRect().toJSON(), intrinsicWidth: video.videoWidth,
                intrinsicHeight: video.videoHeight, viewport: { width: innerWidth, height: innerHeight },
                dpr: devicePixelRatio, fontSize: getComputedStyle(video).fontSize,
                cueFontSize: getComputedStyle(video, '::cue').fontSize,
                css: Array.from(document.querySelectorAll('style')).map(style => style.textContent ?? '')
                  .filter(text => styleId && text.includes(styleId)) }
            })
            await testInfo.attach(`appearance-${label}`, { body: picture, contentType: 'image/png' })
            await testInfo.attach(`appearance-${label}-geometry`, { body: JSON.stringify({ geometry,
              pixels: await compareSubtitleFrames(page, off, picture), sourceStart,
              state: await inspectNativeSubtitleState(page) }, null, 2), contentType: 'application/json' })
            return picture
          }
          const initialNormal = await recordAppearance('initial-normal')
          await appearance('Subtitle size', 'Small')
          await appearance('Subtitle size', 'Normal')
          const explicitNormal = await recordAppearance('explicit-normal')
          expect((await compareSubtitleFrames(page, initialNormal, explicitNormal)).changed).toBeLessThan(20)
          await appearance('Subtitle size', 'Large')
          await recordAppearance('large')
          await testInfo.attach('viewer-paused-large', { body: await page.screenshot({ scale: 'css' }), contentType: 'image/png' })
          let large = on
          await expect.poll(async () => {
            large = await frame()
            return (await compareSubtitleFrames(page, off, large)).changed
          }).toBeGreaterThan(shown.changed * 1.1)
          await appearance('Subtitle background', 'Off')
          await expect.poll(async () => (await compareSubtitleFrames(page, large,
            await frame())).changed).toBeGreaterThan(40)
          await appearance('Subtitle size', 'Normal')
          await appearance('Subtitle background', 'On')
        }
        if (title === 'Native SRT' && transport !== 'file') {
          await select('Attached font ASS')
          await expect.poll(async () => {
            const switched = await compareSubtitleFrames(page, off, await frame())
            return switched.authoredMaskOverlap > 0.75 && switched.tints.yellow > 100
          }, { timeout: 60_000 }).toBe(true)
          await select(title)
          await expect.poll(async () => {
            const restored = await compareSubtitleFrames(page, off, await frame())
            return restored.changed > 40 && (restored.bounds?.y ?? 0) > 0.65
          }).toBe(true)
        }
        // Off is the negative control at the identical decoded source position.
        await select('Off')
        await expect.poll(async () => (await compareSubtitleFrames(page, off,
          await frame())).changed).toBeLessThan(20)
        await select(title)
        await seek(4)
        timingSamples.push({ phase: 'seeked-to-source-4', sourceStart, state: await inspectNativeSubtitleState(page) })
        await page.waitForTimeout(500)
        timingSamples.push({ phase: 'source-4-after-500ms', sourceStart, state: await inspectNativeSubtitleState(page) })
        await expect.poll(async () => (await compareSubtitleFrames(page, off,
          await frame())).changed).toBeLessThan(20)
        const cleared = await frame()
        timingSamples.push({ phase: 'cleared-at-source-4', sourceStart, state: await inspectNativeSubtitleState(page) })
        await seek(2)
        await expect.poll(async () => (await compareSubtitleFrames(page, off,
          await frame())).changed).toBeGreaterThan(40)
        const reentered = await frame()
        timingSamples.push({ phase: 'reentered-at-source-2', sourceStart, state: await inspectNativeSubtitleState(page) })
        const playingFrame = async (label: 'cue' | 'off') => {
          const pictureArea = await cinemaGeometry(page)
          await page.mouse.click(pictureArea.content.left + pictureArea.content.width / 2, pictureArea.content.top + pictureArea.content.height / 2)
          await player.press('k')
          const advancing = await observeAdvancingVideo(page)
          if (title === 'Native SRT') {
            await expect(player).toHaveAttribute('data-idle', 'true')
            await expect.poll(async () => {
              const geometry = await cinemaGeometry(page)
              return geometry.headerOpacity === '0' && geometry.footerOpacity === '0'
            }).toBe(true)
          }
          await expect.poll(() => page.locator('video').evaluate((video, origin) => {
            if (!(video instanceof HTMLVideoElement) || video.paused || video.seeking) return false
            const time = video.currentTime + origin
            return time >= 5.2 && time <= 6.5
          }, sourceStart), { timeout: 60_000 }).toBe(true)
          const unobscured = (geometry: Awaited<ReturnType<typeof cinemaGeometry>>) =>
            (Number(geometry.headerOpacity) <= 0.01 || geometry.content.top >= geometry.header.bottom - 1)
            && (Number(geometry.footerOpacity) <= 0.01 || geometry.content.bottom <= geometry.footer.top + 1)
          let previousGeometry: Awaited<ReturnType<typeof cinemaGeometry>> | undefined
          await expect.poll(async () => {
            const current = await cinemaGeometry(page)
            const stable = previousGeometry !== undefined && ['top', 'left', 'width', 'height'].every(key =>
              Math.abs(current.content[key as keyof typeof current.content]
                - previousGeometry!.content[key as keyof typeof current.content]) < 0.5)
            previousGeometry = current
            return stable && unobscured(current)
          }, { intervals: [100], timeout: 8_000 }).toBe(true)
          const geometry = await cinemaGeometry(page)
          if (title === 'Native SRT') expect(geometry.content.height).toBeGreaterThan(pausedGeometry.content.height)
          const cueAdvancing = await observeAdvancingVideo(page)
          const picture = await captureViewerFrame(page)
          const state = await inspectNativeSubtitleState(page)
          const geometryAfter = await cinemaGeometry(page)
          const capturedSourceTime = state[0]!.time + sourceStart
          await testInfo.attach(`viewer-playing-${label}`, { body: picture, contentType: 'image/png' })
          await testInfo.attach(`viewer-playing-${label}-geometry`, { body: JSON.stringify({ sourceStart, capturedSourceTime, geometry, geometryAfter, state, advancing, cueAdvancing }), contentType: 'application/json' })
          expect(capturedSourceTime).toBeGreaterThanOrEqual(5.2)
          expect(capturedSourceTime).toBeLessThan(6.9)
          expect(unobscured(geometryAfter)).toBe(true)
          for (const key of ['top', 'left', 'width', 'height'] as const) {
            expect(geometryAfter.content[key]).toBeCloseTo(geometry.content[key], 0)
          }
          await player.press('k')
          return { picture, sourceStart, capturedSourceTime, geometry, geometryAfter, state, advancing, cueAdvancing }
        }
        await select('Off')
        await seek(2)
        const viewerOff = await playingFrame('off')
        await select(title)
        await seek(2)
        const viewerOn = await playingFrame('cue')
        const normalizeToSource = title !== 'Native SRT'
        const viewerClearance = await compareSubtitleFrames(page, off, viewerOff.picture, true)
        expect(viewerClearance.changed).toBeLessThan(20)
        const viewerPixels = await compareSubtitleFrames(page, viewerOff.picture, viewerOn.picture, normalizeToSource)
        if (kind === 'native') {
          expect(viewerPixels.changed).toBeGreaterThan(40)
          expect(viewerPixels.bounds!.y).toBeGreaterThan(0.65)
        } else {
          expect(kind === 'authored' ? viewerPixels.authoredMaskOverlap : viewerPixels.bitmapMaskOverlap).toBeGreaterThan(0.75)
          expect(viewerPixels.tints[tint]).toBeGreaterThan(100)
        }
        const viewerSamples = { on: { ...viewerOn, picture: undefined }, off: { ...viewerOff, picture: undefined }, pixels: viewerPixels, clearance: viewerClearance, normalizeToSource }
        const after = (await fixture.request<VideoCost>({ op: 'inspect', run })).receipt
        costs.push({ phase: 'selected-after-seek', inspection: after })
        if (kind !== 'bitmap') {
          expect(after.jobs.every(job => job.video_operation === 'copy')).toBe(true)
          expect(after.jobs.map(job => job.id).sort()).toEqual(baseline.jobs.map(job => job.id).sort())
        } else {
          expect(after.jobs.some(job => job.video_operation === 'encode' && job.selected_subtitle_key)).toBe(true)
        }
        await Promise.all(responseReads)
        expect(deliveryDecisions.length).toBeGreaterThan(0)
        if (kind !== 'bitmap') {
          expect(deliveryDecisions.every(decision => ['original', 'copy', 'cached'].includes(decision.kind))).toBe(true)
          expect(selectedAssets.length).toBeGreaterThan(0)
        }
        if (transport === 'file') expect(deliveryDecisions[0]!.kind).toBe('original')
        if (transport !== 'file') {
          expect(wire.some(entry => entry.status === 200 && entry.url.endsWith(transport === 'hls' ? '.m3u8' : '.mpd'))).toBe(true)
        }
        await testInfo.attach('subtitle-on', { body: on, contentType: 'image/png' })
        await testInfo.attach('subtitle-off', { body: off, contentType: 'image/png' })
        await testInfo.attach('subtitle-clear', { body: cleared, contentType: 'image/png' })
        await testInfo.attach('subtitle-seek-return', { body: reentered, contentType: 'image/png' })
        await testInfo.attach('subtitle-evidence', { body: JSON.stringify({
          browser: testInfo.project.name, browserVersion: browser.version(), transport, title, kind,
          sourceSeconds: [2, 4, 2], advancingFrames, shown, pausedGeometry, viewerSamples, timingSamples, wire, costs, deliveryRequests, deliveryDecisions, selectedAssets,
          nativeChrome: 'unqualified: application combobox only',
        }, null, 2), contentType: 'application/json' })
        expect(pageErrors).toEqual([])
      } catch (error) {
        failures.push(error)
      } finally {
        await Promise.all(responseReads)
        const alerts = await page.getByRole('alert').allTextContents().catch(() => [])
        const nativeState = await inspectNativeSubtitleState(page).catch(() => [])
        const marks = await page.evaluate(() => performance.getEntriesByType('mark')
          .filter(entry => entry.name.startsWith('baander:intent') || entry.name.includes('ensure-local'))
          .map(entry => ({ name: entry.name, detail: (entry as PerformanceMark).detail }))).catch(() => [])
        await testInfo.attach('subtitle-diagnostics', { body: JSON.stringify({ wire, costs, deliveryRequests, deliveryDecisions, selectedAssets, browserErrors, controlRequests, sockets, alerts, marks, sourceStart, nativeState, timingSamples, signedPresentations, assetGrants, pageErrors }, null, 2), contentType: 'application/json' })
        await context.close().catch(error => failures.push(error))
        await fixture.request({ op: 'inspect', run }).then(result => testInfo.attach('fixture-final-state', {
          body: JSON.stringify(result.receipt, null, 2), contentType: 'application/json',
        })).catch(error => failures.push(error))
        await fixture.request({ op: 'cleanup', run }).then(result => {
          expect(result.receipt.complete).toBe(true)
        }).catch(error => failures.push(error))
        await fixture.close().catch(error => failures.push(error))
      }
      if (failures.length) throw new AggregateError(failures, `${title} subtitle qualification failed`)
    })
  }
}
