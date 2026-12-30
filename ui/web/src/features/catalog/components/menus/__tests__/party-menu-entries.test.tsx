import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { getGetUserSettingsIndexQueryKey } from '@/shared/api-client/gen/endpoints'
import { partyState } from '@/features/party/__tests__/party-fixtures'
import {
  PARTY_ID,
  fakeServer,
  registerFakeSocket,
  renderRoutes,
  setWindowWidth,
} from '@/features/party/pages/__tests__/party-entry-harness'
import {
  registerPartyPlaybackController,
  type PartyPlaybackController,
} from '@/features/party/services/party-playback-controller'
import { usePartyPlaybackStore } from '@/features/party/stores/party-playback-store'
import { usePartyStore } from '@/features/party/stores/party-store'
import { AlbumContextMenu } from '../AlbumContextMenu'
import { SongContextMenu } from '../SongContextMenu'

vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('@/features/party/pages/__tests__/party-entry-server')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
vi.mock('@/features/playlist/components/AddToPlaylistDialog', () => ({ AddToPlaylistDialog: () => null }))
vi.mock('@/features/catalog/components/LyricsDialog', () => ({ LyricsDialog: () => null }))
const toasts = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('sonner', () => ({ toast: toasts }))

const SONG_ID = 'songHarbour0000000001'
const ALBUM_ID = 'albumHavne00000000001'

const controller = {
  playHere: vi.fn(() => true),
}

let unregisterSocket: () => void
let unregisterController: () => void

function song(available = true) {
  return {
    publicId: SONG_ID,
    title: 'Harbour Lights',
    available,
    artistName: 'Havnedrengene',
    albumName: 'Low Tide',
  }
}

function renderMenus(available = true) {
  return renderRoutes([{
    path: '/music',
    element: (
      <>
        <SongContextMenu song={song(available)}><div>Song row</div></SongContextMenu>
        <AlbumContextMenu album={{ publicId: ALBUM_ID, title: 'Low Tide', artistName: 'Havnedrengene' }}>
          <div>Album card</div>
        </AlbumContextMenu>
      </>
    ),
  }], '/music')
}

async function openMenu(trigger: string) {
  await userEvent.pointer({ keys: '[MouseRight]', target: screen.getByText(trigger) })
}

function followParty(kind: 'jam' | 'watch_party') {
  usePartyStore.getState().follow(PARTY_ID)
  usePartyStore.getState().applyState(partyState({ kind }))
}

beforeEach(() => {
  fakeServer.reset()
  setWindowWidth(1440)
  unregisterSocket = registerFakeSocket()
  unregisterController = registerPartyPlaybackController(controller as unknown as PartyPlaybackController)
})

afterEach(() => {
  cleanup()
  unregisterSocket()
  unregisterController()
  vi.clearAllMocks()
  usePartyStore.getState().reset()
  usePartyPlaybackStore.getState().reset()
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
  useAuthStore.setState({ user: null })
})

describe('party entries of the song and album menus', () => {
  it('start a jam from a song for a user who may host, and open the jam beside the page', async () => {
    fakeServer.created = partyState({ kind: 'jam' })
    renderMenus()

    await openMenu('Song row')
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Start a jam' }))

    await waitFor(() => expect(controller.playHere).toHaveBeenCalledOnce())
    expect(fakeServer.sent('POST', '/api/party/sessions/').map(request => request.body)).toEqual([{
      kind: 'jam',
      item: { type: 'song', id: SONG_ID },
    }])
    expect(usePartyStore.getState().sessionId).toBe(PARTY_ID)
    expect(useContextPanelStore.getState().showsParty).toBe(true)
    expect(screen.getByRole('status', { name: 'Location' })).toHaveTextContent('/music')
  })

  it('start a jam from an album', async () => {
    renderMenus()

    await openMenu('Album card')
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Start a jam' }))

    await waitFor(() => expect(fakeServer.sent('POST', '/api/party/sessions/').map(request => request.body)).toEqual([{
      kind: 'jam',
      item: { type: 'album', id: ALBUM_ID },
    }]))
  })

  it('keep a song that cannot play from starting a jam', async () => {
    renderMenus(false)

    await openMenu('Song row')

    expect(await screen.findByRole('menuitem', { name: 'Start a jam' })).toHaveAttribute('data-disabled')
  })

  it('offer no start to a user who may not host', async () => {
    fakeServer.mayHost = false
    const { client } = renderMenus()

    await openMenu('Song row')
    await waitFor(() => expect(client.getQueryState(getGetUserSettingsIndexQueryKey())?.status).toBe('success'))
    expect(screen.getByRole('menuitem', { name: 'Add to Queue' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'Start a jam' })).toBeNull()
    await userEvent.keyboard('{Escape}')

    await openMenu('Album card')
    await screen.findByRole('menuitem', { name: 'Play Last' })
    expect(screen.queryByRole('menuitem', { name: 'Start a jam' })).toBeNull()
  })

  it('offer no start to a guest, whatever the hosting setting reads', async () => {
    useAuthStore.setState({
      user: { email: '', publicId: 'usr_guest0000000000001', name: 'Guest', roles: ['ROLE_USER'], guest: true },
    })
    const { client } = renderMenus()

    await openMenu('Song row')
    await waitFor(() => expect(client.getQueryState(getGetUserSettingsIndexQueryKey())?.status).toBe('success'))
    expect(screen.getByRole('menuitem', { name: 'Add to Queue' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'Start a jam' })).toBeNull()
  })

  it('add a song to the jam the user follows', async () => {
    fakeServer.mayHost = false
    followParty('jam')
    renderMenus()

    await openMenu('Song row')
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Add to party' }))

    await waitFor(() => expect(toasts.success).toHaveBeenCalledWith('Added to the party.'))
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/queue`).map(request => request.body)).toEqual([
      expect.objectContaining({ item: { type: 'song', id: SONG_ID } }),
    ])
  })

  it('offer no Add to party while the user follows a watch party', async () => {
    followParty('watch_party')
    renderMenus()

    await openMenu('Song row')

    expect(await screen.findByRole('menuitem', { name: 'Start a jam' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'Add to party' })).toBeNull()
  })

  it('say why the party refused the song', async () => {
    followParty('jam')
    fakeServer.refusals.set(`POST /api/party/sessions/${PARTY_ID}/queue`, 'party_queue_full')
    renderMenus()

    await openMenu('Song row')
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Add to party' }))

    await waitFor(() => expect(toasts.error).toHaveBeenCalledWith("The party’s queue is full. Ask the host to remove items before you add more."))
  })
})
