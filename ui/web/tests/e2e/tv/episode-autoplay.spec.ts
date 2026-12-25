import { expect, test, type Locator, type Page, type Route } from '@playwright/test'
import type { EpisodeSuccessorResource, PlaybackSnapshotResource, RecordVideoProgressRequest } from '../../../src/shared/api-client/gen/endpoints'
import { authenticatedGet } from '../live-updates/capacity-fixtures'
import { spaNavigate } from '../fixtures'
import { withVideoFixture, type VideoFixtureScope } from './fixtures'
import { loadedRuntimeModule } from '../playback-destinations/loaded-runtime-module'

async function snapshot(page: Page) {
  return (await authenticatedGet<{ data: PlaybackSnapshotResource }>(page, '/api/session/snapshot')).data
}

async function openEpisode(page: Page, episode: { publicId: string; name: string }) {
  await spaNavigate(page)(`/tv/episodes/${episode.publicId}`)
  await page.getByRole('button', { name: /^(Play|Resume)$/ }).click()
  const dialog = page.getByRole('dialog', { name: episode.name, exact: true })
  await expect(dialog).toBeVisible()
  return dialog
}

async function activate(button: Locator) {
  // The controls are disabled until the session has taken the film; a key press waits for nothing.
  await expect(button).toBeEnabled()
  await button.focus()
  await button.press('Enter')
}

async function installCredits(member: Page, scope: VideoFixtureScope) {
  const { first, second } = scope.manifest.episodes
  const file = scope.manifest.span.videoPublicId
  const { creditsStartSeconds, successorStartSeconds } = await scope.command<{ creditsStartSeconds: number; successorStartSeconds: number }>('prepare-autoplay-chapters')
  const path = `/api/tv/episodes/${first.publicId}/videos/${file}/up-next`
  const { library, season, run } = scope.manifest
  console.info(`Outro fixture ${run}: library ${library.publicId}, season ${season.publicId}, video ${file}`)
  try {
    await expect.poll(
      async () => (await authenticatedGet<{ data: EpisodeSuccessorResource }>(member, path)).data,
      { timeout: 90_000 }
    ).toMatchObject({ creditsStartSeconds, successorStartSeconds, sourceVideoId: file, successor: { titleId: second.publicId, videoId: file } })
  } finally {
    const evidence = await scope.command('inspect-autoplay-evidence')
    await test.info().attach('outro-evidence', { body: JSON.stringify(evidence), contentType: 'application/json' })
  }
  return { creditsStartSeconds, successorStartSeconds }
}

async function seekToStart(page: Page) {
  const modulePath = await loadedRuntimeModule(page, '/src/features/session/services/playback-execution.ts')
  if (!modulePath) throw new Error('The application playback runtime has not loaded.')
  await page.evaluate(async modulePath => {
    const { requestPlayback } = await import(/* @vite-ignore */ modulePath)
    await requestPlayback({ action: 'seek', position: 0 })
  }, modulePath)
}

async function replayFinishedSource(page: Page, videoId: string, report: RecordVideoProgressRequest, duration: number) {
  const modulePath = await loadedRuntimeModule(page, '/src/shared/api-client/axios-instance.ts')
  if (!modulePath) throw new Error('The application API module has not loaded.')
  return page.evaluate(async ({ modulePath, videoId, report, duration }) => {
    const { AXIOS_INSTANCE } = await import(/* @vite-ignore */ modulePath)
    const response = await AXIOS_INSTANCE.post(`/api/activity/videos/${videoId}/progress`, {
      ...report, action: 'end', positionSeconds: duration, reportedAt: new Date().toISOString()
    })
    return response.data?.data?.recorded
  }, { modulePath, videoId, report, duration })
}

for (const delivery of ['original', 'encoded'] as const) {
  test(`autoplay can be cancelled and advances inside the same ${delivery} file`, { tag: '@firefox' }, async ({ browser, baseURL }) => {
    test.setTimeout(240_000)
    if (!baseURL) throw new Error('An isolated E2E_BASE_URL is required.')

    await withVideoFixture(browser, baseURL, { delivery }, async scope => {
      const { member, manifest } = scope
      const { first, second } = manifest.episodes
      const file = manifest.span.videoPublicId
      const { creditsStartSeconds, successorStartSeconds } = await installCredits(member, scope)

      const dialog = await openEpisode(member, first)
      const offer = dialog.getByRole('group', { name: 'Next episode' })
      await expect(offer.getByRole('status')).toHaveText(`Up next: ${second.name}`)
      await activate(offer.getByRole('button', { name: 'Cancel', exact: true }))
      await expect(offer).toHaveCount(0)
      await expect.poll(async () => (await snapshot(member)).viewing?.cancelled).toBe(true)

      const timeline = dialog.getByRole('slider', { name: 'Seek video' })
      await expect.poll(async () => Number(await timeline.getAttribute('aria-valuenow')), { timeout: 20_000 })
        .toBeGreaterThan(creditsStartSeconds + 10)
      expect((await snapshot(member)).media?.viewing?.titleId).toBe(first.publicId)
      await activate(dialog.getByRole('button', { name: 'Back', exact: true }))
      await expect(dialog).toHaveCount(0)

      await openEpisode(member, first)
      const sourceGeneration = (await snapshot(member)).viewing?.generation
      expect(sourceGeneration).toBeTruthy()
      const oldProgress = member.waitForRequest(request => {
        if (new URL(request.url()).pathname !== `/api/activity/videos/${file}/progress` ||
          request.method() !== 'POST') return false
        const body = request.postDataJSON() as RecordVideoProgressRequest
        return body.action === 'seek' && body.titleId === first.publicId && body.sourceGeneration === sourceGeneration
      })
      await seekToStart(member)
      const delayedSource = (await oldProgress).postDataJSON() as RecordVideoProgressRequest
      const media = member.locator('video')
      await media.evaluate(element => { element.dataset.autoplayContinuity = 'original-element' })

      const nextDialog = member.getByRole('dialog', { name: second.name, exact: true })
      await expect(nextDialog).toBeVisible({ timeout: 35_000 })
      await expect(media).toHaveAttribute('data-autoplay-continuity', 'original-element')
      await expect.poll(() => media.evaluate(element => element.readyState >= 3 && !element.paused && !element.seeking))
        .toBe(true)
      const nextTimeline = nextDialog.getByRole('slider', { name: 'Seek video' })
      await expect.poll(async () => Number(await nextTimeline.getAttribute('aria-valuenow')))
        .toBeGreaterThan(successorStartSeconds)
      const established = await snapshot(member)
      expect(established.media).toMatchObject({ publicId: file, viewing: { titleId: second.publicId } })
      expect(established.viewing?.cancelled).toBe(false)

      const paused = member.waitForResponse(response => {
        const request = response.request()
        if (new URL(request.url()).pathname !== `/api/activity/videos/${file}/progress` ||
          request.method() !== 'POST') return false
        const body = request.postDataJSON() as RecordVideoProgressRequest
        return body.action === 'pause' && body.titleId === second.publicId
      })
      await activate(nextDialog.getByRole('button', { name: 'Pause', exact: true }))
      expect((await paused).status()).toBe(200)
      const beforeLateReport = (await scope.inspect()).member
      expect(await replayFinishedSource(member, file, delayedSource, manifest.durationSeconds)).toBe(false)
      const afterLateReport = await scope.inspect()
      expect(afterLateReport.member).toEqual(beforeLateReport)
      expect(afterLateReport.member.watchedEpisodePublicIds).toEqual([first.publicId])
      expect(afterLateReport.secondMember.watchedEpisodePublicIds).toEqual([])
    })
  })
}


test('a transfer fences the expired countdown on the departing browser', { tag: '@firefox' }, async ({ browser, baseURL }) => {
  test.setTimeout(240_000)
  if (!baseURL) throw new Error('An isolated E2E_BASE_URL is required.')

  await withVideoFixture(browser, baseURL, { delivery: 'original' }, async scope => {
    const { member, manifest } = scope
    const { first, second } = manifest.episodes
    await installCredits(member, scope)
    const receivingPage = await scope.openMemberDevice()
    await expect.poll(async () => (await snapshot(member)).destinations.filter(destination => destination.available).length, { timeout: 30_000 }).toBe(2)
    const coordinatorModule = await loadedRuntimeModule(receivingPage, '/src/features/session/services/playback-session-coordinator.ts')
    if (!coordinatorModule) throw new Error('The receiving playback coordinator has not loaded.')

    const path = '**/api/session/advance'
    let release!: () => void
    const delay = new Promise<void>(resolve => { release = resolve })
    const handler = async (route: Route) => {
      if (route.request().postDataJSON()?.action === 'advance') await delay
      await route.continue()
    }
    await member.route(path, handler)
    try {
      const offerSubmitted = member.waitForRequest(request =>
        new URL(request.url()).pathname === '/api/session/advance' && request.postDataJSON()?.action === 'advance',
        { timeout: 35_000 }
      )
      await openEpisode(member, first)
      await offerSubmitted
      const departing = await snapshot(member)
      const destination = departing.destinations.find(item => item.available && item.incarnationId !== departing.activeIncarnationId)
      if (!destination?.incarnationId) throw new Error('The receiving browser has no incarnation.')

      const successorAcknowledged = receivingPage.waitForResponse(async response => {
        if (new URL(response.url()).pathname !== '/api/session/ack' || response.request().postDataJSON()?.outcome !== 'applied' || !response.ok()) return false
        const body = await response.json() as { data?: PlaybackSnapshotResource }
        return body.data?.viewing?.previousGeneration === departing.viewing?.generation &&
          body.data?.media?.viewing?.titleId === second.publicId
      }, { timeout: 45_000 })
      await receivingPage.evaluate(async ({ modulePath, target }) => {
        const { transferPlayback } = await import(/* @vite-ignore */ modulePath)
        await transferPlayback(target)
      }, { modulePath: coordinatorModule, target: destination.incarnationId })

      const staleAdvance = member.waitForResponse(response => new URL(response.url()).pathname === '/api/session/advance')
      release()
      expect((await staleAdvance).status()).toBe(409)
      await expect(receivingPage.getByRole('group', { name: 'Next episode' })).toBeVisible()
      await successorAcknowledged
      const established = await snapshot(receivingPage)
      expect(established.activeIncarnationId).toBe(destination.incarnationId)
      expect(established.media).toMatchObject({ publicId: manifest.span.videoPublicId, viewing: { titleId: second.publicId } })
      expect(established.position).toBeGreaterThanOrEqual(departing.position)
      expect((await scope.inspect()).member.watchedEpisodePublicIds).toEqual([first.publicId])
      await expect.poll(() => receivingPage.locator('video').evaluate(element => !element.paused)).toBe(true)
    } finally {
      release()
      await member.unroute(path, handler)
    }
  })
})


async function playNearEnd(page: Page) {
  const dialog = page.getByRole('dialog')
  const advance = dialog.getByRole('button', { name: 'Forward 10 seconds (→)', exact: true })
  await activate(advance)
  await activate(advance)
}

test('unknown credits wait for physical end and autoplay preference applies across devices', { tag: '@firefox' }, async ({ browser, baseURL }) => {
  test.setTimeout(240_000)
  if (!baseURL) throw new Error('An isolated E2E_BASE_URL is required.')

  await withVideoFixture(browser, baseURL, { delivery: 'original' }, async scope => {
    const { member, manifest } = scope
    const first = manifest.episodes.first
    const file = manifest.span.videoPublicId
    const candidate = (await authenticatedGet<{ data: EpisodeSuccessorResource }>(
      member, `/api/tv/episodes/${first.publicId}/videos/${file}/up-next`
    )).data
    expect(candidate.creditsStartSeconds).toBeNull()
    const afterEnd = candidate.fileEndSuccessor
    expect(afterEnd?.videoId).not.toBe(file)
    if (!afterEnd) throw new Error('An episode after the shared file is required.')

    const preferences = await scope.openMemberDevice()
    await spaNavigate(preferences)('/settings')
    const setting = preferences.getByRole('switch', { name: 'Autoplay next episode', exact: true })
    await expect(setting).toBeChecked()
    await setting.click()
    await expect(setting).not.toBeChecked()

    const dialog = await openEpisode(member, first)
    await playNearEnd(member)
    const offer = dialog.getByRole('group', { name: 'Next episode' })
    await expect.poll(async () => (await snapshot(member)).observedState, { timeout: 30_000 }).toBe('paused')
    await expect(offer).toHaveCount(0)
    expect((await snapshot(member)).media?.viewing?.titleId).toBe(first.publicId)

    await activate(dialog.getByRole('button', { name: 'Back', exact: true }))
    await expect(dialog).toHaveCount(0)
    await setting.click()
    await expect(setting).toBeChecked()

    const restarted = await openEpisode(member, first)
    await playNearEnd(member)
    await expect(restarted.getByRole('group', { name: 'Next episode' }).getByRole('status'))
      .toHaveText(`Up next: ${afterEnd.title}`, { timeout: 30_000 })
    await expect.poll(async () => (await snapshot(member)).media?.viewing?.titleId, { timeout: 40_000 })
      .toBe(afterEnd.titleId)
    await expect(member.getByRole('dialog', { name: afterEnd.title, exact: true })).toBeVisible()
  })
})
