import { expect, test, type Page } from '@playwright/test'
import { spaNavigate } from '../fixtures'
import { withVideoFixture } from './fixtures'

function viewingRow(page: Page, title: string) {
  return page.getByRole('heading', { name: title, exact: true })
    .locator('xpath=ancestor::section[1]')
}

async function playingMedia(page: Page) {
  await expect.poll(() => page.locator('video').evaluateAll(elements => elements.some(element =>
    element instanceof HTMLVideoElement && element.readyState >= 3 && !element.paused && !element.seeking
  ))).toBe(true)
}

test('a second device receives and opens an episode resume on TV Home', { tag: '@firefox' }, async ({ browser, baseURL }) => {
  test.setTimeout(240_000)
  if (!baseURL) throw new Error('An isolated E2E_BASE_URL is required.')

  await withVideoFixture(browser, baseURL, { delivery: 'original' }, async scope => {
    const { member, secondMember, manifest } = scope
    const receiver = await scope.openMemberDevice()
    const resumeName = `Resume ${manifest.series.name}: ${manifest.episodes.first.name}`
    await spaNavigate(receiver)('/tv')
    await expect(receiver.getByRole('heading', { name: 'Continue Watching', exact: true })).toBeVisible()
    await expect(receiver.getByRole('heading', { name: 'Up Next', exact: true })).toBeVisible()
    await expect(receiver.getByRole('button', { name: resumeName, exact: true })).toHaveCount(0)
    await spaNavigate(secondMember)('/tv')

    await spaNavigate(member)(`/tv/series/${manifest.series.publicId}`)
    await member.getByRole('button', { name: `Play ${manifest.episodes.first.name}`, exact: true }).click()
    const player = member.getByRole('dialog', { name: manifest.episodes.first.name, exact: true })
    await expect(player.getByRole('button', { name: 'Pause', exact: true })).toBeVisible()
    await playingMedia(member)
    await player.getByRole('button', { name: 'Forward 10 seconds (→)', exact: true }).click()
    await player.getByRole('button', { name: 'Pause', exact: true }).click()
    await expect.poll(async () => {
      const state = await scope.inspect()
      return state.member.resumes.find(item => item.videoPublicId === manifest.span.videoPublicId)?.positionSeconds ?? 0
    }).toBeGreaterThan(5)
    const saved = (await scope.inspect()).member.resumes.find(item => item.videoPublicId === manifest.span.videoPublicId)!.positionSeconds!
    await player.getByRole('button', { name: 'Back', exact: true }).click()
    await expect(member.locator('video')).toHaveCount(0)

    await expect(receiver.getByRole('button', { name: resumeName, exact: true })).toBeVisible({ timeout: 30_000 })
    await expect(secondMember.getByRole('button', { name: resumeName, exact: true })).toHaveCount(0)
    await receiver.getByRole('button', { name: resumeName, exact: true }).focus()
    await receiver.keyboard.press('Enter')
    const resumed = receiver.getByRole('dialog', { name: manifest.episodes.first.name, exact: true })
    await expect(resumed).toBeVisible()
    await playingMedia(receiver)
    const resumedPosition = Number(await resumed.getByRole('slider', { name: 'Seek video' }).getAttribute('aria-valuenow'))
    expect(resumedPosition).toBeGreaterThanOrEqual(saved - 1)
    expect(resumedPosition).toBeLessThan(saved + 4)
    await resumed.getByRole('button', { name: 'Back', exact: true }).click()

    await spaNavigate(receiver)('/movies')
    await expect(receiver.getByRole('heading', { name: 'Continue Watching', exact: true })).toBeVisible()
    await expect(receiver.getByRole('button', { name: resumeName, exact: true })).toHaveCount(0)

    await spaNavigate(receiver)(`/movies/${manifest.movie.publicId}`)
    await receiver.getByRole('button', { name: 'Play', exact: true }).click()
    const movie = receiver.getByRole('dialog', { name: manifest.movie.title, exact: true })
    await playingMedia(receiver)
    await movie.getByRole('button', { name: 'Forward 10 seconds (→)', exact: true }).click()
    await movie.getByRole('button', { name: 'Pause', exact: true }).click()
    await movie.getByRole('button', { name: 'Back', exact: true }).click()
    await expect(receiver.locator('video')).toHaveCount(0)
    await spaNavigate(receiver)('/movies')
    const movieResume = receiver.getByRole('button', { name: `Resume ${manifest.movie.title}`, exact: true })
    await expect(movieResume).toBeVisible({ timeout: 30_000 })
    await movieResume.focus()
    await receiver.keyboard.press('Enter')
    await expect(movie).toBeVisible()
    await playingMedia(receiver)
    await movie.getByRole('button', { name: 'Back', exact: true }).click()
  })
})

test('completion and a manual clear update both rows on another device', { tag: '@firefox' }, async ({ browser, baseURL }) => {
  test.setTimeout(240_000)
  if (!baseURL) throw new Error('An isolated E2E_BASE_URL is required.')

  await withVideoFixture(browser, baseURL, { delivery: 'original' }, async scope => {
    const { member, secondMember, manifest } = scope
    const receiver = await scope.openMemberDevice()
    await spaNavigate(receiver)('/tv')
    await spaNavigate(secondMember)('/tv')
    const continued = viewingRow(receiver, 'Continue Watching')
    const next = viewingRow(receiver, 'Up Next')

    await spaNavigate(member)('/settings')
    const autoplay = member.getByRole('switch', { name: 'Autoplay next episode', exact: true })
    await expect(autoplay).toBeChecked()
    await autoplay.click()
    await expect(autoplay).not.toBeChecked()
    await spaNavigate(member)(`/tv/series/${manifest.series.publicId}`)
    await member.getByRole('button', { name: `Play ${manifest.episodes.first.name}`, exact: true }).click()
    const player = member.getByRole('dialog', { name: manifest.episodes.first.name, exact: true })
    await expect(player.getByRole('button', { name: 'Pause', exact: true })).toBeVisible()
    await playingMedia(member)
    await player.getByRole('button', { name: 'Forward 10 seconds (→)', exact: true }).click()
    await expect.poll(async () => (await scope.inspect()).member.watchedEpisodePublicIds.sort(), {
      timeout: 40_000,
    }).toEqual([manifest.episodes.first.publicId, manifest.episodes.second.publicId].sort())
    await player.getByRole('button', { name: 'Back', exact: true }).click()
    await expect(member.locator('video')).toHaveCount(0)

    const forwardName = `Play ${manifest.series.name}: ${manifest.episodes.absolute.name}`
    await expect(next.getByRole('button', { name: forwardName, exact: true })).toBeVisible({ timeout: 30_000 })
    await expect(continued.getByRole('button', { name: /^Resume / })).toHaveCount(0)
    await expect(viewingRow(secondMember, 'Up Next').getByRole('button')).toHaveCount(0)

    await spaNavigate(member)(`/tv/episodes/${manifest.episodes.second.publicId}`)
    await member.getByRole('button', { name: `Options for ${manifest.episodes.second.name}`, exact: true }).click()
    await member.getByRole('menuitem', { name: 'Mark as unwatched', exact: true }).focus()
    const [cleared] = await Promise.all([
      member.waitForResponse(response => response.request().method() === 'PUT'
        && new URL(response.url()).pathname === `/api/activity/watched/episode/${manifest.episodes.second.publicId}`),
      member.keyboard.press('Enter'),
    ])
    expect(cleared.status()).toBe(200)
    await expect.poll(async () => (await scope.inspect()).member.watchedEpisodePublicIds)
      .toEqual([manifest.episodes.first.publicId])

    const clearedName = `Play ${manifest.series.name}: ${manifest.episodes.second.name}`
    await expect(next.getByRole('button', { name: clearedName, exact: true })).toBeVisible({ timeout: 30_000 })
    await expect(next.getByRole('button', { name: forwardName, exact: true })).toHaveCount(0)
    await expect(continued.getByRole('button', { name: /^Resume / })).toHaveCount(0)
    await expect(viewingRow(secondMember, 'Continue Watching').getByRole('button')).toHaveCount(0)
    await expect(viewingRow(secondMember, 'Up Next').getByRole('button')).toHaveCount(0)
  })
})
