import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { usePartyStore } from '../../stores/party-store'
import { usePartyViewStore } from '../../stores/party-view-store'
import { PartyPanel } from '../PartyPanel'
import {
  BEN_ID,
  CLEO_ID,
  DAN_ID,
  HOST_ID,
  PARTY_ID,
  fakeServer,
  member,
  playingParty,
  queueItem,
  renderWithClient,
  signIn,
} from './party-panel-harness'

vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-panel-harness')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
vi.mock('@/features/auth/stores/auth-store', async () => {
  const { create } = await import('zustand')
  return {
    useAuthStore: create<{ user: { publicId: string } | null; principalSessionId: string | null }>()(() => ({
      user: null,
      principalSessionId: null,
    })),
  }
})

const ROW_PX = 48

/** Gives each sortable queue row a place in a column, so the keyboard sensor can find its neighbours. */
function layOutQueueRows() {
  return vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
    const container = this.parentElement
    const sortableRow = container?.parentElement?.getAttribute('role') === 'list'
    const index = sortableRow && container !== null ? [...container.children].indexOf(this) : -1
    const top = index < 0 ? 0 : index * ROW_PX
    const height = index < 0 ? 600 : ROW_PX
    return {
      x: 0,
      y: top,
      top,
      left: 0,
      width: 320,
      height,
      right: 320,
      bottom: top + height,
      toJSON: () => ({}),
    } as DOMRect
  })
}

function follow(party: PartySessionResource, connected = true) {
  act(() => {
    usePartyStore.getState().follow(party.publicId)
    usePartyStore.getState().applyState(party)
    usePartyStore.getState().setConnected(connected)
  })
}

function row(name: string): HTMLElement {
  const rowOf = (element: HTMLElement) => element.closest<HTMLElement>('li, [role="listitem"]')
  const label = screen.getAllByText(name).find(element => rowOf(element) !== null)
  if (label === undefined) {
    throw new Error(`No row for ${name}`)
  }
  return rowOf(label) as HTMLElement
}

beforeEach(() => {
  fakeServer.reset()
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
  usePartyStore.getState().reset()
  usePartyViewStore.getState().reset()
  useAuthStore.setState({ user: null })
})

describe('party panel', () => {
  it('shows the host every host control and a member none of them', async () => {
    fakeServer.joinRequests = [{
      userId: CLEO_ID,
      displayName: 'Cleo',
      requestedAt: '2026-12-12T19:58:00+00:00',
      expiresAt: '2026-12-12T20:13:00+00:00',
    }]
    signIn(BEN_ID)
    follow(playingParty())
    const { unmount } = renderWithClient(<PartyPanel />)

    expect(await screen.findByText('Watch party')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Leave party' })).toBeInTheDocument()
    for (const name of [
      'Admit',
      'Decline',
      'Move Sicario',
      'Remove Sicario from the queue',
      'Skip',
      'End party',
      'Actions for Anna',
    ]) {
      expect(screen.queryByRole('button', { name }), name).not.toBeInTheDocument()
    }
    expect(screen.queryByRole('switch')).not.toBeInTheDocument()
    expect(screen.queryByRole('searchbox', { name: 'Find people by name' })).not.toBeInTheDocument()
    expect(fakeServer.sent('GET', `/api/party/sessions/${PARTY_ID}/requests/`)).toEqual([])
    unmount()

    signIn(HOST_ID)
    renderWithClient(<PartyPanel />)
    expect(await screen.findByRole('button', { name: 'Admit' })).toBeInTheDocument()
    for (const name of ['Decline', 'Move Sicario', 'Remove Sicario from the queue', 'Skip', 'End party', 'Actions for Ben']) {
      expect(screen.getByRole('button', { name }), name).toBeInTheDocument()
    }
    expect(screen.getByRole('switch', { name: 'Everyone controls playback' })).toBeInTheDocument()
    expect(screen.getByRole('switch', { name: 'Wait for everyone' })).toBeInTheDocument()
    expect(screen.getByRole('searchbox', { name: 'Find people by name' })).toBeInTheDocument()
  })

  it('hands the shared controls to a member, with a note that their pause steers the party', async () => {
    signIn(BEN_ID)
    follow(playingParty({ controlShared: true }))
    renderWithClient(<PartyPanel />)

    await userEvent.click(await screen.findByRole('button', { name: 'Skip' }))

    expect(screen.getByText('Everyone controls playback, so your pause, seek or skip steers the party for everyone.')).toBeInTheDocument()
    expect(screen.queryByRole('switch')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Remove Sicario from the queue' })).not.toBeInTheDocument()
    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/commands`)).toEqual([
      expect.objectContaining({ body: expect.objectContaining({ action: 'skip' }) }),
    ]))
  })

  it('labels each of the six member states', async () => {
    signIn(HOST_ID)
    follow(playingParty({
      members: [
        member(HOST_ID, 'Anna'),
        member(BEN_ID, 'Ben', { syncHealth: 'catching_up' }),
        member(CLEO_ID, 'Cleo', { syncHealth: 'buffering' }),
        member(DAN_ID, 'Dan', { state: 'stepped_out' }),
        member('memberEve000000000005', 'Eve', { state: 'away', syncHealth: 'buffering' }),
        member('memberFin000000000006', 'Fin', { syncHealth: 'no_stream' }),
      ],
    }))
    renderWithClient(<PartyPanel />)

    const expected = {
      Anna: 'In sync',
      Ben: 'Catching up',
      Cleo: 'Buffering',
      Dan: 'Stepped out',
      Eve: 'Away',
      Fin: 'No stream',
    }
    for (const [name, label] of Object.entries(expected)) {
      expect(within(row(name)).getByText(label), name).toBeInTheDocument()
    }
  })

  it('lists a join request for the host until the host admits or declines it', async () => {
    fakeServer.joinRequests = [
      { userId: CLEO_ID, displayName: 'Cleo', requestedAt: '2026-12-12T19:58:00+00:00', expiresAt: '2026-12-12T20:13:00+00:00' },
      { userId: DAN_ID, displayName: 'Dan', requestedAt: '2026-12-12T19:59:00+00:00', expiresAt: '2026-12-12T20:14:00+00:00' },
    ]
    signIn(HOST_ID)
    follow(playingParty())
    renderWithClient(<PartyPanel />)
    const requests = await screen.findByRole('region', { name: 'Asking to join' })

    await userEvent.click(within(row('Cleo')).getByRole('button', { name: 'Admit' }))
    await waitFor(() => expect(within(requests).queryByText('Cleo')).not.toBeInTheDocument())
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/requests/${CLEO_ID}/admit`)).toHaveLength(1)

    await userEvent.click(within(row('Dan')).getByRole('button', { name: 'Decline' }))
    await waitFor(() => expect(screen.queryByRole('region', { name: 'Asking to join' })).not.toBeInTheDocument())
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/requests/${DAN_ID}/decline`)).toHaveLength(1)
  })

  it('asks before handing over the host role, removing a member or ending the party', async () => {
    const user = userEvent.setup()
    signIn(HOST_ID)
    follow(playingParty())
    renderWithClient(<PartyPanel />)

    await user.click(await screen.findByRole('button', { name: 'Actions for Ben' }))
    await user.click(screen.getByRole('menuitem', { name: 'Make host' }))
    const handOver = screen.getByRole('dialog', { name: 'Make Ben the host?' })
    expect(fakeServer.requests.filter(request => request.method !== 'GET')).toEqual([])
    await user.click(within(handOver).getByRole('button', { name: 'Make host' }))
    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/members/transfer-host`)).toEqual([
      expect.objectContaining({ body: { newHostUserId: BEN_ID } }),
    ]))

    await user.click(screen.getByRole('button', { name: 'Actions for Ben' }))
    await user.click(screen.getByRole('menuitem', { name: 'Remove from party' }))
    const remove = screen.getByRole('dialog', { name: 'Remove Ben from the party?' })
    await user.click(within(remove).getByRole('button', { name: 'Cancel' }))
    expect(fakeServer.sent('DELETE', `/api/party/sessions/${PARTY_ID}/members/${BEN_ID}`)).toEqual([])
    await user.click(screen.getByRole('button', { name: 'Actions for Ben' }))
    await user.click(screen.getByRole('menuitem', { name: 'Remove from party' }))
    await user.click(within(screen.getByRole('dialog', { name: 'Remove Ben from the party?' })).getByRole('button', { name: 'Remove' }))
    await waitFor(() => expect(fakeServer.sent('DELETE', `/api/party/sessions/${PARTY_ID}/members/${BEN_ID}`)).toHaveLength(1))

    await user.click(screen.getByRole('button', { name: 'End party' }))
    const end = screen.getByRole('dialog', { name: 'End the party?' })
    expect(fakeServer.sent('DELETE', `/api/party/sessions/${PARTY_ID}`)).toEqual([])
    await user.click(within(end).getByRole('button', { name: 'End party' }))
    await waitFor(() => expect(fakeServer.sent('DELETE', `/api/party/sessions/${PARTY_ID}`)).toHaveLength(1))
  })

  it('says why a member may not take the host role', async () => {
    const user = userEvent.setup()
    signIn(HOST_ID)
    follow(playingParty())
    renderWithClient(<PartyPanel />)
    fakeServer.refuseNext = 'party_may_not_host'

    await user.click(await screen.findByRole('button', { name: 'Actions for Ben' }))
    await user.click(screen.getByRole('menuitem', { name: 'Make host' }))
    await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Make host' }))

    expect(await within(row('Ben')).findByRole('alert')).toHaveTextContent('Ben may not host parties. Choose another member.')
  })

  it('does not offer the host role to an away member', async () => {
    const user = userEvent.setup()
    signIn(HOST_ID)
    follow(playingParty({
      members: [
        member(HOST_ID, 'Anna'),
        member(BEN_ID, 'Ben', { state: 'away' }),
      ],
    }))
    renderWithClient(<PartyPanel />)

    await user.click(await screen.findByRole('button', { name: 'Actions for Ben' }))

    expect(screen.getByRole('menuitem', { name: 'Make host' })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByRole('menuitem', { name: 'Remove from party' })).not.toHaveAttribute('aria-disabled')
  })

  it('leaves at once, without asking, and stops showing the party', async () => {
    signIn(BEN_ID)
    follow(playingParty())
    renderWithClient(<PartyPanel />)

    await userEvent.click(await screen.findByRole('button', { name: 'Leave party' }))

    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/leave`)).toHaveLength(1))
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(await screen.findByText('You are not in a party.')).toBeInTheDocument()
    expect(usePartyStore.getState().sessionId).toBeNull()
  })

  it('returns a stepped-out member to the party from their own row', async () => {
    signIn(BEN_ID)
    follow(playingParty({
      members: [
        member(HOST_ID, 'Anna'),
        member(BEN_ID, 'Ben', { state: 'stepped_out' }),
      ],
    }))
    renderWithClient(<PartyPanel />)

    expect(within(row('Ben')).getByText('Stepped out')).toBeInTheDocument()
    await userEvent.click(within(row('Ben')).getByRole('button', { name: 'Back to the party' }))

    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/return`)).toHaveLength(1))
  })

  it('lets a keyboard-only host reorder and remove a queued item', async () => {
    const rects = layOutQueueRows()
    const user = userEvent.setup()
    signIn(HOST_ID)
    follow(playingParty())
    renderWithClient(<PartyPanel />)

    const handle = await screen.findByRole('button', { name: 'Move Sicario' })
    handle.focus()
    expect(handle).toHaveFocus()
    // The keyboard sensor listens for the next keys on the document once it has picked the item up.
    fireEvent.keyDown(handle, { key: ' ', code: 'Space' })
    await act(() => new Promise(resolve => setTimeout(resolve, 20)))
    fireEvent.keyDown(handle, { key: 'ArrowDown', code: 'ArrowDown' })
    await act(() => new Promise(resolve => setTimeout(resolve, 20)))
    fireEvent.keyDown(handle, { key: ' ', code: 'Space' })

    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/queue/itemSicario0000000002/move`)).toEqual([
      expect.objectContaining({ body: expect.objectContaining({ index: 1 }) }),
    ]))
    const upNext = screen.getByRole('list', { name: 'Up next' })
    expect(within(upNext).getAllByRole('listitem').map(item => item.textContent)).toEqual([
      expect.stringContaining('Dune'),
      expect.stringContaining('Sicario'),
    ])
    rects.mockRestore()

    screen.getByRole('button', { name: 'Remove Dune from the queue' }).focus()
    await user.keyboard('{Enter}')
    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/queue/itemDune000000000003/remove`)).toHaveLength(1))
  })

  it('names the room the party runs in, linking to the room, and follows its renaming and deletion', async () => {
    signIn(BEN_ID)
    follow(playingParty({ roomId: 'roomFridayFilms000001', roomName: 'Friday films' }))
    renderWithClient(<PartyPanel />)

    await userEvent.click(await screen.findByRole('link', { name: 'Friday films' }))
    expect(screen.getByRole('status', { name: 'Location' })).toHaveTextContent('/party/rooms/roomFridayFilms000001')

    act(() => {
      usePartyStore.getState().applyState(playingParty({ revision: 2, roomId: 'roomFridayFilms000001', roomName: 'Film club' }))
    })
    expect(screen.getByRole('link', { name: 'Film club' })).toBeInTheDocument()

    act(() => {
      usePartyStore.getState().applyState(playingParty({ revision: 3, roomId: null, roomName: null }))
    })
    expect(screen.queryByRole('link', { name: 'Film club' })).toBeNull()
    expect(screen.queryByText('Room')).toBeNull()
  })

  it('keeps the last party state on screen with a note while the socket reconnects', async () => {
    signIn(BEN_ID)
    follow(playingParty())
    renderWithClient(<PartyPanel />)
    expect(await screen.findByText('Sicario')).toBeInTheDocument()
    expect(screen.queryByText(/Reconnecting/)).not.toBeInTheDocument()

    act(() => {
      usePartyStore.getState().setConnected(false)
    })

    expect(screen.getByText('Reconnecting… This is the party as it was when the connection dropped.')).toHaveAttribute('role', 'status')
    expect(screen.getByText('Sicario')).toBeInTheDocument()
    expect(within(row('Ben')).getByText('In sync')).toBeInTheDocument()
  })

  it('offers Add to party for an empty queue, which opens the library for the party kind', async () => {
    signIn(BEN_ID)
    follow(playingParty({
      kind: 'jam',
      queue: [queueItem('itemArrival0000000001', 'Arrival', { mediaKind: 'song' })],
    }))
    renderWithClient(<PartyPanel />)

    expect(await screen.findByText('Nothing is queued.')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Add to party' }))

    expect(screen.getByRole('status', { name: 'Location' })).toHaveTextContent('/music/albums')
  })

  it('counts down to the next item, which the host can cancel and a member only watches', async () => {
    const counting = playingParty({
      stateDeadlineKind: 'countdown',
      stateDeadlineAt: new Date(Date.now() + 10_000).toISOString(),
    })
    signIn(BEN_ID)
    follow(counting)
    const { unmount } = renderWithClient(<PartyPanel />)

    const countdown = await screen.findByRole('group', { name: 'Next item' })
    expect(countdown).toHaveTextContent('Sicario')
    expect(countdown).toHaveTextContent('Starts in 10 seconds')
    expect(within(countdown).queryByRole('button', { name: 'Cancel' })).not.toBeInTheDocument()
    unmount()

    signIn(HOST_ID)
    renderWithClient(<PartyPanel />)
    await userEvent.click(within(await screen.findByRole('group', { name: 'Next item' })).getByRole('button', { name: 'Cancel' }))

    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/commands`)).toEqual([
      expect.objectContaining({ body: expect.objectContaining({ action: 'cancel_countdown' }) }),
    ]))
  })

  it('shows who added each queued item, and the ready check until everyone has loaded', async () => {
    signIn(HOST_ID)
    follow(playingParty({
      playbackState: 'stopped',
      members: [
        member(HOST_ID, 'Anna'),
        member(BEN_ID, 'Ben', { loaded: false, syncHealth: null }),
      ],
    }))
    renderWithClient(<PartyPanel />)

    expect(await screen.findByText('1 of 2 ready')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Start' })).toBeDisabled()
    expect(within(row('Ben')).getByText('Loading…')).toBeInTheDocument()
    expect(within(row('Sicario')).getByText('Added by Ben')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Start anyway' }))
    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/commands`)).toEqual([
      expect.objectContaining({ body: expect.objectContaining({ action: 'start' }) }),
    ]))
  })
})
