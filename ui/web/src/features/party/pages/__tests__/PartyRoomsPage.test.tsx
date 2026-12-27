import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { getGetPartyRoomIndexQueryKey, getGetUserSettingsIndexQueryKey } from '@/shared/api-client/gen/endpoints'
import { PartyRoomsPage } from '../PartyRoomsPage'
import { fakeServer, renderRoutes } from './party-entry-harness'
import { OTHER_ROOM_ID, ROOM_ID, room } from './party-entry-server'

vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-entry-server')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

const writeText = vi.fn<(text: string) => Promise<void>>()

function openRooms() {
  return renderRoutes([
    { path: '/party/rooms', element: <PartyRoomsPage /> },
    { path: '/party/rooms/:publicId', element: <p>Room link</p> },
  ], '/party/rooms')
}

async function roomCard(name: string): Promise<HTMLElement> {
  const link = await screen.findByRole('link', { name })
  return link.closest('li') as HTMLElement
}

beforeEach(() => {
  fakeServer.reset()
  writeText.mockReset()
  writeText.mockResolvedValue(undefined)
  Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

describe('my party rooms', () => {
  it('creates a room from its name and lists it with a link to it', async () => {
    const user = userEvent.setup()
    openRooms()

    expect(await screen.findByText('You have no rooms yet.')).toBeInTheDocument()
    await user.type(screen.getByRole('textbox', { name: 'Room name' }), '  Friday films  ')
    await user.click(screen.getByRole('button', { name: 'Create room' }))

    const card = await roomCard('Friday films')
    expect(fakeServer.sent('POST', '/api/party/rooms').map(request => request.body)).toEqual([{ name: 'Friday films' }])
    expect(within(card).getByRole('link', { name: 'Friday films' })).toHaveAttribute('href', `/party/rooms/${fakeServer.rooms[0].publicId}`)
    expect(within(card).getByText('Waiting for a party')).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: 'Room name' })).toHaveValue('')
  })

  it('renames a room', async () => {
    const user = userEvent.setup()
    fakeServer.rooms = [room()]
    openRooms()

    const card = await roomCard('Friday films')
    await user.click(within(card).getByRole('button', { name: 'Rename Friday films' }))
    const field = within(card).getByRole('textbox', { name: 'New name' })
    expect(field).toHaveValue('Friday films')
    await user.clear(field)
    await user.type(field, 'Film club')
    await user.click(within(card).getByRole('button', { name: 'Save' }))

    expect(await screen.findByRole('link', { name: 'Film club' })).toBeInTheDocument()
    expect(fakeServer.sent('PATCH', `/api/party/rooms/${ROOM_ID}`).map(request => request.body)).toEqual([{ name: 'Film club' }])
    expect(screen.queryByRole('textbox', { name: 'New name' })).toBeNull()
  })

  it('deletes a room only after a confirmation that says its recaps go with it', async () => {
    const user = userEvent.setup()
    fakeServer.rooms = [room(), room({ publicId: OTHER_ROOM_ID, name: 'Sunday jams' })]
    openRooms()

    const card = await roomCard('Friday films')
    await user.click(within(card).getByRole('button', { name: 'Delete Friday films' }))
    const dialog = await screen.findByRole('dialog', { name: 'Delete Friday films?' })
    expect(within(dialog).getByText(/the recaps of its past parties are deleted with it/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
    expect(fakeServer.sent('DELETE', `/api/party/rooms/${ROOM_ID}`)).toHaveLength(0)

    await user.click(within(card).getByRole('button', { name: 'Delete Friday films' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete room' }))

    await waitFor(() => expect(screen.queryByRole('link', { name: 'Friday films' })).toBeNull())
    expect(fakeServer.sent('DELETE', `/api/party/rooms/${ROOM_ID}`)).toHaveLength(1)
    expect(screen.getByRole('link', { name: 'Sunday jams' })).toBeInTheDocument()
  })

  it('lists the people a room remembers and forgets one', async () => {
    const user = userEvent.setup()
    fakeServer.rooms = [room()]
    fakeServer.roomMembers.set(ROOM_ID, [
      { userId: 'ben00000000000000001', displayName: 'Ben', rememberedAt: '2026-12-05T19:00:00+00:00' },
      { userId: 'kenji000000000000001', displayName: 'けんじ', rememberedAt: '2026-12-05T19:10:00+00:00' },
    ])
    openRooms()

    const card = await roomCard('Friday films')
    const people = within(card).getByRole('region', { name: 'Remembered people' })
    expect(await within(people).findByText('Ben')).toBeInTheDocument()
    expect(within(people).getByText('けんじ')).toHaveAttribute('lang', 'ja')

    await user.click(within(people).getByRole('button', { name: 'Forget Ben' }))

    await waitFor(() => expect(within(people).queryByText('Ben')).toBeNull())
    expect(fakeServer.sent('DELETE', `/api/party/rooms/${ROOM_ID}/members/ben00000000000000001`)).toHaveLength(1)
    expect(within(people).getByText('けんじ')).toBeInTheDocument()
  })

  it('copies the room link', async () => {
    const user = userEvent.setup()
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    fakeServer.rooms = [room({ runningPartyId: 'partyFriday0000000001' })]
    openRooms()

    const card = await roomCard('Friday films')
    expect(within(card).getByText('A party is on')).toBeInTheDocument()
    await user.click(within(card).getByRole('button', { name: 'Copy the link of Friday films' }))

    expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/party/rooms/${ROOM_ID}`)
    expect(await within(card).findByRole('button', { name: 'Copy the link of Friday films' })).toHaveTextContent('Link copied')
  })

  it('offers no new room to a user who may not host, who still manages the rooms they own', async () => {
    fakeServer.mayHost = false
    const { client } = openRooms()

    expect(await screen.findByText('You may not host parties. Ask an administrator for permission, or join a party someone else hosts.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Create room' })).toBeNull()

    fakeServer.rooms = [room()]
    await client.invalidateQueries({ queryKey: getGetPartyRoomIndexQueryKey() })
    expect(await roomCard('Friday films')).toBeInTheDocument()
    await waitFor(() => expect(client.getQueryState(getGetUserSettingsIndexQueryKey())?.status).toBe('success'))
    expect(screen.queryByRole('textbox', { name: 'Room name' })).toBeNull()
  })

  it('links to the party invitations', async () => {
    openRooms()

    expect(await screen.findByRole('link', { name: 'Party invitations' })).toHaveAttribute('href', '/party/invitations')
  })

  it('does not claim that hosting is forbidden when the permission could not be read', async () => {
    const user = userEvent.setup()
    fakeServer.refusals.set('GET /api/user/settings', 'temporary')
    openRooms()

    expect(await screen.findByRole('alert')).toHaveTextContent('Whether you may host parties could not be checked.')
    expect(screen.queryByText(/You may not host parties/)).toBeNull()

    fakeServer.refusals.clear()
    await user.click(screen.getByRole('button', { name: 'Retry' }))

    expect(await screen.findByRole('textbox', { name: 'Room name' })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('says why a room was not created', async () => {
    const user = userEvent.setup()
    fakeServer.refusals.set('POST /api/party/rooms', 'party_may_not_host')
    openRooms()

    await user.type(await screen.findByRole('textbox', { name: 'Room name' }), 'Friday films')
    await user.click(screen.getByRole('button', { name: 'Create room' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('You may not host parties.')
    expect(screen.getByRole('textbox', { name: 'Room name' })).toHaveValue('Friday films')
  })
})
