import { expect, test, type Page } from '@playwright/test'
import {
  PartyRun,
  SYNC_BOUND_SECONDS,
  SyncRecorder,
  admit,
  expectPartyPlaying,
  expectStagePlaying,
  inviteByName,
  memberRow,
  openInApp,
  partyPanel,
  partyPath,
  recordNumbers,
  startPlayback,
  startWatchPartyFromMovie,
} from './party-fixtures'

const REFUSAL = {
  ended: 'The party has ended. Ask the host to start a new one.',
  full: 'The party is full. Try again when someone leaves.',
  declined: 'The host declined your request to join. Ask the host to invite you by name.',
  removed: 'The host removed you from the party. Ask the host to invite you again.',
  switchedOff: 'Parties are switched off on this server. Ask an administrator to switch them on.',
  concurrent: 'As many parties as this server allows are running. Try again when one ends.',
  noStream: 'No stream is free for this party. Try again when another member stops playing.',
  mayNotHost: 'You may not host parties. Ask an administrator for permission, or join a party someone else hosts.',
}

/** Chooses "Start a watch party" in the movie's menu, as a user who wants to host does. */
async function tryToStartWatchParty(page: Page, movie: { publicId: string; title: string }): Promise<void> {
  await page.goto(`/movies/${movie.publicId}`)
  await page.getByRole('button', { name: `Options for ${movie.title}`, exact: true }).click()
  await page.getByRole('menuitem', { name: 'Start a watch party', exact: true }).click()
}

test('a party link opened in a new tab shows an invited user Join and anyone else Ask to join @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(240_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben' }, { name: 'Cleo' }],
    media: { movieSeconds: 300, access: [0] },
  })
  try {
    const anna = await run.open(run.person(0))
    const ben = await run.open(run.person(1))
    const cleo = await run.open(run.person(2))
    const partyId = await startWatchPartyFromMovie(anna.page, run.media!.movie!)
    await inviteByName(anna.page, ben.user.name)

    // A link posted in a chat opens as a new page load, not inside a running app.
    await ben.page.goto(partyPath(partyId))
    await expect(ben.page.getByText('You are invited. Join to play along from where the party is now.')).toBeVisible({ timeout: 20_000 })
    await expect(ben.page.getByRole('button', { name: 'Join', exact: true })).toBeVisible()
    await cleo.page.goto(partyPath(partyId))
    await expect(cleo.page.getByRole('button', { name: 'Ask to join', exact: true })).toBeVisible({ timeout: 20_000 })
  } finally {
    await run.close(testInfo)
  }
})

test('asking to join is declined, and full, removed and ended parties say what to do next @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(300_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben' }, { name: 'Cleo' }, { name: 'Dan' }],
    media: { movieSeconds: 300, access: [0] },
  })
  let recorder: SyncRecorder | null = null
  try {
    const anna = await run.open(run.person(0))
    const ben = await run.open(run.person(1))
    const cleo = await run.open(run.person(2))
    const dan = await run.open(run.person(3))
    const movie = run.media!.movie!

    const partyId = await startWatchPartyFromMovie(anna.page, movie)
    await startPlayback(anna.page)
    recorder = await SyncRecorder.start(run, partyId)
    await expectPartyPlaying(recorder, [anna])
    await admit(anna, ben, partyId, recorder)

    // Cleo has no invitation: the link shows the host and the kind of party, nothing else.
    await openInApp(cleo.page, partyPath(partyId))
    const cleoMain = cleo.page.getByRole('main')
    await expect(cleoMain.getByRole('heading', { name: 'Watch party', exact: true })).toBeVisible()
    await expect(cleoMain).toContainText(`Hosted by ${anna.user.name}`)
    await expect(cleoMain).toContainText('Ask the host to let you in.')
    await expect(cleoMain).not.toContainText(movie.title)
    await expect(cleoMain).not.toContainText(ben.user.name)
    await cleoMain.getByRole('button', { name: 'Ask to join', exact: true }).click()
    await expect(cleoMain).toContainText(`Waiting for ${anna.user.name}…`)
    const requests = partyPanel(anna.page).getByRole('region', { name: 'Asking to join' })
    await expect(requests).toContainText(cleo.user.name)
    await requests.getByRole('button', { name: 'Decline', exact: true }).click()
    await expect(cleo.page.getByText(REFUSAL.declined).first()).toBeVisible()
    await expect(cleoMain.getByRole('button', { name: 'Ask to join', exact: true })).toHaveCount(0)

    // With room for two, Dan's invitation finds the party full.
    await run.settings({ 'party.max_members': 2 })
    await inviteByName(anna.page, dan.user.name)
    await openInApp(dan.page, partyPath(partyId))
    await dan.page.getByRole('button', { name: 'Join', exact: true }).click()
    await expect(dan.page.getByRole('main')).toContainText(REFUSAL.full)

    // Ben is removed: he hears it, and his link says so.
    await memberRow(anna.page, ben.user.name).getByRole('button', { name: `Actions for ${ben.user.name}`, exact: true }).click()
    await anna.page.getByRole('menuitem', { name: 'Remove from party', exact: true }).click()
    await anna.page.getByRole('dialog').getByRole('button', { name: 'Remove', exact: true }).click()
    await expect(ben.page.getByText(REFUSAL.removed).first()).toBeVisible()
    await openInApp(ben.page, partyPath(partyId))
    await expect(ben.page.getByRole('main').getByRole('status')).toContainText(REFUSAL.removed)

    // Dan's invitation outlives the party; joining it then says the party has ended.
    await openInApp(dan.page, '/party/invitations')
    const invitation = dan.page.getByRole('listitem').filter({ hasText: `Hosted by ${anna.user.name}` })
    await expect(invitation).toBeVisible()
    await partyPanel(anna.page).getByRole('region', { name: 'Controls' }).getByRole('button', { name: 'End party', exact: true }).click()
    await anna.page.getByRole('dialog').getByRole('button', { name: 'End party', exact: true }).click()
    await expect.poll(() => recorder!.latest?.endedAtMs ?? null).not.toBeNull()
    await invitation.getByRole('button', { name: 'Join', exact: true }).click()
    await expect(dan.page.getByRole('alert')).toContainText(REFUSAL.ended)
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
})

test('switched-off parties, the party limit and a user who may not host are refused with their messages @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(300_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben', mayHost: false }, { name: 'Cleo' }],
    media: { movieSeconds: 300, access: [0, 1, 2] },
  })
  try {
    const anna = await run.open(run.person(0))
    const ben = await run.open(run.person(1))
    const cleo = await run.open(run.person(2))
    const movie = run.media!.movie!

    await run.settings({ 'party.enabled': false })
    await tryToStartWatchParty(anna.page, movie)
    await expect(anna.page.getByText(REFUSAL.switchedOff)).toBeVisible()
    await run.settings({ 'party.enabled': true })

    // Ben's page still reads the permission an administrator has just taken away.
    await ben.page.route(url => url.pathname === '/api/user/settings', async route => {
      const response = await route.fetch()
      const body = await response.json() as { data?: { key: string; value: unknown }[] }
      for (const setting of body.data ?? []) {
        if (setting.key === 'party.may_host') setting.value = true
      }
      await route.fulfill({ response, json: body })
    })
    await ben.page.reload()
    await tryToStartWatchParty(ben.page, movie)
    await expect(ben.page.getByText(REFUSAL.mayNotHost)).toBeVisible()

    await run.settings({ 'party.max_concurrent': 1 })
    const partyId = await startWatchPartyFromMovie(anna.page, movie)
    await tryToStartWatchParty(cleo.page, movie)
    await expect(cleo.page.getByText(REFUSAL.concurrent)).toBeVisible()

    // The host role cannot pass to Ben either.
    await inviteByName(anna.page, ben.user.name)
    await openInApp(ben.page, partyPath(partyId))
    await ben.page.getByRole('button', { name: 'Join', exact: true }).click()
    await expect(memberRow(anna.page, ben.user.name)).toBeVisible()
    await memberRow(anna.page, ben.user.name).getByRole('button', { name: `Actions for ${ben.user.name}`, exact: true }).click()
    await anna.page.getByRole('menuitem', { name: 'Make host', exact: true }).click()
    await anna.page.getByRole('dialog').getByRole('button', { name: 'Make host', exact: true }).click()
    await expect(anna.page.getByText(`${ben.user.name} may not host parties. Choose another member.`)).toBeVisible()
  } finally {
    await run.close(testInfo)
  }
})

test('a member who needs an encode when no stream is free is told so, and the others play on @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(300_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben' }],
    media: { movieSeconds: 300, codec: 'mpeg4', access: [0] },
  })
  let recorder: SyncRecorder | null = null
  try {
    await run.settings({ 'party.max_transcode_slots': 1 })
    const anna = await run.open(run.person(0))
    const ben = await run.open(run.person(1))
    const annaId = anna.user.publicId
    const benId = ben.user.publicId

    const partyId = await startWatchPartyFromMovie(anna.page, run.media!.movie!)
    await startPlayback(anna.page)
    recorder = await SyncRecorder.start(run, partyId)
    await expect.poll(() => recorder!.latest?.playState, { timeout: 60_000 }).toBe('playing')
    await expectStagePlaying(anna.page)
    await expect.poll(() => recorder!.member(annaId)?.health, { timeout: 60_000 }).toBe('in_sync')

    await admit(anna, ben, partyId, recorder)
    await expect(ben.page.getByText(REFUSAL.noStream).first()).toBeVisible({ timeout: 30_000 })
    await expect.poll(() => recorder!.member(benId)?.health, { timeout: 15_000 }).toBe('no_stream')
    await expect(memberRow(anna.page, ben.user.name)).toContainText('No stream')
    const refusedAt = recorder.dbTime()
    await recorder.until(refusedAt + 10_000)
    const annaAfter = recorder.reportsOf(annaId, refusedAt)
    await recordNumbers(testInfo, 'refusal-no-stream', {
      browser: browserName,
      annaReportsAfterRefusal: annaAfter.map(report => ({ health: report.health, reportedDrift: report.reportedDrift })),
    })
    expect(annaAfter.length).toBeGreaterThan(2)
    for (const report of annaAfter) {
      expect(report.health, 'Anna keeps her stream').toMatch(/^(in_sync|catching_up)$/)
      expect(Math.abs(report.reportedDrift ?? Infinity), 'Anna stays within the bound').toBeLessThanOrEqual(SYNC_BOUND_SECONDS)
    }
    expect(recorder.latest!.playState).toBe('playing')
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
})
