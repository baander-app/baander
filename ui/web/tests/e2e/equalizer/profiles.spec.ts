import { expect, test } from '@playwright/test'
import { authenticatedGet, withFixtureRun } from '../live-updates/capacity-fixtures'
import { spaNavigate } from '../fixtures'
import { fixtureSongRow } from '../playback-destinations/session-tabs'
import { applyWorkingSettings, assignNamedOutput, createProfile, openInstallations, readAppliedGraph, selectProfile, type SavedProfile } from './fixtures'

test.use({ launchOptions: { args: ['--mute-audio'] } })
test.setTimeout(180_000)

test('a saved chain reaches another installation and live revisions leave another profile unchanged', async ({ browser, baseURL }, testInfo) => {
  await withFixtureRun(async (manifest) => {
    const [first] = await openInstallations(browser, baseURL, manifest.users[0], ['EQ desktop'])
    const receivers: Awaited<ReturnType<typeof openInstallations>> = []
    try {
      await spaNavigate(first.page)('/equalizer')
      const original = await applyWorkingSettings(first.page, {
        eqMode: 'parametric',
        enabled: true,
        preampDb: -5,
        filters: [
          { enabled: true, type: 'lowshelf', frequency: 73, gain: 3, q: 0.7 },
          { enabled: true, type: 'peaking', frequency: 317, gain: -4, q: 1.25 },
          { enabled: true, type: 'highshelf', frequency: 6700, gain: 2, q: 0.8 },
        ],
        compressionEnabled: true,
        compressorThreshold: -21,
        stereoEnabled: true,
        stereoWidth: 1.2,
        crossfeedEnabled: true,
        crossfeedPreset: 'light',
      })
      const headphones = await createProfile(first.page, 'HD 600')
      expect(headphones.payload).toEqual(original)
      await applyWorkingSettings(first.page, { preampDb: -2, filters: [] })
      const speakers = await createProfile(first.page, 'Speakers')
      const [second, third] = await openInstallations(browser, baseURL, manifest.users[0], [
        'EQ headphones', 'EQ speakers',
      ])
      receivers.push(second, third)

      // The real session plays a fixture-owned song. Media remains local to the preview.
      await spaNavigate(second.page)('/music/songs')
      await fixtureSongRow(second.page).dblclick()
      await expect(second.page.getByRole('region', { name: 'Playback', exact: true })
        .getByRole('button', { name: 'Pause', exact: true })).toBeVisible()
      await spaNavigate(second.page)('/equalizer')
      await assignNamedOutput(second.page, 'Listening headphones', headphones.publicId)
      await expect.poll(async () => (await readAppliedGraph(second.page))?.settings).toEqual(original)
      await expect.poll(async () => {
        const graph = await readAppliedGraph(second.page)
        return Math.abs((graph?.preampGain ?? 1) - 10 ** (original.preampDb / 20))
      }).toBeLessThan(0.0001)
      const before = await readAppliedGraph(second.page)
      expect(before?.contextState).toBe('running')
      await spaNavigate(second.page)('/music')

      await spaNavigate(third.page)('/equalizer')
      await assignNamedOutput(third.page, 'Living room speakers', speakers.publicId)
      await spaNavigate(third.page)('/music')
      await expect.poll(async () => (await readAppliedGraph(third.page))?.settings).toEqual(speakers.payload)
      // The preamp reaches a new level over a ramp.
      await expect.poll(async () => {
        const graph = await readAppliedGraph(third.page)
        return Math.abs((graph?.preampGain ?? 1) - 10 ** (speakers.payload.preampDb / 20))
      }).toBeLessThan(0.0001)
      const untouched = await readAppliedGraph(third.page)

      await selectProfile(first.page, 'HD 600')
      await applyWorkingSettings(first.page, { preampDb: -9 })
      const saved = first.page.waitForResponse(answer =>
        new URL(answer.url()).pathname === `/api/user/eq-profiles/${headphones.publicId}`
        && answer.request().method() === 'PUT')
      await first.page.getByRole('group', { name: 'HD 600', exact: true }).getByRole('button', { name: 'Save', exact: true }).click()
      const answer = await saved
      expect(answer.ok()).toBe(true)
      const winner = (await answer.json()).data as SavedProfile
      expect(winner.revision ?? winner.version).toBeGreaterThan(headphones.revision ?? headphones.version)
      await expect.poll(async () => (await readAppliedGraph(second.page))?.revision, { timeout: 30_000 })
        .toBe(winner.revision ?? winner.version)
      await expect.poll(async () => (await readAppliedGraph(second.page))?.settings.preampDb).toBe(-9)
      await expect.poll(async () => {
        const after = await readAppliedGraph(second.page)
        return after?.responseDb.map((value, index) => Math.round((value - before!.responseDb[index]) * 10) / 10)
      }).toEqual([-4, -4, -4, -4, -4])
      await expect.poll(async () => (await readAppliedGraph(third.page))?.profileRevisions[headphones.publicId],
        { timeout: 30_000, message: 'the unrelated installation processes the same saved profile revision' })
        .toBe(winner.version)
      const after = await readAppliedGraph(third.page)
      expect(after?.profileId).toBe(speakers.publicId)
      expect(after?.settings).toEqual(untouched?.settings)
      after!.responseDb.forEach((gain, index) => expect(gain).toBeCloseTo(untouched!.responseDb[index], 2))
      const persisted = await authenticatedGet<{ data: SavedProfile }>(first.page, `/api/user/eq-profiles/${headphones.publicId}`)
      expect(persisted.data.payload.preampDb).toBe(-9)
      expect(persisted.data.revision ?? persisted.data.version).toBe(winner.revision ?? winner.version)
      await second.page.reload()
      await expect.poll(async () => (await readAppliedGraph(second.page))?.profileId).toBe(headphones.publicId)
      const play = second.page.getByRole('region', { name: 'Playback', exact: true })
        .getByRole('button', { name: 'Play', exact: true })
      if (await play.isVisible()) await play.click()
      await expect.poll(async () => (await readAppliedGraph(second.page))?.contextState).toBe('running')
      await expect.poll(async () => (await readAppliedGraph(second.page))?.settings.preampDb).toBe(-9)
      await expect.poll(async () => {
        const reloaded = await readAppliedGraph(second.page)
        return Math.abs((reloaded?.preampGain ?? 1) - 10 ** (-9 / 20))
      }).toBeLessThan(0.0001)
      await testInfo.attach('native-eq-graph', {
        body: JSON.stringify({ before, applied: await readAppliedGraph(second.page), untouched: after, persisted: persisted.data }, null, 2),
        contentType: 'application/json',
      })
    } finally {
      await Promise.all(receivers.map(receiver => receiver.context.close()))
      await first.context.close()
    }
  })
})

test('two saves based on one revision keep the last server-accepted payload', async ({ browser, baseURL }) => {
  await withFixtureRun(async (manifest) => {
    const [first, second] = await openInstallations(browser, baseURL, manifest.users[0], [
      'First editor', 'Second editor',
    ])
    try {
      await spaNavigate(first.page)('/equalizer')
      const profile = await createProfile(first.page, 'Shared correction')
      await spaNavigate(second.page)('/equalizer')
      await selectProfile(first.page, profile.name)
      await selectProfile(second.page, profile.name)
      await applyWorkingSettings(first.page, { preampDb: -3 })
      await applyWorkingSettings(second.page, { preampDb: -7 })
      const save = async (page: typeof first.page) => {
        const response = page.waitForResponse(answer =>
          new URL(answer.url()).pathname === `/api/user/eq-profiles/${profile.publicId}`
          && answer.request().method() === 'PUT')
        await page.getByRole('group', { name: profile.name, exact: true }).getByRole('button', { name: 'Save', exact: true }).click()
        const answer = await response
        expect(answer.ok()).toBe(true)
        return (await answer.json()).data as SavedProfile
      }
      const earlier = await save(first.page)
      const secondRow = second.page.getByRole('group', { name: profile.name, exact: true })
      await expect(secondRow).toContainText(`Revision ${earlier.version}`)
      await expect(secondRow).toContainText(`Saved ${earlier.updatedAt}`)
      await expect(secondRow.getByRole('button', { name: 'Resume draft', exact: true })).toBeVisible()
      const winner = await save(second.page)
      expect(winner.revision ?? winner.version).toBeGreaterThan(earlier.revision ?? earlier.version)
      expect(winner.payload.preampDb).toBe(-7)
      await expect(first.page.getByRole('group', { name: profile.name, exact: true }))
        .toContainText(`Revision ${winner.revision ?? winner.version}`)
      await expect(first.page.getByRole('group', { name: profile.name, exact: true }))
        .toContainText(`Saved ${winner.updatedAt}`)
      const stored = await authenticatedGet<{ data: SavedProfile }>(first.page, `/api/user/eq-profiles/${profile.publicId}`)
      expect(stored.data.payload.preampDb).toBe(-7)
    } finally {
      await second.context.close()
      await first.context.close()
    }
  })
})
