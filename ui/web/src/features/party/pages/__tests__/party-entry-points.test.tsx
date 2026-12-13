import type { ReactElement } from 'react'
import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { audioService } from '@/features/player/services/audio-service'
import { getGetPartyRoomIndexQueryKey, getGetUserSettingsIndexQueryKey, type PartyMediaReference } from '@/shared/api-client/gen/endpoints'
import { PartyInviteButton } from '../../components/PartyInviteButton'
import { usePartyItemActions } from '../../hooks/use-party-item-actions'
import type { PartyPlayback } from '../../services/party-entry'
import {
  registerPartyPlaybackController,
  type PartyPlaybackController,
} from '../../services/party-playback-controller'
import { usePartyEntryStore } from '../../stores/party-entry-store'
import { usePartyPlaybackStore } from '../../stores/party-playback-store'
import { usePartyStore } from '../../stores/party-store'
import { PartyLinkPage } from '../PartyLinkPage'
import {
  OTHER_PARTY_ID,
  PARTY_ID,
  fakeServer,
  preview,
  registerFakeSocket,
  renderRoutes,
  setWindowWidth,
} from './party-entry-harness'
import { OTHER_ROOM_ID, ROOM_ID, room } from './party-entry-server'
import { partyState } from '../../__tests__/party-fixtures'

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
const toasts = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('sonner', () => ({ toast: toasts }))

const VIDEO_ID = 'videoArrival000000001'
const EPISODE_ID = 'episodeQuays000000001'

const controller = {
  playHere: vi.fn(() => true),
}

let unregisterSocket: () => void
let unregisterController: () => void

/** An item's party entries as buttons, the way a video's action menu lists them. */
function ItemActions({ item }: { item: PartyMediaReference }) {
  const actions = usePartyItemActions()(item)
  return (
    <ul aria-label="Item actions">
      {actions.map(action => (
        <li key={action.label}>
          <button type="button" disabled={action.disabled} onClick={action.run}>{action.label}</button>
        </li>
      ))}
    </ul>
  )
}

function renderPage(element: ReactElement) {
  return renderRoutes([
    { path: '/movies', element },
    { path: '/party/:publicId', element: <PartyLinkPage /> },
  ], '/movies')
}

function location(): string {
  return screen.getByRole('status', { name: 'Location' }).textContent ?? ''
}

const moviePlayback: PartyPlayback = {
  current: { type: 'video', id: VIDEO_ID },
  position: 1312,
}

beforeEach(() => {
  fakeServer.reset()
  fakeServer.created = partyState({ kind: 'watch_party' })
  fakeServer.previews.set(PARTY_ID, preview({ status: 'member', kind: 'watch_party' }))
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
  vi.clearAllMocks()
  usePartyStore.getState().reset()
  usePartyEntryStore.getState().reset()
  usePartyPlaybackStore.getState().reset()
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
})

describe('starting a watch party from a video', () => {
  it('starts it from a movie and takes the host to its stage, with the party open beside it', async () => {
    renderPage(<ItemActions item={{ type: 'video', id: VIDEO_ID }} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Start a watch party' }))

    expect(audioService.resumeContextIfNeeded).toHaveBeenCalledOnce()
    expect(await screen.findByTestId('party-stage')).toBeInTheDocument()
    expect(location()).toBe(`/party/${PARTY_ID}`)
    expect(fakeServer.sent('POST', '/api/party/sessions/').map(request => request.body)).toEqual([{
      kind: 'watch_party',
      item: { type: 'video', id: VIDEO_ID },
    }])
    expect(controller.playHere).toHaveBeenCalledOnce()
    expect(useContextPanelStore.getState().showsParty).toBe(true)
  })

  it('starts it from an episode, with the episode\'s file', async () => {
    renderPage(<ItemActions item={{ type: 'episode', id: EPISODE_ID, videoId: VIDEO_ID }} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Start a watch party' }))

    await waitFor(() => expect(location()).toBe(`/party/${PARTY_ID}`))
    expect(fakeServer.sent('POST', '/api/party/sessions/').map(request => request.body)).toEqual([{
      kind: 'watch_party',
      item: { type: 'episode', id: EPISODE_ID, videoId: VIDEO_ID },
    }])
  })

  it('offers no start to a user who may not host, and Add to party only during a watch party', async () => {
    fakeServer.mayHost = false
    usePartyStore.getState().follow(PARTY_ID)
    usePartyStore.getState().applyState(partyState({ kind: 'jam' }))
    const { client, unmount } = renderPage(<ItemActions item={{ type: 'video', id: VIDEO_ID }} />)
    await waitFor(() => expect(client.getQueryState(getGetUserSettingsIndexQueryKey())?.status).toBe('success'))

    expect(within(screen.getByRole('list', { name: 'Item actions' })).queryAllByRole('button')).toEqual([])
    unmount()

    usePartyStore.getState().applyState(partyState({ kind: 'watch_party' }))
    renderPage(<ItemActions item={{ type: 'video', id: VIDEO_ID }} />)
    await userEvent.click(await screen.findByRole('button', { name: 'Add to party' }))

    await waitFor(() => expect(toasts.success).toHaveBeenCalledWith('Added to the party.'))
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/queue`).map(request => request.body)).toEqual([
      expect.objectContaining({ item: { type: 'video', id: VIDEO_ID } }),
    ])
  })

  it('asks before leaving the party the user is in, and starts the new one only once they agree', async () => {
    usePartyStore.getState().follow(OTHER_PARTY_ID)
    renderPage(<ItemActions item={{ type: 'video', id: VIDEO_ID }} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Start a watch party' }))
    const prompt = screen.getByRole('dialog', { name: 'Leave the party to start a new one?' })
    expect(fakeServer.requests.filter(request => request.method === 'POST')).toEqual([])

    await userEvent.click(within(prompt).getByRole('button', { name: 'Leave and start' }))

    await waitFor(() => expect(location()).toBe(`/party/${PARTY_ID}`))
    expect(fakeServer.requests.filter(request => request.method === 'POST').map(request => request.url)).toEqual([
      `/api/party/sessions/${OTHER_PARTY_ID}/leave`,
      '/api/party/sessions/',
    ])
  })
})

describe('starting a party in a room', () => {
  it('starts a watch party in the room the host chooses', async () => {
    fakeServer.rooms = [room(), room({ publicId: OTHER_ROOM_ID, name: 'Sunday jams' })]
    renderPage(<ItemActions item={{ type: 'video', id: VIDEO_ID }} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Start a watch party in a room…' }))
    const prompt = await screen.findByRole('dialog', { name: 'Start a watch party in a room' })
    expect(within(prompt).getAllByRole('listitem').map(row => row.textContent)).toEqual([
      expect.stringContaining('Friday films'),
      expect.stringContaining('Sunday jams'),
    ])
    expect(fakeServer.sent('POST', '/api/party/sessions/')).toEqual([])

    await userEvent.click(within(prompt).getByRole('button', { name: 'Start in Sunday jams' }))

    expect(audioService.resumeContextIfNeeded).toHaveBeenCalledOnce()
    await waitFor(() => expect(location()).toBe(`/party/${PARTY_ID}`))
    expect(fakeServer.sent('POST', '/api/party/sessions/').map(request => request.body)).toEqual([{
      kind: 'watch_party',
      item: { type: 'video', id: VIDEO_ID },
      roomId: OTHER_ROOM_ID,
    }])
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('says a party already runs in the room the host chose', async () => {
    fakeServer.rooms = [room()]
    fakeServer.refusals.set('POST /api/party/sessions/', 'party_room_busy')
    renderPage(<ItemActions item={{ type: 'video', id: VIDEO_ID }} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Start a watch party in a room…' }))
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Start in Friday films' }))

    await waitFor(() => expect(toasts.error).toHaveBeenCalledWith(
      'A party is already running in this room. End it before you start another.',
    ))
    expect(fakeServer.sent('POST', '/api/party/sessions/').map(request => request.body)).toEqual([
      expect.objectContaining({ roomId: ROOM_ID }),
    ])
    expect(location()).toBe('/movies')
    expect(usePartyStore.getState().sessionId).toBeNull()
  })

  it('offers no room to a host without rooms', async () => {
    const { client } = renderPage(<ItemActions item={{ type: 'video', id: VIDEO_ID }} />)

    expect(await screen.findByRole('button', { name: 'Start a watch party' })).toBeInTheDocument()
    await waitFor(() => expect(client.getQueryState(getGetPartyRoomIndexQueryKey())?.status).toBe('success'))
    expect(screen.queryByRole('button', { name: /in a room/ })).toBeNull()
  })
})

describe('Invite people', () => {
  it('turns the movie playing into a watch party at its position, and hands the movie over to the party', async () => {
    const leftOverlay = vi.fn()
    renderPage(<PartyInviteButton kind="watch_party" playback={() => moviePlayback} onEntered={leftOverlay} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Invite people' }))

    expect(await screen.findByTestId('party-stage')).toBeInTheDocument()
    expect(leftOverlay).toHaveBeenCalledOnce()
    expect(fakeServer.sent('POST', '/api/party/sessions/').map(request => request.body)).toEqual([{
      kind: 'watch_party',
      playback: moviePlayback,
    }])
  })

  it('turns the music playing into a jam and opens it beside the page', async () => {
    fakeServer.created = partyState({ kind: 'jam' })
    const playback: PartyPlayback = {
      current: { type: 'song', id: 'songHarbour0000000001' },
      position: 42.5,
      queue: [{ type: 'song', id: 'songTide000000000001' }],
    }
    renderPage(<PartyInviteButton kind="jam" playback={() => playback} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Invite people' }))

    await waitFor(() => expect(controller.playHere).toHaveBeenCalledOnce())
    expect(fakeServer.sent('POST', '/api/party/sessions/').map(request => request.body)).toEqual([{
      kind: 'jam',
      playback,
    }])
    expect(location()).toBe('/movies')
    expect(useContextPanelStore.getState().showsParty).toBe(true)
  })

  it('is not there for a user who may not host', async () => {
    fakeServer.mayHost = false
    const { client } = renderPage(<PartyInviteButton kind="jam" playback={() => moviePlayback} />)

    await waitFor(() => expect(client.getQueryState(getGetUserSettingsIndexQueryKey())?.status).toBe('success'))
    expect(screen.queryByRole('button', { name: 'Invite people' })).toBeNull()
  })

  it('says why the server refused the party', async () => {
    fakeServer.refusals.set('POST /api/party/sessions/', 'party_concurrent_limit')
    const entered = vi.fn()
    renderPage(<PartyInviteButton kind="watch_party" playback={() => moviePlayback} onEntered={entered} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Invite people' }))

    await waitFor(() => expect(toasts.error).toHaveBeenCalledWith('As many parties as this server allows are running. Try again when one ends.'))
    expect(entered).not.toHaveBeenCalled()
    expect(location()).toBe('/movies')
    expect(usePartyStore.getState().sessionId).toBeNull()
  })
})
