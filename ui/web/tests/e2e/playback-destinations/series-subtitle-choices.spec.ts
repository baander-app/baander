import { expect, test, type Locator, type Page } from '@playwright/test'
import type { SubtitleSelectionResource } from '../../../src/shared/api-client/gen/endpoints'
import { authenticatedGet } from '../live-updates/capacity-fixtures'
import { withVideoFixture } from '../tv/fixtures'

interface Episode {
  publicId: string
  name: string
  videoPublicId: string
  placementPublicId: string
}

interface SubtitleSeries {
  episodes: Record<'first' | 'second' | 'third', Episode>
  other: Episode
}

async function selectThisBrowser(page: Page) {
  const current = (await authenticatedGet<{ data: { activeIncarnationId: string | null } }>(page, '/api/session/snapshot')).data
  if (!current.activeIncarnationId) return
  const selector = page.getByRole('button', { name: 'Playback destination', exact: true })
  await selector.click()
  const active = page.getByRole('menuitem', { name: 'This browser — Active', exact: true })
  if (await active.count()) {
    await page.keyboard.press('Escape')
    return
  }
  const local = page.getByRole('menuitem', { name: 'This browser', exact: true })
  await expect(local).toBeEnabled()
  const transferred = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/session/transfer' && response.request().method() === 'POST',
  )
  await local.click()
  expect((await transferred).status()).toBe(200)
  await expect.poll(async () => (await authenticatedGet<{ data: { transfer: unknown } }>(page, '/api/session/snapshot')).data.transfer).toBeNull()
}

async function openEpisode(page: Page, episode: Episode): Promise<Locator> {
  await page.goto(`/tv/episodes/${episode.publicId}`)
  await selectThisBrowser(page)
  await page.getByRole('button', { name: /^(Play|Resume)$/ }).click()
  const player = page.getByRole('dialog', { name: episode.name, exact: true })
  await expect(player).toBeVisible({ timeout: 60_000 })
  await expect.poll(() => page.locator('video').evaluateAll(elements => elements.some(video =>
    video instanceof HTMLVideoElement && video.readyState >= 2,
  )), { timeout: 60_000 }).toBe(true)
  const playing = await page.locator('video').evaluate(video => video instanceof HTMLVideoElement && !video.paused)
  if (playing) await player.press('k')
  await expect.poll(() => page.locator('video').evaluateAll(elements => elements.every(video =>
    video instanceof HTMLVideoElement && video.paused,
  ))).toBe(true)
  await player.getByRole('button', { name: 'Settings', exact: true }).click()
  return player
}

async function closeEpisode(page: Page, player: Locator) {
  await player.getByRole('button', { name: 'Back', exact: true }).click()
  await expect(player).toBeHidden()
  await expect.poll(async () => (await authenticatedGet<{
    data: { observedState: string; desiredState: string }
  }>(page, '/api/session/snapshot')).data).toMatchObject({ observedState: 'stopped', desiredState: 'stopped' })
}

async function selectSubtitle(page: Page, player: Locator, title: string) {
  const saved = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/user/subtitle-preferences/series'
    && response.request().method() === 'PUT',
    { timeout: 60_000 },
  )
  await player.getByRole('combobox', { name: 'Subtitles', exact: true }).click()
  await page.getByRole('option', { name: title === 'Off' ? 'Off' : new RegExp(title), exact: title === 'Off' }).click()
  expect((await saved).status()).toBe(200)
  await expect(player.getByRole('combobox', { name: 'Subtitles', exact: true })).toContainText(title)
}

async function expectAppliedTrack(page: Page, key: string | null) {
  await expect.poll(() => page.locator('video').evaluateAll((videos, selectedKey) => {
    if (!videos.length) return false
    const tracks = videos.flatMap(video => Array.from(video.querySelectorAll('track')))
    if (selectedKey === null) return videos.every(video => video instanceof HTMLVideoElement
      && Array.from(video.textTracks).every(track => track.mode !== 'showing'))
    return tracks.some(element => element.dataset.subtitleKey === selectedKey
      && element.readyState === 2 && element.track.mode === 'showing')
  }, key), { timeout: 60_000 }).toBe(true)
}

async function preference(page: Page, episode: Episode): Promise<SubtitleSelectionResource> {
  const query = new URLSearchParams({ videoId: episode.videoPublicId, episodeId: episode.publicId })
  return (await authenticatedGet<{ data: SubtitleSelectionResource }>(page, `/api/user/subtitle-preferences?${query}`)).data
}

async function setFrenchDefault(page: Page) {
  await page.goto('/settings')
  await page.getByRole('combobox', { name: 'Subtitle preference', exact: true }).click()
  await page.getByRole('option', { name: 'Preferred language', exact: true }).click()
  await page.getByRole('textbox', { name: 'Subtitle language', exact: true }).fill('fr')
  const saved = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/user/settings/video.subtitle_language'
    && response.request().method() === 'PUT',
  )
  await page.getByRole('button', { name: 'Save', exact: true }).click()
  expect((await saved).status()).toBe(200)
}

test('series intent survives devices, missing SDH, reordered streams and Off without crossing member or series', { tag: '@firefox' }, async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(360_000)
  if (!baseURL) throw new Error('An explicit isolated preview URL is required.')

  await withVideoFixture(browser, baseURL, { delivery: 'original' }, async scope => {
    const fixture = await scope.command<SubtitleSeries>('prepare-subtitle-series')
    const evidence: Array<{ step: string; selection: SubtitleSelectionResource }> = []
    const { first, second, third } = fixture.episodes

    await setFrenchDefault(scope.member)
    const firstPlayer = await openEpisode(scope.member, first)
    await expect(firstPlayer.getByRole('combobox', { name: 'Subtitles', exact: true })).toContainText('Off')
    await selectSubtitle(scope.member, firstPlayer, 'English SDH')
    const saved = await preference(scope.member, first)
    expect(saved).toMatchObject({ choice: { mode: 'track', language: 'en', sdh: true }, effectiveTrackKey: 's3', source: 'series' })
    await expectAppliedTrack(scope.member, 's3')
    evidence.push({ step: 'explicit-sdh', selection: saved })
    await closeEpisode(scope.member, firstPlayer)

    const device = await scope.openMemberDevice()
    const secondPlayer = await openEpisode(device, second)
    await scope.member.context().close()
    await expect(secondPlayer.getByRole('combobox', { name: 'Subtitles', exact: true })).toContainText('English dialogue')
    const substituted = await preference(device, second)
    expect(substituted).toMatchObject({ version: saved.version, choice: saved.choice, effectiveTrackKey: 's2', source: 'series_substitute' })
    await expectAppliedTrack(device, 's2')
    evidence.push({ step: 'second-device-substitute', selection: substituted })
    await testInfo.attach('ordinary-english-substitution', { body: await device.screenshot(), contentType: 'image/png' })

    await closeEpisode(device, secondPlayer)
    const thirdPlayer = await openEpisode(device, third)
    await expect(thirdPlayer.getByRole('combobox', { name: 'Subtitles', exact: true })).toContainText('English SDH')
    const restored = await preference(device, third)
    expect(restored).toMatchObject({ version: saved.version, choice: saved.choice, effectiveTrackKey: 's4', source: 'series' })
    await expectAppliedTrack(device, 's4')
    evidence.push({ step: 'restored-sdh-new-index', selection: restored })
    await testInfo.attach('sdh-restored-next-episode', { body: await device.screenshot(), contentType: 'image/png' })

    await closeEpisode(device, thirdPlayer)
    const otherPlayer = await openEpisode(device, fixture.other)
    await expect(otherPlayer.getByRole('combobox', { name: 'Subtitles', exact: true })).toContainText('Off')
    expect(await preference(device, fixture.other)).toMatchObject({ choice: null, effectiveTrackKey: null, source: 'account' })

    await closeEpisode(device, otherPlayer)
    const offPlayer = await openEpisode(device, third)
    await selectSubtitle(device, offPlayer, 'Off')
    const off = await preference(device, third)
    expect(off.choice?.mode).toBe('off')
    await closeEpisode(device, offPlayer)
    const offDevice = await scope.openMemberDevice()
    const reopened = await openEpisode(offDevice, first)
    await device.context().close()
    await expect(reopened.getByRole('combobox', { name: 'Subtitles', exact: true })).toContainText('Off')
    expect(await preference(offDevice, first)).toMatchObject({ version: off.version, choice: off.choice, effectiveTrackKey: null, source: 'series' })
    await expectAppliedTrack(offDevice, null)
    evidence.push({ step: 'explicit-off-next-episode', selection: off })
    await closeEpisode(offDevice, reopened)

    const independent = await openEpisode(scope.secondMember, first)
    await expect(independent.getByRole('combobox', { name: 'Subtitles', exact: true })).toContainText('English dialogue')
    expect(await preference(scope.secondMember, first)).toMatchObject({ choice: null, effectiveTrackKey: 's2', source: 'source' })
    await closeEpisode(scope.secondMember, independent)
    await scope.secondMember.goto('/settings')
    const forced = scope.secondMember.getByRole('switch', { name: 'Forced subtitles only', exact: true })
    const forcedSaved = scope.secondMember.waitForResponse(response =>
      new URL(response.url()).pathname === '/api/user/settings/video.subtitle_forced_only'
      && response.request().method() === 'PUT',
    )
    await forced.click()
    expect((await forcedSaved).status()).toBe(200)
    const noForced = await openEpisode(scope.secondMember, first)
    await expect(noForced.getByRole('combobox', { name: 'Subtitles', exact: true })).toContainText('Off')
    expect(await preference(scope.secondMember, first)).toMatchObject({ choice: null, effectiveTrackKey: null })

    await expectAppliedTrack(scope.secondMember, null)
    await testInfo.attach('series-subtitle-choice-evidence', {
      body: JSON.stringify({ browser: testInfo.project.name, evidence }, null, 2),
      contentType: 'application/json',
    })
    await testInfo.attach('series-subtitle-off', { body: await scope.secondMember.screenshot(), contentType: 'image/png' })
  })
})
