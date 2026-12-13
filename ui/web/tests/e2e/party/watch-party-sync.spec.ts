import { expect, test } from '@playwright/test'
import {
  PartyRun,
  SYNC_BOUND_SECONDS,
  SocketGate,
  SyncRecorder,
  admit,
  anchorNear,
  expectPartyPlaying,
  expectReconvergedAfter,
  expectStagePlaying,
  expectSteady,
  memberRow,
  partyPanel,
  recordNumbers,
  seekStageTo,
  stageVideo,
  startPlayback,
  startWatchPartyFromMovie,
} from './party-fixtures'

const MOVIE_SECONDS = 600
/** A link this slow carries a fifth of the test video's bitrate: playback stalls behind it. */
const STALLING_BYTES_PER_SECOND = 16_000
/** A link this slow keeps a member buffering past the 30 s hold. */
const STARVING_BYTES_PER_SECOND = 2_000

test('two watch party members stay within half a second and come back after a join, a seek and a stall @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(600_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben' }],
    media: { movieSeconds: MOVIE_SECONDS, access: [0] },
  })
  let recorder: SyncRecorder | null = null
  try {
    const anna = await run.open(run.person(0))
    const benLink = await run.link()
    const ben = await run.open(run.person(1), { link: benLink })
    const annaId = anna.user.publicId
    const benId = ben.user.publicId

    const partyId = await startWatchPartyFromMovie(anna.page, run.media!.movie!)
    await startPlayback(anna.page)
    recorder = await SyncRecorder.start(run, partyId)
    await expectPartyPlaying(recorder, [anna])

    const joinAt = await admit(anna, ben, partyId, recorder)
    await expectPartyPlaying(recorder, [anna, ben])
    await recorder.until(joinAt + 75_000)
    const join = expectReconvergedAfter(recorder, benId, joinAt, joinAt + 20_000, 'the join')
    const steady = recorder.steady([annaId, benId], joinAt + 12_000, joinAt + 75_000)
    expectSteady(steady, 58_000)

    const seekFrom = recorder.dbTime()
    await seekStageTo(anna.page, 0.5)
    const seekAt = await anchorNear(recorder, seekFrom, MOVIE_SECONDS * 0.5)
    await recorder.until(seekAt + 20_000)
    const seek = [annaId, benId].map(user => expectReconvergedAfter(recorder!, user, seekAt, seekAt + 20_000, 'the seek'))
    await recordNumbers(testInfo, 'watch-party-sync-steady', {
      browser: browserName,
      steady,
      joinMs: join.ms,
      seekMs: { host: seek[0]!.ms, member: seek[1]!.ms },
      detail: { join, seek },
    })

    // The stall: Ben's network slows below the video's bitrate, and the host seeks past what Ben has buffered.
    const stallTarget = MOVIE_SECONDS * 0.85
    expect((await stageVideo(ben.page)).bufferedEnd, 'the stall target lies past what Ben has buffered').toBeLessThan(stallTarget - 5)
    benLink.throttle(STALLING_BYTES_PER_SECOND)
    const stallFrom = recorder.dbTime()
    await seekStageTo(anna.page, 0.85)
    await anchorNear(recorder, stallFrom, stallTarget)
    await ben.page.waitForTimeout(8_000)
    const releaseAt = recorder.dbTime()
    benLink.release()
    await recorder.until(releaseAt + 20_000)
    const stalled = recorder.reportsOf(benId, stallFrom, releaseAt)
      .filter(report => report.health === 'buffering' || Math.abs(report.reportedDrift ?? Infinity) > SYNC_BOUND_SECONDS)
    expect(stalled.length, 'Ben stalled while his network was slow').toBeGreaterThan(0)
    const stall = expectReconvergedAfter(recorder, benId, releaseAt, releaseAt + 20_000, 'the stall')

    await recordNumbers(testInfo, 'watch-party-sync-stall', {
      browser: browserName,
      stallMs: stall.ms,
      stalledReports: stalled.length,
      delayedBytes: benLink.delayedBytes,
      detail: { stall },
    })
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
})

test('a member steps out, wait for everyone holds for a buffering member, and shared control pauses everyone @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(600_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben' }, { name: 'Cleo' }],
    media: { movieSeconds: MOVIE_SECONDS, access: [0] },
  })
  let recorder: SyncRecorder | null = null
  try {
    const anna = await run.open(run.person(0))
    const benLink = await run.link()
    const cleoLink = await run.link()
    const ben = await run.open(run.person(1), { link: benLink })
    const cleo = await run.open(run.person(2), { link: cleoLink })
    const benId = ben.user.publicId
    const cleoId = cleo.user.publicId

    const partyId = await startWatchPartyFromMovie(anna.page, run.media!.movie!)
    await startPlayback(anna.page)
    recorder = await SyncRecorder.start(run, partyId)
    await expectPartyPlaying(recorder, [anna])
    await admit(anna, ben, partyId, recorder)
    await admit(anna, cleo, partyId, recorder)
    await expectPartyPlaying(recorder, [anna, ben, cleo])
    const controls = partyPanel(anna.page).getByRole('region', { name: 'Controls' })
    await controls.getByRole('switch', { name: 'Wait for everyone', exact: true }).click()
    await expect.poll(() => recorder!.latest?.waitForEveryone).toBe(true)

    // Without shared control, Ben's pause steps only Ben out; the party plays on.
    const benStage = ben.page.getByRole('region', { name: 'Party video' })
    await benStage.hover()
    await benStage.getByRole('button', { name: 'Pause', exact: true }).click()
    await expect.poll(() => recorder!.member(benId)?.state).toBe('stepped_out')
    await expect(memberRow(anna.page, ben.user.name)).toContainText('Stepped out')
    await expect(ben.page.getByText('You stepped out of the party.')).toBeVisible()
    const steppedOutAt = recorder.dbTime()
    await recorder.until(steppedOutAt + 4_000)
    expect(recorder.latest!.playState, 'the party plays on while Ben has stepped out').toBe('playing')
    expect((await stageVideo(anna.page)).paused).toBe(false)
    await ben.page.getByRole('button', { name: 'Back to the party', exact: true }).first().click()
    await expect.poll(() => recorder!.member(benId)?.state).toBe('following')
    await expectStagePlaying(ben.page)

    // A stepped-out member who buffers holds nobody: Cleo steps out, plays on her own and buffers.
    const cleoStage = cleo.page.getByRole('region', { name: 'Party video' })
    await cleoStage.hover()
    await cleoStage.getByRole('button', { name: 'Pause', exact: true }).click()
    await expect.poll(() => recorder!.member(cleoId)?.state).toBe('stepped_out')
    await cleoStage.hover()
    await cleoStage.getByRole('button', { name: 'Play', exact: true }).click()
    await expect.poll(async () => (await stageVideo(cleo.page)).paused, 'Cleo plays on her own').toBe(false)
    cleoLink.throttle(STARVING_BYTES_PER_SECOND)
    await seekStageTo(cleo.page, 0.9)
    await expect.poll(async () => (await stageVideo(cleo.page)).time, 'Cleo\'s own player moved to the seek target').toBeGreaterThan(MOVIE_SECONDS * 0.85)
    await expect.poll(() => recorder!.member(cleoId)?.health, { timeout: 15_000 }).toBe('buffering')
    const cleoBufferingAt = recorder.dbTime()
    await recorder.until(cleoBufferingAt + 6_000)
    const holdsWhileCleoBuffered = recorder.anchors.filter(anchor => anchor.at >= cleoBufferingAt && anchor.deadlineKind === 'hold')
    expect(holdsWhileCleoBuffered, 'nobody waits for a stepped-out member who buffers').toEqual([])
    expect(recorder.latest!.playState).toBe('playing')
    cleoLink.release()
    await cleo.page.getByRole('button', { name: 'Back to the party', exact: true }).first().click()
    await expect.poll(() => recorder!.member(cleoId)?.state).toBe('following')

    // A following member who buffers holds everyone for up to 30 s, then the party plays on.
    const holdTarget = MOVIE_SECONDS * 0.6
    expect((await stageVideo(ben.page)).bufferedEnd, 'the seek target lies past what Ben has buffered').toBeLessThan(holdTarget - 5)
    benLink.throttle(STARVING_BYTES_PER_SECOND)
    const seekFrom = recorder.dbTime()
    await seekStageTo(anna.page, 0.6)
    const holdStarted = () => recorder!.anchors.find(anchor => anchor.at > seekFrom && anchor.deadlineKind === 'hold') ?? null
    await expect.poll(holdStarted, { timeout: 15_000 }).not.toBeNull()
    const hold = holdStarted()!
    expect(hold.playState, 'the hold pauses the party').toBe('paused')
    await expect.poll(() => recorder!.latest!.deadlineKind === null && recorder!.latest!.playState === 'playing', { timeout: 45_000 }).toBe(true)
    const heldMs = recorder.latest!.anchorAtMs! - hold.anchorAtMs
    expect(heldMs, 'the party resumes after about 30 s').toBeGreaterThanOrEqual(29_000)
    expect(heldMs).toBeLessThanOrEqual(34_000)
    expect(recorder.member(benId)?.health, 'Ben, still without data, catches up behind the party').not.toBe('in_sync')
    const releaseAt = recorder.dbTime()
    benLink.release()
    await recorder.until(releaseAt + 20_000)
    const caughtUp = expectReconvergedAfter(recorder, benId, releaseAt, releaseAt + 20_000, 'the hold ran out')

    // With shared control on, Ben's pause pauses the party for everyone.
    await controls.getByRole('switch', { name: 'Everyone controls playback', exact: true }).click()
    await expect.poll(() => recorder!.latest?.controlShared).toBe(true)
    await benStage.hover()
    await benStage.getByRole('button', { name: 'Pause', exact: true }).click()
    await expect.poll(() => recorder!.latest?.playState).toBe('paused')
    expect(recorder.member(benId)?.state).toBe('following')
    for (const member of [anna, cleo]) {
      await expect.poll(async () => (await stageVideo(member.page)).paused).toBe(true)
    }

    await recordNumbers(testInfo, 'watch-party-step-out-and-wait', {
      browser: browserName,
      heldMs,
      benCaughtUpMs: caughtUp.ms,
      benDelayedBytes: benLink.delayedBytes,
      cleoDelayedBytes: cleoLink.delayedBytes,
      detail: { caughtUp },
    })
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
})

test('an away host passes the role to the earliest-joined member who may host @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(420_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben', mayHost: false }, { name: 'Cleo' }, { name: 'Dan' }],
    media: { movieSeconds: MOVIE_SECONDS, access: [0] },
  })
  let recorder: SyncRecorder | null = null
  try {
    const gates: SocketGate[] = []
    const anna = await run.open(run.person(0), { prepare: async page => { gates.push(await SocketGate.install(page)) } })
    const ben = await run.open(run.person(1))
    const cleo = await run.open(run.person(2))
    const dan = await run.open(run.person(3))
    const annaId = anna.user.publicId

    const partyId = await startWatchPartyFromMovie(anna.page, run.media!.movie!)
    await startPlayback(anna.page)
    recorder = await SyncRecorder.start(run, partyId)
    await expectPartyPlaying(recorder, [anna])
    for (const member of [ben, cleo, dan]) await admit(anna, member, partyId, recorder)
    await expectPartyPlaying(recorder, [anna, ben, cleo, dan])

    // The laptop sleeps: the server hears nothing more from Anna, and her page sees no close.
    gates[0]!.sleep()
    const sleptAt = recorder.dbTime()
    await expect.poll(() => recorder!.member(annaId)?.state, { timeout: 120_000, intervals: [1_000] }).toBe('away')
    const awayAt = recorder.dbTime()
    const lastReportAt = recorder.member(annaId)!.leaseExpiresAtMs! - 60_000
    expect(awayAt - lastReportAt, 'Anna counts as away once 60 s pass without her').toBeGreaterThanOrEqual(60_000)
    await expect.poll(() => recorder!.latest?.host, { timeout: 15_000 }).toBe(cleo.user.publicId)
    for (const member of [ben, cleo, dan]) {
      await expect(memberRow(member.page, anna.user.name)).toContainText('Away')
      await expect(memberRow(member.page, cleo.user.name)).toContainText('Host')
    }
    expect(recorder.latest!.playState, 'the party plays on under its new host').toBe('playing')

    await recordNumbers(testInfo, 'watch-party-away-host', {
      browser: browserName,
      awayAfterSleepMs: awayAt - sleptAt,
      awayAfterLastReportMs: awayAt - lastReportAt,
    })
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
})
