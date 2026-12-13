import { expect, test, type Page } from '@playwright/test'
import {
  PartyRun,
  SYNC_BOUND_SECONDS,
  SyncRecorder,
  expectReconvergedAfter,
  expectStagePlaying,
  inviteByName,
  openInApp,
  partyIdFrom,
  partyPath,
  recordNumbers,
  startPlayback,
} from './party-fixtures'

const FIRST_EPISODE_SECONDS = 20

/** Chooses the item in the episode's menu; the page opens inside the app, which keeps the followed party. */
async function episodeMenu(page: Page, episode: { publicId: string; name: string }, item: string): Promise<void> {
  await openInApp(page, `/tv/episodes/${episode.publicId}`)
  await page.getByRole('button', { name: `Options for ${episode.name}`, exact: true }).click()
  await page.getByRole('menuitem', { name: item, exact: true }).click()
}

test('a member who joins in the last second of an episode lands on the next one in sync @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(300_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben' }],
    media: { episodeSeconds: [FIRST_EPISODE_SECONDS, 60], access: [0] },
  })
  let recorder: SyncRecorder | null = null
  try {
    const anna = await run.open(run.person(0))
    const ben = await run.open(run.person(1))
    const benId = ben.user.publicId
    const [first, second] = run.media!.episodes

    await episodeMenu(anna.page, first!, 'Start a watch party')
    await expect(anna.page).toHaveURL(/\/party\/[^/]+$/)
    const partyId = partyIdFrom(anna.page)
    recorder = await SyncRecorder.start(run, partyId, 200)
    await expect.poll(() => recorder!.member(anna.user.publicId)?.loaded, { timeout: 30_000 }).toBe(true)
    // The queue's own Add to party leads to the catalog too: the host leaves the stage to add.
    await episodeMenu(anna.page, second!, 'Add to party')
    await expect(anna.page.getByText('Added to the party.')).toBeVisible()
    await openInApp(anna.page, partyPath(partyId))
    await inviteByName(anna.page, ben.user.name)
    await openInApp(ben.page, partyPath(partyId))
    const join = ben.page.getByRole('button', { name: 'Join', exact: true })
    await expect(join).toBeVisible()

    await startPlayback(anna.page)
    await expect.poll(() => recorder!.latest?.playState, { timeout: 30_000 }).toBe('playing')
    await expectStagePlaying(anna.page)
    const firstItem = recorder.latest!.currentItem
    const { anchorAtMs, anchorPosition } = recorder.latest!
    const lastSecond = anchorAtMs! + (FIRST_EPISODE_SECONDS - 0.7 - anchorPosition) * 1_000
    await ben.page.waitForTimeout(Math.max(0, lastSecond - recorder.dbTime()))
    await join.click()

    await expect.poll(() => recorder!.member(benId)?.joinedAtMs ?? null, { timeout: 15_000 }).not.toBeNull()
    const joinedAt = recorder.member(benId)!.joinedAtMs
    const joinedPosition = anchorPosition + (joinedAt - anchorAtMs!) / 1_000
    expect(recorder.anchors.filter(anchor => anchor.at <= joinedAt && anchor.item !== firstItem), 'Ben joined while the first episode played').toEqual([])
    expect(joinedPosition, 'Ben joined in the first episode\'s last second').toBeGreaterThanOrEqual(FIRST_EPISODE_SECONDS - 1)
    expect(joinedPosition).toBeLessThan(FIRST_EPISODE_SECONDS)

    const secondPlaying = () => recorder!.anchors.find(anchor => anchor.item !== firstItem && anchor.playState === 'playing') ?? null
    await expect.poll(secondPlaying, { timeout: 60_000 }).not.toBeNull()
    const secondStartedAt = secondPlaying()!.anchorAtMs
    await expectStagePlaying(ben.page)
    await recorder.until(secondStartedAt + 20_000)
    const landed = expectReconvergedAfter(recorder, benId, secondStartedAt, secondStartedAt + 20_000, 'the next episode started')
    const onSecond = recorder.reportsOf(benId, secondStartedAt).filter(report => report.item !== firstItem)
    expect(onSecond.every(report => report.loaded), 'Ben loaded the next episode').toBe(true)
    expect(Math.abs(onSecond.at(-1)?.reportedDrift ?? Infinity)).toBeLessThanOrEqual(SYNC_BOUND_SECONDS)

    await recordNumbers(testInfo, 'late-join-tail', {
      browser: browserName,
      joinedSecondsBeforeEnd: FIRST_EPISODE_SECONDS - joinedPosition,
      nextEpisodeStartedAfterJoinMs: secondStartedAt - joinedAt,
      inBoundAfterStartMs: landed.ms,
      detail: { landed },
    })
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
})
