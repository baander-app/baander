import { expect, test } from '@playwright/test'
import {
  PartyRun,
  SyncRecorder,
  admit,
  expectPartyPlaying,
  openInApp,
  partyPath,
  startPlayback,
  startWatchPartyFromMovie,
} from './party-fixtures'

const REMOVED_BY_ADMINISTRATOR = 'An administrator removed you from the party. Ask an administrator before you join again.'
const ENDED_BY_ADMINISTRATOR = 'An administrator ended the party.'

test('a super admin removes a member and ends a party, the members are told, and the record names both actions @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(300_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, {
    people: [{ name: 'Anna' }, { name: 'Ben' }, { name: 'Cleo' }],
    media: { movieSeconds: 300, access: [0] },
    superAdmin: true,
  })
  let recorder: SyncRecorder | null = null
  try {
    const anna = await run.open(run.person(0))
    const ben = await run.open(run.person(1))
    const cleo = await run.open(run.person(2))
    const admin = await run.open({ ...run.manifest.observer, name: 'Admin' })

    const partyId = await startWatchPartyFromMovie(anna.page, run.media!.movie!)
    await startPlayback(anna.page)
    recorder = await SyncRecorder.start(run, partyId)
    await expectPartyPlaying(recorder, [anna])
    await admit(anna, ben, partyId, recorder)
    await admit(anna, cleo, partyId, recorder)

    await admin.page.goto('/admin/parties')
    const card = admin.page.getByRole('main').locator('section').filter({ hasText: run.media!.movie!.title }).filter({
      has: admin.page.getByRole('button', { name: 'End party', exact: true }),
    })
    await card.getByRole('button', { name: `Remove ${ben.user.name} from the party`, exact: true }).click()
    await admin.page.getByRole('dialog').getByRole('button', { name: 'Remove', exact: true }).click()
    await expect.poll(() => recorder!.member(ben.user.publicId)?.leftReason ?? null, { timeout: 15_000 }).not.toBeNull()
    await expect(ben.page.getByText(REMOVED_BY_ADMINISTRATOR).first()).toBeVisible()
    await openInApp(ben.page, partyPath(partyId))
    await expect(ben.page.getByRole('main').getByRole('status')).toContainText(REMOVED_BY_ADMINISTRATOR)

    await card.getByRole('button', { name: 'End party', exact: true }).click()
    await admin.page.getByRole('dialog').getByRole('button', { name: 'End party', exact: true }).click()
    await expect.poll(() => recorder!.latest?.endedAtMs ?? null, { timeout: 15_000 }).not.toBeNull()
    // An ended party opens its recap, which says who ended it.
    for (const member of [anna, cleo]) {
      await expect(member.page.getByText(ENDED_BY_ADMINISTRATOR, { exact: true }).first()).toBeVisible()
      await expect(member.page.getByText('What played', { exact: true }).first()).toBeVisible()
    }

    await admin.page.goto('/admin/security?tab=actions')
    const actions = admin.page.getByRole('list', { name: 'Administrator actions' }).getByRole('listitem')
    await expect(actions.filter({ hasText: `ended a party that ${anna.user.name} hosted.` })).toHaveCount(1)
    await expect(actions.filter({ hasText: `removed ${ben.user.name} from a party.` })).toHaveCount(1)
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
})
