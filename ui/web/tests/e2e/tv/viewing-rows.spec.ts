import { expect, test } from '@playwright/test'
import { spaNavigate } from '../fixtures'
import { withVideoFixture } from './fixtures'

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
    await expect.poll(async () => receiver.locator('video').evaluateAll(elements => elements.some(element =>
      element instanceof HTMLVideoElement && !element.paused && element.currentTime >= saved - 1
    ))).toBe(true)
    expect(Number(await resumed.getByRole('slider', { name: 'Seek video' }).getAttribute('aria-valuenow'))).toBeGreaterThanOrEqual(saved - 1)
    await resumed.getByRole('button', { name: 'Back', exact: true }).click()

    await spaNavigate(receiver)('/movies')
    await expect(receiver.getByRole('heading', { name: 'Continue Watching', exact: true })).toBeVisible()
    await expect(receiver.getByRole('button', { name: resumeName, exact: true })).toHaveCount(0)
  })
})
