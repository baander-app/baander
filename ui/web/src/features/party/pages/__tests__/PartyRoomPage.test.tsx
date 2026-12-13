import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { audioService } from '@/features/player/services/audio-service'
import { getGetPartyRoomIndexQueryKey } from '@/shared/api-client/gen/endpoints'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { usePartyEntryStore } from '../../stores/party-entry-store'
import { usePartyPlaybackStore } from '../../stores/party-playback-store'
import { usePartyStore } from '../../stores/party-store'
import { usePartyViewStore } from '../../stores/party-view-store'
import {
  registerPartyPlaybackController,
  type PartyPlaybackController,
} from '../../services/party-playback-controller'
import { PartyRoomPage } from '../PartyRoomPage'
import {
  PARTY_ID,
  fakeServer,
  preview,
  registerFakeSocket,
  renderRoutes,
  setWindowWidth,
} from './party-entry-harness'
import { OTHER_ROOM_ID, ROOM_ID, room } from './party-entry-server'

vi.mock('../../components/PartyStage', () => ({
  PartyStage: ({ publicId }: { publicId: string }) => <section data-testid="party-stage" data-party={publicId} />,
}))
vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-entry-server')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

const controller = {
  playHere: vi.fn(() => true),
}

let unregisterSocket: () => void
let unregisterController: () => void

function openRoom(roomId = ROOM_ID) {
  return renderRoutes([
    { path: '/party/rooms/:publicId', element: <PartyRoomPage /> },
    { path: '/music', element: <p>Library home</p> },
  ], `/party/rooms/${roomId}`)
}

function location(): string {
  return screen.getByRole('status', { name: 'Location' }).textContent ?? ''
}

/** A room of Cleo's, which the signed-in user reaches by its link only. */
function cleosRoom() {
  fakeServer.otherRooms = [room({ publicId: OTHER_ROOM_ID, name: 'Sunday jams', ownerUserId: 'cleo0000000000000001', ownerName: 'Cleo' })]
}

beforeEach(() => {
  fakeServer.reset()
  setWindowWidth(1440)
  vi.spyOn(audioService, 'resumeContextIfNeeded').mockResolvedValue(undefined)
  unregisterSocket = registerFakeSocket()
  unregisterController = registerPartyPlaybackController(controller as unknown as PartyPlaybackController)
})

afterEach(() => {
  cleanup()
  unregisterSocket()
  unregisterController()
  vi.restoreAllMocks()
  controller.playHere.mockClear()
  usePartyStore.getState().reset()
  usePartyEntryStore.getState().reset()
  usePartyPlaybackStore.getState().reset()
  usePartyViewStore.getState().reset()
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
})

describe('a party room link', () => {
  it('names the room and its owner and waits, then shows the party that started when the window takes focus', async () => {
    cleosRoom()
    openRoom(OTHER_ROOM_ID)

    expect(await screen.findByRole('heading', { level: 1, name: 'Sunday jams' })).toBeInTheDocument()
    expect(screen.getByText("Cleo's room")).toBeInTheDocument()
    expect(screen.getByText('No party is on right now. This page shows the next one as soon as it starts.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Join' })).toBeNull()

    fakeServer.roomParties.set(OTHER_ROOM_ID, preview({ status: 'invited', kind: 'jam', hostDisplayName: 'Cleo' }))
    act(() => {
      fireEvent.focus(window)
    })

    expect(await screen.findByRole('button', { name: 'Join' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { level: 2, name: 'Jam' })).toBeInTheDocument()
    expect(screen.getByText('Hosted by Cleo')).toBeInTheDocument()
    expect(screen.queryByText(/No party is on right now/)).toBeNull()
  })

  it('joins the running party from the tap for a person the room remembers', async () => {
    cleosRoom()
    fakeServer.roomParties.set(OTHER_ROOM_ID, preview({ status: 'invited', kind: 'jam' }))
    openRoom(OTHER_ROOM_ID)

    await userEvent.click(await screen.findByRole('button', { name: 'Join' }))

    expect(audioService.resumeContextIfNeeded).toHaveBeenCalledOnce()
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/join`)).toHaveLength(1)
    await waitFor(() => expect(location()).toBe('/music'))
    expect(usePartyStore.getState().sessionId).toBe(PARTY_ID)
  })

  it('lets anyone else ask to join the running party and shows them waiting for the host', async () => {
    cleosRoom()
    fakeServer.previews.set(PARTY_ID, preview({ status: 'can_ask' }))
    fakeServer.roomParties.set(OTHER_ROOM_ID, preview({ status: 'can_ask' }))
    openRoom(OTHER_ROOM_ID)

    await userEvent.click(await screen.findByRole('button', { name: 'Ask to join' }))

    expect(await screen.findByText('Waiting for Anna…')).toBeInTheDocument()
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/requests/`)).toHaveLength(1)
    expect(screen.getByRole('heading', { level: 1, name: 'Sunday jams' })).toBeInTheDocument()
  })

  it('tells the owner of a waiting room how to start a party in it', async () => {
    fakeServer.rooms = [room()]
    const { client } = openRoom()

    expect(await screen.findByText(/No party is on right now/)).toBeInTheDocument()
    await waitFor(() => expect(client.getQueryState(getGetPartyRoomIndexQueryKey())?.status).toBe('success'))
    expect(screen.getByText(/To start a party here, choose Start a watch party in a room/)).toBeInTheDocument()
  })

  it('shows anyone but the owner no way to start a party in the room', async () => {
    fakeServer.rooms = [room()]
    cleosRoom()
    const { client } = openRoom(OTHER_ROOM_ID)

    expect(await screen.findByText(/No party is on right now/)).toBeInTheDocument()
    await waitFor(() => expect(client.getQueryState(getGetPartyRoomIndexQueryKey())?.status).toBe('success'))
    expect(screen.queryByText(/To start a party here/)).toBeNull()
  })

  it('lists the past parties the user took part in, latest first, and opens a recap', async () => {
    cleosRoom()
    fakeServer.roomRecaps.set(OTHER_ROOM_ID, [
      { publicId: 'partyLastWeek00000001', kind: 'watch_party', startedAt: '2026-12-05T19:00:00+00:00', endedAt: '2026-12-05T21:00:00+00:00', endedByAdministrator: false },
      { publicId: 'partyTwoWeeksAgo00001', kind: 'jam', startedAt: '2026-11-28T19:00:00+00:00', endedAt: '2026-11-28T20:00:00+00:00', endedByAdministrator: true },
    ])
    openRoom(OTHER_ROOM_ID)

    const past = await screen.findByRole('region', { name: 'Past parties' })
    const rows = within(past).getAllByRole('listitem')
    expect(rows.map(row => within(row).getByText(/^(Watch party|Jam)$/).textContent)).toEqual(['Watch party', 'Jam'])
    expect(rows[0]).toHaveTextContent(/Ended .*2026/)

    await userEvent.click(within(rows[1]).getByRole('button', { name: 'See what played' }))

    expect(usePartyViewStore.getState().recap).toEqual({
      sessionId: 'partyTwoWeeksAgo00001',
      endedByAdministrator: true,
    })
  })

  it('shows no past parties section for a room without any', async () => {
    cleosRoom()
    openRoom(OTHER_ROOM_ID)

    expect(await screen.findByText(/No party is on right now/)).toBeInTheDocument()
    await waitFor(() => expect(fakeServer.sent('GET', `/api/party/rooms/${OTHER_ROOM_ID}/recaps`)).toHaveLength(1))
    expect(screen.queryByRole('region', { name: 'Past parties' })).toBeNull()
  })

  it('says a link to a room that does not exist does not work', async () => {
    openRoom('roomNobodyOwns0000001')

    expect(await screen.findByText("This room link does not work. Ask the room's owner to send it again.")).toBeInTheDocument()
    expect(screen.queryByRole('heading', { level: 1 })).toBeNull()
  })
})
