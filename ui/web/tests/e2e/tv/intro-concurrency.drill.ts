import { expect, test, type Page } from '@playwright/test'
import { spaNavigate } from '../fixtures'
import { withVideoFixture } from './fixtures'

interface DrillSetup {
  ordinaryConsumerLimit: number
  seasonId: string
  scanLibraryId: string
  sources: number
  scanPath: string
}

interface DrillObservation {
  observedAt: string
  run: {
    requested_generation: number
    active_generation: number
    completed_generation: number
    lease_token: string | null
    progress: { source?: number; left?: number; right?: number }
  } | null
  scan: { hash: string; available: boolean; videoPublicId: string; discoveredAt: string } | null
}

async function request(page: Page, method: 'put' | 'post', path: string, body: object = {}) {
  return page.evaluate(async ({ method, path, body }) => {
    const modulePath = '/src/shared/api-client/axios-instance.ts'
    const { AXIOS_INSTANCE } = await import(/* @vite-ignore */ modulePath)
    const result = await AXIOS_INSTANCE[method](path, body)
    return { status: result.status, data: result.data }
  }, { method, path, body })
}

function unfinished(observation: DrillObservation): boolean {
  return observation.run !== null
    && observation.run.active_generation > 0
    && observation.run.requested_generation > observation.run.completed_generation
}

test('one ordinary consumer commits another scan and advances playback before the season completes', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(900_000)
  if (!baseURL) throw new Error('An isolated E2E_BASE_URL is required.')
  await withVideoFixture(browser, baseURL, { delivery: 'original' }, async scope => {
    const { manifest, admin, member } = scope
    const setup = await scope.command<DrillSetup>('prepare-intro-drill')
    expect(setup.ordinaryConsumerLimit).toBe(1)
    const observations: DrillObservation[] = []
    const observe = async () => {
      const observation = await scope.command<DrillObservation>('inspect-intro-drill')
      observations.push(observation)
      return observation
    }
    // The candidate is on disk but has neither a file index row nor a placement.
    expect((await observe()).scan).toBeNull()
    expect((await request(admin, 'put', `/api/admin/library/${manifest.library.publicId}/intro-analysis`, {
      enabled: true,
    })).status).toBe(200)
    await expect.poll(async () => {
      const observation = await observe()
      return unfinished(observation) && (observation.run!.progress.source ?? 0) > 0
    }, { timeout: 120_000 }).toBe(true).catch(async error => {
      await testInfo.attach('intro-start-observations', {
        body: JSON.stringify({ setup, observations }, null, 2),
        contentType: 'application/json',
      })
      throw error
    })
    const beforeScan = await observe()
    const generation = beforeScan.run!.requested_generation
    expect(unfinished(beforeScan)).toBe(true)
    const queued = await request(admin, 'post', `/api/libraries/${setup.scanLibraryId}/scan`)
    expect(queued.status).toBeGreaterThanOrEqual(200)
    expect(queued.status).toBeLessThan(300)
    await expect.poll(async () => (await observe()).scan !== null, { timeout: 90_000 }).toBe(true)
    const scanCommitted = await observe()
    expect(unfinished(scanCommitted)).toBe(true)
    expect(scanCommitted.run!.requested_generation).toBe(generation)
    expect(scanCommitted.scan!.available).toBe(true)

    await spaNavigate(member)(`/tv/shows?library=${manifest.library.publicId}`)
    await member.getByRole('link', { name: manifest.series.name, exact: true }).click()
    const row = member.getByRole('tabpanel').getByRole('listitem').filter({
      has: member.getByRole('link', { name: manifest.episodes.first.name, exact: true }),
    })
    await row.getByRole('button', { name: `Play ${manifest.episodes.first.name}`, exact: true }).click()
    const dialog = member.getByRole('dialog', { name: manifest.episodes.first.name, exact: true })
    await expect(dialog.getByRole('button', { name: 'Pause', exact: true })).toBeEnabled()
    const video = member.locator('video').first()
    await expect.poll(() => video.evaluate(element => element.readyState >= 3 && !element.paused)).toBe(true)
    const start = await video.evaluate(element => element.currentTime)
    await expect.poll(() => video.evaluate(element => element.currentTime)).toBeGreaterThan(start + 2)
    const duringPlayback = await observe()
    expect(unfinished(duringPlayback)).toBe(true)
    expect(duringPlayback.run!.requested_generation).toBe(generation)
    expect(duringPlayback.scan!.videoPublicId).toBe(scanCommitted.scan!.videoPublicId)
    await dialog.hover()
    await expect(dialog).toHaveAttribute('data-idle', 'false')
    await dialog.getByRole('button', { name: 'Back', exact: true }).click()

    await expect.poll(async () => {
      const observation = await observe()
      return observation.run!.completed_generation
    }, { timeout: 720_000, intervals: [1000, 2000] }).toBe(generation)
    await testInfo.attach('one-consumer-scan-playback-evidence', {
      body: JSON.stringify({
        setup,
        generation,
        beforeScan,
        scanCommitted,
        duringPlayback,
        completed: observations.at(-1),
      }, null, 2),
      contentType: 'application/json',
    })
  })
})
