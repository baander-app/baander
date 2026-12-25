import { expect, test, type Locator, type Page, type Response } from '@playwright/test'
import { authenticatedGet } from '../live-updates/capacity-fixtures'
import { spaNavigate } from '../fixtures'
import { withVideoFixture, type VideoFixtureScope } from './fixtures'

interface IntroRow {
  placementId: string
  episodeId: string
  videoFileId: string
}

interface IntroSeason {
  seasonId: string
  seasonNumber: number
  seriesTitle: string
}

async function correct(scope: VideoFixtureScope): Promise<void> {
  const { manifest, admin } = scope
  const settings = await authenticatedGet<{ data: { seasons: IntroSeason[] } }>(
    admin, `/api/admin/library/${manifest.library.publicId}/intro-analysis`,
  )
  const season = settings.data.seasons.find(value =>
    value.seasonNumber === manifest.season.number && value.seriesTitle === manifest.series.name
  )
  expect(season).toBeDefined()
  const path = `/api/admin/library/${manifest.library.publicId}/season/${season!.seasonId}/intro`
  const result = await authenticatedGet<{ data: { episodes: IntroRow[] } }>(admin, path)
  for (const [episode, startSeconds, endSeconds] of [
    [manifest.episodes.first.publicId, 0, 10],
    [manifest.episodes.second.publicId, 14, 18],
  ] as const) {
    const row = result.data.episodes.find(value =>
      value.episodeId === episode && value.videoFileId === manifest.span.videoPublicId
    )
    expect(row).toBeDefined()
    await admin.evaluate(async ({ path, body }) => {
      const modulePath = '/src/shared/api-client/axios-instance.ts'
      const { AXIOS_INSTANCE } = await import(/* @vite-ignore */ modulePath)
      await AXIOS_INSTANCE.put(path, body)
    }, { path: `${path}/${row!.episodeId}/placements/${row!.placementId}`, body: { noIntro: false, startSeconds, endSeconds } })
  }
}

interface ProgressReport {
  action: string
  positionSeconds: number
  status: number
}

function observeProgress(page: Page, video: string) {
  const reports: ProgressReport[] = []
  const receive = (response: Response) => {
    const request = response.request()
    if (new URL(response.url()).pathname !== `/api/activity/videos/${video}/progress` || request.method() !== 'POST') return
    const body = request.postDataJSON()
    reports.push({ action: body.action, positionSeconds: body.positionSeconds, status: response.status() })
  }
  page.on('response', receive)
  return {
    reports,
    wait: async (action: string, position?: number, after = 0) => {
      await expect.poll(() => reports.slice(after).find(report => report.action === action && report.status === 200 &&
        (position === undefined || Math.abs(report.positionSeconds - position) < 1)
      ), { timeout: 30_000, message: `${action} report at source position ${position ?? 'any'}` })
        .toMatchObject({ status: 200 })
    },
    dispose: () => page.off('response', receive)
  }
}

async function progression(page: Page, dialog: Locator, position: number): Promise<void> {
  // A saved seek alone does not prove the media resumed at the source-file position.
  await expect.poll(async () => Number(
    await dialog.getByRole('slider', { name: 'Seek video' }).getAttribute('aria-valuenow')
  ), { timeout: 30_000 }).toBeGreaterThan(position + 1)
  await expect.poll(() => page.locator('video').evaluateAll(elements => elements.some(element =>
    element instanceof HTMLVideoElement && element.readyState >= 3 && !element.paused && !element.seeking
  ))).toBe(true)
  const video = page.locator('video').first()
  const presentationTime = await video.evaluate(element => element.currentTime)
  await expect.poll(() => video.evaluate(element => element.currentTime))
    .toBeGreaterThan(presentationTime + 0.3)
}


for (const delivery of ['original', 'encoded'] as const) {
  for (const automatic of [false, true]) {
    const mode = automatic ? 'automatic' : 'keyboard'
    test(`${mode} intro skip advances and saves source position on ${delivery}`, { tag: '@firefox' }, async ({ browser, baseURL }, testInfo) => {
      test.setTimeout(240_000)
      if (!baseURL) throw new Error('An isolated E2E_BASE_URL is required.')
      await withVideoFixture(browser, baseURL, { delivery }, async scope => {
        const { member, manifest } = scope
        const progress = observeProgress(member, manifest.span.videoPublicId)
        try {
          await correct(scope)
          const intervals = await authenticatedGet(member,
            `/api/tv/episodes/${manifest.episodes.first.publicId}/videos/${manifest.span.videoPublicId}/intro-segments`)
          expect(intervals).toEqual({ data: { segments: [
            { episodePublicId: manifest.episodes.first.publicId, type: 'intro', start: 0, end: 10 },
            { episodePublicId: manifest.episodes.second.publicId, type: 'intro', start: 14, end: 18 },
          ] } })
          if (automatic) {
            await spaNavigate(member)('/settings')
            const toggle = member.getByRole('switch', { name: 'Automatically skip intros', exact: true })
            await expect(toggle).not.toBeChecked()
            await toggle.click()
            await expect(toggle).toBeChecked()
            await member.reload()
            await expect(toggle).toBeChecked()
            const secondSettings = await authenticatedGet<{ data: Array<{ key: string; value: unknown }> }>(scope.secondMember, '/api/user/settings')
            expect(secondSettings.data.find(value => value.key === 'video.auto_skip_intro')?.value).toBe(false)
          }
          await spaNavigate(member)(`/tv/shows?library=${manifest.library.publicId}`)
          await member.getByRole('link', { name: manifest.series.name, exact: true }).click()
          const row = member.getByRole('tabpanel').getByRole('listitem').filter({
            has: member.getByRole('link', { name: manifest.episodes.first.name, exact: true }),
          })
          const negotiated = member.waitForResponse(response => new URL(response.url()).pathname === '/api/stream/delivery'
            && response.request().method() === 'POST' && response.request().postDataJSON()?.id === manifest.span.videoPublicId)
          await row.getByRole('button', { name: `Play ${manifest.episodes.first.name}`, exact: true }).click()
          const deliveryResponse = await negotiated
          expect((await deliveryResponse.json()).kind).toBe(delivery)
          const dialog = member.getByRole('dialog', { name: manifest.episodes.first.name, exact: true })
          await expect(dialog).toBeVisible()
          if (!automatic) {
            const skip = dialog.getByRole('button', { name: 'Skip Intro', exact: true })
            // Disabled until the session has taken the episode; a key press waits for nothing.
            await expect(skip).toBeEnabled()
            await skip.focus()
            await member.keyboard.press('Enter')
          }
          await progress.wait('seek', 10)
          await progression(member, dialog, 10)
          await expect(dialog.getByRole('button', { name: 'Skip Intro', exact: true })).toHaveCount(0)
          if (!automatic) {
            await expect(dialog.getByRole('button', { name: 'Skip Intro', exact: true })).toBeVisible({ timeout: 15_000 })
            await dialog.getByRole('button', { name: 'Skip Intro', exact: true }).click()
          }
          await progress.wait('seek', 18)
          await progression(member, dialog, 18)
          await dialog.hover()
          await expect(dialog).toHaveAttribute('data-idle', 'false')
          const reportsBeforePause = progress.reports.length
          await dialog.getByRole('button', { name: 'Pause', exact: true }).click()
          await progress.wait('pause', undefined, reportsBeforePause)
          const state = await scope.inspect()
          const saved = state.member.resumes.find(value => value.videoPublicId === manifest.span.videoPublicId)?.positionSeconds
          const paused = progress.reports.slice(reportsBeforePause).find(report => report.action === 'pause')!.positionSeconds
          expect(paused).toBeGreaterThan(19)
          // Past nine tenths the episode counts as watched, and the server keeps no position to resume at.
          if (paused > manifest.durationSeconds * 0.9) expect(saved).toBeNull()
          else expect(saved).toBeCloseTo(paused, 5)
          expect(state.secondMember.resumes).toEqual([])
          await testInfo.attach('intro-playback-evidence', {
            body: JSON.stringify({
              delivery,
              automatic,
              videoPublicId: manifest.span.videoPublicId,
              episodePublicIds: [manifest.episodes.first.publicId, manifest.episodes.second.publicId],
              intervals: [[0, 10], [14, 18]],
              savedPositionSeconds: saved,
              secondMemberResumes: state.secondMember.resumes,
            }, null, 2),
            contentType: 'application/json',
          })
          await dialog.getByRole('button', { name: 'Back', exact: true }).click()
          if (automatic) {
            await spaNavigate(member)('/settings')
            const toggle = member.getByRole('switch', { name: 'Automatically skip intros', exact: true })
            await toggle.locator('xpath=ancestor::*[@data-slot="card-content"][1]')
              .getByRole('button', { name: 'Reset to default', exact: true }).click()
            await expect(toggle).not.toBeChecked()
            await member.reload()
            await expect(toggle).not.toBeChecked()
          }
        } finally {
          progress.dispose()
          await testInfo.attach('intro-progress-reports', {
            body: JSON.stringify(progress.reports, null, 2),
            contentType: 'application/json'
          })
          await testInfo.attach('intro-player-state', {
            body: JSON.stringify(await member.evaluate(() => ({
              events: performance.getEntriesByType('mark').filter(entry => entry.name.startsWith('baander:intent')).map(entry => ({
                name: entry.name,
                detail: (entry as PerformanceMark).detail
              })),
              videos: Array.from(document.querySelectorAll('video')).map(video => ({
                position: video.currentTime,
                paused: video.paused,
                seeking: video.seeking,
                readyState: video.readyState
              })),
              alerts: Array.from(document.querySelectorAll('[role="alert"]')).map(element => element.textContent)
            })), null, 2),
            contentType: 'application/json'
          })
        }
      })
    })
  }
}
