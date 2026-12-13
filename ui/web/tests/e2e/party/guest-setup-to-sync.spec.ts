import { expect, test, type Page } from '@playwright/test'
import {
  PartyRun,
  SyncRecorder,
  expectPartyPlaying,
  expectReconvergedAfter,
  expectStagePlaying,
  expectSteady,
  inviteByName,
  recordNumbers,
  startPlayback,
  startWatchPartyFromMovie,
  type PartyRunOptions,
} from './party-fixtures'

const SETUP: PartyRunOptions = {
  people: [{ name: 'Anna' }],
  media: { movieSeconds: 300, access: [0] },
  superAdmin: true,
}

/** Creates a guest account in the admin users page, as a super admin does; answers its setup link. */
async function createGuest(admin: Page, name: string): Promise<string> {
  await admin.goto('/admin/users')
  await admin.getByRole('button', { name: 'Create guest', exact: true }).click()
  const dialog = admin.getByRole('dialog', { name: 'Create guest account' })
  await dialog.getByLabel('Name', { exact: true }).fill(name)
  await dialog.getByRole('button', { name: 'Create guest', exact: true }).click()
  const created = admin.getByRole('dialog', { name: 'Guest account created' })
  const link = await created.getByRole('textbox', { name: 'Setup link', exact: true }).inputValue()
  await created.getByRole('button', { name: 'Done', exact: true }).click()
  return link
}

/**
 * A new guest goes from the setup link through the chosen credential to the party's invitation, joins,
 * and plays in sync with the host.
 */
async function guestToSync(
  run: PartyRun,
  browserName: string,
  testInfo: Parameters<Parameters<typeof test>[2]>[1],
  setUp: (guest: Page) => Promise<void>,
): Promise<void> {
  let recorder: SyncRecorder | null = null
  try {
    const anna = await run.open(run.person(0))
    const admin = await run.open({ ...run.manifest.observer, name: 'Admin' })
    const partyId = await startWatchPartyFromMovie(anna.page, run.media!.movie!)
    await startPlayback(anna.page)
    recorder = await SyncRecorder.start(run, partyId)
    await expectPartyPlaying(recorder, [anna])

    const guestName = `Gus ${run.run}`
    const setupLink = await createGuest(admin.page, guestName)
    const guest = (await run.request<{ publicId: string; guest: boolean }>({ op: 'party-adopt', name: guestName })).receipt
    expect(guest.guest).toBe(true)
    await inviteByName(anna.page, guestName)

    const { page } = await run.openSignedOut('Gus')
    await page.goto(setupLink)
    await expect(page.getByRole('heading', { name: 'Set up your account' })).toBeVisible({ timeout: 30_000 })
    await setUp(page)
    await expect(page.getByRole('heading', { name: 'Party invitations', exact: true })).toBeVisible({ timeout: 30_000 })
    await expect(page).not.toHaveURL(/token/)
    await page.getByRole('listitem').filter({ hasText: `Hosted by ${anna.user.name}` }).getByRole('button', { name: 'Join', exact: true }).click()
    await expectStagePlaying(page)
    await expect.poll(() => recorder!.member(guest.publicId)?.leaseExpiresAtMs ?? null, { timeout: 30_000 }).not.toBeNull()
    const joinedAt = recorder.member(guest.publicId)!.joinedAtMs
    await recorder.until(joinedAt + 35_000)
    const join = expectReconvergedAfter(recorder, guest.publicId, joinedAt, joinedAt + 35_000, 'the join')
    const steady = recorder.steady([anna.user.publicId, guest.publicId], joinedAt + 10_000, joinedAt + 35_000)
    expectSteady(steady, 20_000)

    await recordNumbers(testInfo, 'guest-setup-to-sync', { browser: browserName, joinMs: join.ms, steady, detail: { join } })
  } finally {
    await recorder?.stop()
    await run.close(testInfo)
  }
}

test('a new guest goes from the setup link through a passkey to in-sync playback', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.skip(browserName !== 'chromium', 'The virtual authenticator runs through the Chromium DevTools protocol.')
  test.setTimeout(300_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, SETUP)
  await guestToSync(run, browserName, testInfo, async guest => {
    const devtools = await guest.context().newCDPSession(guest)
    await devtools.send('WebAuthn.enable')
    await devtools.send('WebAuthn.addVirtualAuthenticator', {
      options: {
        protocol: 'ctap2',
        transport: 'internal',
        hasResidentKey: true,
        hasUserVerification: true,
        isUserVerified: true,
        automaticPresenceSimulation: true,
      },
    })
    await guest.getByRole('button', { name: 'Set up a passkey', exact: true }).click()
  })
})

test('a new guest goes from the setup link through a password to in-sync playback @firefox', async ({ playwright, browserName, headless, baseURL }, testInfo) => {
  test.setTimeout(300_000)
  const run = await PartyRun.start(playwright[browserName], headless, baseURL, SETUP)
  await guestToSync(run, browserName, testInfo, async guest => {
    await guest.getByRole('button', { name: 'Use a password', exact: true }).click()
    await guest.getByLabel('Email', { exact: true }).fill(`gus-${run.run}@baander.app`)
    await guest.getByLabel('Password', { exact: true }).fill('party-guest-password-1')
    await guest.getByLabel('Confirm password', { exact: true }).fill('party-guest-password-1')
    await guest.getByRole('button', { name: 'Set up with a password', exact: true }).click()
  })
})
