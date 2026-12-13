import { expect, test, type Page } from '@playwright/test'
import {
  PartyRun,
  SyncRecorder,
  expectReconvergedAfter,
  expectSteady,
  inviteByName,
  joinFromLink,
  partyPanel,
  recordNumbers,
  startPlayback,
} from './party-fixtures'

const SONG_SECONDS = 150

/**
 * The personal player as the page holds it: its track, where its playback clock stands, and whether
 * it plays. A restored queue keeps its position on the clock until the track plays again.
 */
async function personalPlayer(page: Page) {
  return page.evaluate(async () => {
    const store = '/src/features/player/stores/player-store.ts'
    const clock = '/src/features/player/stores/player-time-tracker.ts'
    const { usePlayerStore } = await import(/* @vite-ignore */ store)
    const { getCurrentTime } = await import(/* @vite-ignore */ clock)
    const state = usePlayerStore.getState()
    const audio = state.audioElement as HTMLAudioElement | null
    return {
      title: (state.currentTrack as { title?: string } | null)?.title ?? null,
      time: getCurrentTime() as number,
      paused: state.isPlaying !== true && (audio?.paused ?? true),
    }
  })
}

function footer(page: Page) {
  return page.getByRole('region', { name: 'Playback', exact: true })
}

/** Starts a jam from the song's context menu in its album's track list and answers the party's ID from its link. */
async function startJamFromSong(page: Page, albumId: string, title: string): Promise<string> {
  await page.goto(`/music/albums/${albumId}`)
  // The menu offers Start a jam once the user's settings say they may host.
  await expect(async () => {
    await page.keyboard.press('Escape')
    await page.getByRole('main').getByText(title, { exact: true }).click({ button: 'right' })
    await expect(page.getByRole('menuitem', { name: 'Start a jam', exact: true })).toBeVisible({ timeout: 2_000 })
  }).toPass({ timeout: 30_000 })
  await page.getByRole('menuitem', { name: 'Start a jam', exact: true }).click()
  const link = partyPanel(page).getByRole('region', { name: 'Invite' }).getByRole('textbox', { name: 'Party link', exact: true })
  await expect(link).toHaveValue(/\/party\/[^/]+$/)
  return decodeURIComponent(/\/party\/([^/?#]+)$/.exec(await link.inputValue())![1]!)
}

test('three jam members stay within half a second, and leaving restores the personal queue paused @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(600_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben' }, { name: 'Cleo' }],
    songs: { count: 3, seconds: SONG_SECONDS },
  })
  let recorder: SyncRecorder | null = null
  try {
    const anna = await run.open(run.person(0))
    const ben = await run.open(run.person(1))
    const cleo = await run.open(run.person(2))
    const ids = [anna, ben, cleo].map(member => member.user.publicId)

    // Ben plays his own queue at the album's fourth track, 1:12 in.
    await ben.page.goto('/music/songs')
    await ben.page.getByText('Live song 00003', { exact: true }).dblclick()
    await expect.poll(async () => (await personalPlayer(ben.page)).paused, { timeout: 25_000 }).toBe(false)
    const seek = ben.page.locator('[data-slot="slider"]').filter({ has: ben.page.getByRole('slider', { name: 'Seek', exact: true }) })
    const bounds = await seek.boundingBox()
    if (!bounds) throw new Error('The music seek control is not visible.')
    await seek.click({ position: { x: bounds.width * (72 / SONG_SECONDS), y: bounds.height / 2 } })
    await expect.poll(async () => (await personalPlayer(ben.page)).time).toBeGreaterThan(65)

    const partyId = await startJamFromSong(anna.page, run.album!.publicId, 'Live song 00001')
    await startPlayback(anna.page)
    recorder = await SyncRecorder.start(run, partyId)
    await expect.poll(() => recorder!.latest?.playState, { timeout: 30_000 }).toBe('playing')

    await inviteByName(anna.page, ben.user.name)
    await inviteByName(anna.page, cleo.user.name)
    const personal = await personalPlayer(ben.page)
    expect(personal).toMatchObject({ title: 'Live song 00003', paused: false })
    await joinFromLink(ben.page, partyId)
    await joinFromLink(cleo.page, partyId)
    for (const id of ids) {
      await expect.poll(() => recorder!.member(id)?.health, { timeout: 30_000 }).toMatch(/^(in_sync|catching_up)$/)
    }
    const lastJoin = Math.max(...ids.map(id => recorder!.member(id)!.joinedAtMs))
    await recorder.until(lastJoin + 75_000)
    const joins = [ben, cleo].map(member => {
      const joinedAt = recorder!.member(member.user.publicId)!.joinedAtMs
      return expectReconvergedAfter(recorder!, member.user.publicId, joinedAt, joinedAt + 20_000, 'the join')
    })
    const steady = recorder.steady(ids, lastJoin + 12_000, lastJoin + 75_000)
    expectSteady(steady, 58_000)

    // Leaving gives Ben his own queue back where the jam took it, paused.
    await partyPanel(ben.page).getByRole('button', { name: 'Leave party', exact: true }).click()
    await expect.poll(() => recorder!.member(ben.user.publicId)?.leftReason ?? null, { timeout: 15_000 }).not.toBeNull()
    await expect(footer(ben.page)).toContainText('Live song 00003')
    await expect(footer(ben.page).getByRole('button', { name: 'Play', exact: true })).toBeVisible()
    const restored = await personalPlayer(ben.page)
    expect(restored.title).toBe('Live song 00003')
    expect(restored.paused).toBe(true)
    expect(restored.time, 'the queue returns where the jam set it aside').toBeGreaterThanOrEqual(personal.time - 1)
    expect(restored.time).toBeLessThanOrEqual(personal.time + 5)

    await recordNumbers(testInfo, 'jam-three-members', {
      browser: browserName,
      steady,
      joinMs: joins.map(result => result.ms),
      personalBeforeJoin: personal,
      personalRestored: restored,
      detail: { joins },
    })
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
})
