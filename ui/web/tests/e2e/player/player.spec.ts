import type { Page } from '@playwright/test'
import { test as base, expect } from '../fixtures'
import { withFixtureRun } from '../live-updates/capacity-fixtures'
import { openSessionTab } from '../playback-destinations/session-tabs'
import { main } from '../selectors'

const playback = (page: Page) => page.getByRole('region', { name: 'Playback', exact: true })
const nowPlaying = (page: Page) => playback(page).getByRole('group', { name: 'Now playing' })
const button = (page: Page, name: string) => playback(page).getByRole('button', { name, exact: true })

/**
 * The album page of two fixture songs. The listening session belongs to the account, and a page
 * that goes away while it plays keeps it, so each test plays as a user of its own.
 */
const test = base.extend<{ album: Page }>({
  album: async ({ browser, baseURL }, provide) => {
    await withFixtureRun(async (manifest, fixture) => {
      await fixture.request({ op: 'catalog', albums: 1, songs: 2 })
      const tab = await openSessionTab(browser, baseURL, manifest.users[0], 'Player browser')
      try {
        await tab.page.goto(`/music/albums/${manifest.album.publicId}`)
        await expect(main(tab.page).getByRole('button', { name: /^Play Live song/ })).toHaveCount(2)
        await provide(tab.page)
      } finally {
        await tab.context.close()
      }
    })
  },
})

test.describe('Player bar', () => {
  test('shows the song that plays, pauses and resumes it, and goes to the next and back', async ({ album: page }) => {
    const songs = main(page).getByRole('button', { name: /^Play Live song/ })
    const [first, second] = (await songs.evaluateAll(all => all.map(one => one.getAttribute('aria-label')!.slice('Play '.length))))

    await songs.first().click()
    await expect(nowPlaying(page)).toContainText(first)
    await button(page, 'Pause').click()
    await button(page, 'Play').click()
    await expect(button(page, 'Pause')).toBeVisible()

    await button(page, 'Next').click()
    await expect(nowPlaying(page)).toContainText(second)

    await button(page, 'Previous').click()
    await expect(nowPlaying(page)).toContainText(first)
  })

  test('mutes and restores the sound', async ({ album: page }) => {
    await main(page).getByRole('button', { name: /^Play Live song/ }).first().click()

    await button(page, 'Mute').click()
    await expect(button(page, 'Unmute')).toBeVisible()

    await button(page, 'Unmute').click()

    await expect(button(page, 'Mute')).toBeVisible()
  })
})
