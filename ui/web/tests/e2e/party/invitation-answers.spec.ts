import { expect, test } from '@playwright/test'
import {
  PartyRun,
  inviteByName,
  memberRow,
  openInApp,
  partyPanel,
  partyPath,
  startWatchPartyFromMovie,
} from './party-fixtures'

test('an invited user declines, the host sees it and invites again, and a declined user may still join @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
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
    const invited = partyPanel(anna.page).getByRole('list', { name: 'Invited' })
    const benInvited = invited.getByRole('listitem').filter({ hasText: ben.user.name })
    await expect(partyPanel(anna.page).getByRole('region', { name: 'Invite' })).toBeVisible()
    await expect(invited).toHaveCount(0)
    await inviteByName(anna.page, ben.user.name)
    await expect(benInvited).toBeVisible()
    await expect(benInvited.getByText('Declined')).toHaveCount(0)

    // Ben declines from the list of invitations. Nothing tells Anna's page; it reads the list again by itself.
    await openInApp(ben.page, '/party/invitations')
    const invitation = ben.page.getByRole('listitem').filter({ hasText: `Hosted by ${anna.user.name}` })
    await invitation.getByRole('button', { name: 'Decline', exact: true }).click()
    await expect(ben.page.getByText('You have no party invitations.')).toBeVisible()
    await expect(benInvited.getByText('Declined')).toBeVisible({ timeout: 10_000 })

    // A second invitation is a new one: Ben's list has it, and the next answer is on the link.
    await inviteByName(anna.page, ben.user.name)
    await expect(benInvited.getByText('Declined')).toHaveCount(0)
    await ben.page.goto(partyPath(partyId))
    const benMain = ben.page.getByRole('main')
    await benMain.getByRole('button', { name: 'Decline', exact: true }).click()
    await expect(benMain).toContainText('You declined this invitation. You can still join while the party runs.')
    await expect(benMain.getByRole('button', { name: 'Decline', exact: true })).toHaveCount(0)
    await expect(benInvited.getByText('Declined')).toBeVisible({ timeout: 10_000 })
    await benMain.getByRole('button', { name: 'Join', exact: true }).click()
    await expect(memberRow(anna.page, ben.user.name)).toBeVisible()
    await expect(invited).toHaveCount(0)

    // An invitation that is withdrawn leaves Cleo the way of anyone with the link.
    await inviteByName(anna.page, cleo.user.name)
    await invited.getByRole('button', { name: `Withdraw the invitation of ${cleo.user.name}`, exact: true }).click()
    await expect(invited).toHaveCount(0)
    await openInApp(cleo.page, partyPath(partyId))
    await expect(cleo.page.getByRole('button', { name: 'Ask to join', exact: true })).toBeVisible()
  } finally {
    await run.close(testInfo)
  }
})
