import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { usePartyStore } from '../../stores/party-store'
import { PartyInvite } from '../PartyInvite'
import {
  BEN_ID,
  CLEO_ID,
  DAN_ID,
  HOST_ID,
  PARTY_ID,
  fakeServer,
  invitation,
  playingParty,
  renderWithClient,
} from './party-panel-harness'

vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-panel-harness')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

const INVITATIONS = `/api/party/sessions/${PARTY_ID}/invitations/`

function renderInvite(isHost = true) {
  return renderWithClient(<PartyInvite party={playingParty()} isHost={isHost} />)
}

async function invited(name: string): Promise<HTMLElement> {
  const list = await screen.findByRole('list', { name: 'Invited' })
  const row = within(list).getByText(name).closest('li')
  if (row === null) {
    throw new Error(`No row for ${name}`)
  }
  return row
}

async function search(name: string): Promise<HTMLElement> {
  await userEvent.type(screen.getByRole('searchbox', { name: 'Find people by name' }), name)
  const list = await screen.findByRole('list', { name: 'Find people by name' })
  const row = within(list).getByText(name).closest('li')
  if (row === null) {
    throw new Error(`Nobody called ${name} was found`)
  }
  return row
}

beforeEach(() => {
  fakeServer.reset()
})

afterEach(() => {
  cleanup()
  usePartyStore.getState().reset()
})

describe('the people a host invited', () => {
  it('lists those who are not in the party, and marks those who declined', async () => {
    fakeServer.invitations = [
      invitation(HOST_ID, 'Anna', { inParty: true }),
      // The list was read before Ben joined; the party already counts him.
      invitation(BEN_ID, 'Ben'),
      invitation(CLEO_ID, 'Cleo'),
      invitation(DAN_ID, 'Dan', { declinedAt: '2026-12-12T19:50:00+00:00' }),
    ]
    renderInvite()

    expect(within(await invited('Cleo')).queryByText('Declined')).toBeNull()
    expect(within(await invited('Dan')).getByText('Declined')).toBeInTheDocument()
    expect(within(screen.getByRole('list', { name: 'Invited' })).getAllByRole('listitem')).toHaveLength(2)
  })

  it('shows no list without anyone to wait for, and reads none for a member who is not the host', async () => {
    fakeServer.invitations = [invitation(HOST_ID, 'Anna', { inParty: true })]
    const { unmount } = renderInvite()
    await waitFor(() => expect(fakeServer.sent('GET', INVITATIONS)).toHaveLength(1))
    expect(screen.queryByText('Invited')).toBeNull()
    unmount()

    renderInvite(false)

    expect(screen.getByRole('textbox', { name: 'Party link' })).toBeInTheDocument()
    expect(fakeServer.sent('GET', INVITATIONS)).toHaveLength(1)
  })

  it('says that the list could not be loaded, and reads it again on request', async () => {
    fakeServer.invitations = [invitation(CLEO_ID, 'Cleo')]
    fakeServer.invitationsFail = true
    renderInvite()
    expect(await screen.findByRole('alert')).toHaveTextContent('The people you invited could not be loaded.')

    fakeServer.invitationsFail = false
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))

    expect(await invited('Cleo')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('withdraws an invitation on the condition that the person has not joined, and then offers Invite again', async () => {
    fakeServer.people = [{ userId: CLEO_ID, displayName: 'Cleo' }]
    fakeServer.invitations = [invitation(CLEO_ID, 'Cleo')]
    renderInvite()
    await invited('Cleo')
    const found = await search('Cleo')
    expect(within(found).getByRole('button', { name: 'Invited' })).toBeDisabled()

    await userEvent.click(screen.getByRole('button', { name: 'Withdraw the invitation of Cleo' }))

    await waitFor(() => expect(screen.queryByRole('list', { name: 'Invited' })).toBeNull())
    expect(fakeServer.sent('DELETE', `${INVITATIONS}${CLEO_ID}?unlessJoined=true`)).toHaveLength(1)

    await userEvent.click(within(found).getByRole('button', { name: 'Invite' }))

    expect(await invited('Cleo')).toBeInTheDocument()
    expect(within(found).getByRole('button', { name: 'Invited' })).toBeDisabled()
  })

  it('says that a person has joined meanwhile instead of taking them out of the party', async () => {
    fakeServer.invitations = [invitation(CLEO_ID, 'Cleo')]
    renderInvite()
    await invited('Cleo')
    fakeServer.refuseNext = 'party_invitee_joined'
    fakeServer.invitations = [invitation(CLEO_ID, 'Cleo', { inParty: true })]

    await userEvent.click(screen.getByRole('button', { name: 'Withdraw the invitation of Cleo' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('They have just joined the party. To take them out, remove them under People.')
    expect(screen.queryByRole('list', { name: 'Invited' })).toBeNull()
  })

  it('keeps the row when a withdrawal fails', async () => {
    fakeServer.invitations = [invitation(CLEO_ID, 'Cleo')]
    renderInvite()
    await invited('Cleo')
    fakeServer.refuseNext = 'unknown'

    await userEvent.click(screen.getByRole('button', { name: 'Withdraw the invitation of Cleo' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The invitation could not be withdrawn. Try again.')
    expect(within(await invited('Cleo')).getByRole('button')).toBeEnabled()
  })
})

describe('the search for people to invite', () => {
  it('invites a person who declined again', async () => {
    fakeServer.people = [{ userId: DAN_ID, displayName: 'Dan' }]
    fakeServer.invitations = [invitation(DAN_ID, 'Dan', { declinedAt: '2026-12-12T19:50:00+00:00' })]
    renderInvite()
    expect(within(await invited('Dan')).getByText('Declined')).toBeInTheDocument()

    await userEvent.click(within(await search('Dan')).getByRole('button', { name: 'Invite' }))

    await waitFor(() => expect(screen.queryByText('Declined')).toBeNull())
    expect(await invited('Dan')).toBeInTheDocument()
    expect(fakeServer.sent('PUT', `${INVITATIONS}${DAN_ID}`)).toHaveLength(1)
  })

  it('says why the party refuses an invitation, and otherwise that it failed', async () => {
    fakeServer.people = [{ userId: CLEO_ID, displayName: 'Cleo' }]
    renderInvite()
    const found = await search('Cleo')
    fakeServer.refuseNext = 'party_invitations_full'

    await userEvent.click(within(found).getByRole('button', { name: 'Invite' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The party holds as many invitations as it can. Withdraw one, then invite again.')

    fakeServer.refuseNext = 'unknown'
    await userEvent.click(within(found).getByRole('button', { name: 'Invite' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Cleo could not be invited. Try again.'))
  })
})
