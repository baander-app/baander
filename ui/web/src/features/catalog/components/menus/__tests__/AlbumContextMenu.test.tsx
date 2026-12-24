import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import MockAdapter from 'axios-mock-adapter'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'

// The party entries have their own tests; here they stay out of the menu.
vi.mock('@/features/party/components/PartyMenuItems', () => ({ PartyMenuItems: () => null }))
vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: { getState: () => ({ accessToken: null, refreshToken: null }) },
}))
vi.mock('@/features/auth/hooks/use-admin-check', () => ({
  useAdminCheck: () => ({ isAdmin: false }),
}))
vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: () => null,
  getDpopNonce: () => null,
  setDpopNonce: vi.fn(),
}))
vi.mock('@/shared/crypto/dpop-proof', () => ({ createDpopProof: vi.fn() }))
const toasts = vi.hoisted(() => ({ error: vi.fn() }))
vi.mock('sonner', () => ({ toast: toasts }))

// Mock shortcut display hook
vi.mock('@/shared/hooks/use-shortcut-display', () => ({
  useShortcutDisplay: (id: string) => {
    if (id === 'panel.info') return ['I']
    return null
  },
}))

const mockNavigate = vi.fn()
vi.mock('react-router-dom', () => ({
  useNavigate: () => mockNavigate,
}))

const mockPlayTrack = vi.fn()
const mockInsertAfterCurrent = vi.fn()
const mockAddToQueue = vi.fn()

vi.mock('@/features/player/stores/player-store', () => ({
  usePlayerStore: (selector: (s: Record<string, unknown>) => unknown) =>
    selector({
      playTrack: mockPlayTrack,
      insertAfterCurrent: mockInsertAfterCurrent,
      addToQueue: mockAddToQueue,
    }),
}))

vi.mock('@/features/playlist/components/AddToPlaylistDialog', () => ({
  AddToPlaylistDialog: ({ open, songIds }: { open: boolean; songIds: readonly string[] }) =>
    open ? <div role="dialog">{songIds.join(' ')}</div> : null,
}))

const mockSetSelectedItem = vi.fn()
const mockSetActiveTab = vi.fn()
vi.mock('@/features/layout/stores/context-panel-store', () => ({
  useContextPanelStore: (selector: (s: Record<string, unknown>) => unknown) =>
    selector({
      setSelectedItem: mockSetSelectedItem,
      setActiveTab: mockSetActiveTab,
    }),
}))

import { AlbumContextMenu } from '../AlbumContextMenu'

describe('AlbumContextMenu', () => {
  let api: MockAdapter

  const loveState = '/api/user/albums/loved/state?albumIds=album-1'
  const love = '/api/user/albums/loved/album-1'

  beforeEach(() => {
    vi.clearAllMocks()
    api = new MockAdapter(AXIOS_INSTANCE, { onNoMatch: 'throwException' })
    api.onGet(loveState).reply(200, { data: { 'album-1': false } })
  })

  afterEach(() => api.restore())

  const album = {
    publicId: 'album-1',
    title: 'Test Album',
    artistName: 'Test Artist',
    artistPublicId: 'artist-1',
  }

  function renderMenu(tracks?: { publicId: string; title: string; available: boolean }[]) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    return render(
      <QueryClientProvider client={client}>
        <AlbumContextMenu album={album} tracks={tracks}>
          <div data-testid="trigger">Album Card</div>
        </AlbumContextMenu>
      </QueryClientProvider>,
    )
  }

  function albumReads() {
    return api.history.get.filter((request) => request.url === '/api/albums/album-1')
  }

  it('renders children as the trigger', () => {
    renderMenu()
    expect(screen.getByTestId('trigger')).toHaveTextContent('Album Card')
  })

  it('shows menu items on right-click', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })

    expect(screen.getByText('Play All')).toBeInTheDocument()
    expect(screen.getByText('Shuffle All')).toBeInTheDocument()
    expect(screen.getByText('Play Next')).toBeInTheDocument()
    expect(screen.getByText('Play Last')).toBeInTheDocument()
    expect(screen.getByText('Go to Artist')).toBeInTheDocument()
    expect(screen.getByText('Add to Playlist')).toBeInTheDocument()
    expect(screen.getByText('Add to Favorites')).toBeInTheDocument()
    expect(screen.getByText('Get Info')).toBeInTheDocument()
  })

  it('displays keyboard shortcut for Get Info', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })

    expect(screen.getByText('I')).toBeInTheDocument()
  })

  it('calls playTrack when Play All is clicked', async () => {
    const user = userEvent.setup()
    const tracks = [
      { publicId: 'song-1', available: true, title: 'Track 1' },
      { publicId: 'song-2', available: true, title: 'Track 2' },
    ]
    renderMenu(tracks)

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByText('Play All'))

    expect(mockPlayTrack).toHaveBeenCalledWith(
      expect.objectContaining({ publicId: 'song-1' }),
      tracks,
    )
  })

  it('calls insertAfterCurrent when Play Next is clicked', async () => {
    const user = userEvent.setup()
    const tracks = [{ publicId: 'song-1', available: true, title: 'Track 1' }]
    renderMenu(tracks)

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByText('Play Next'))

    expect(mockInsertAfterCurrent).toHaveBeenCalledWith(tracks)
  })

  it.each(['Play All', 'Shuffle All', 'Play Next', 'Play Last'])(
    'fetches songs through the generated client for %s',
    async (action) => {
      const songs = [
        { publicId: 'song-1', available: true, title: 'Track 1', artistName: 'Artist 1', length: 180 },
        { publicId: 'song-2', available: true, title: 'Track 2', artistName: null, length: null },
      ]
      const expectedTracks = songs.map((song) => ({
        publicId: song.publicId,
        available: song.available,
        title: song.title,
        artistName: song.artistName ?? undefined,
        duration: song.length ?? undefined,
        albumName: album.title,
        albumLanguage: 'jpn',
        albumPublicId: album.publicId,
      }))
      api.onGet('/api/albums/album-1').reply(200, { data: { ...album, language: 'jpn', songs } })
      const user = userEvent.setup()
      renderMenu()

      await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
      await user.click(screen.getByText(action))

      await waitFor(() => {
        if (action === 'Play Next') {
          expect(mockInsertAfterCurrent).toHaveBeenCalledWith(expectedTracks)
        } else if (action === 'Play Last') {
          expect(mockAddToQueue.mock.calls).toEqual(expectedTracks.map((track) => [track]))
        } else if (action === 'Shuffle All') {
          expect(mockPlayTrack).toHaveBeenCalledOnce()
          const [first, queue] = mockPlayTrack.mock.calls[0]
          expect(queue).toHaveLength(expectedTracks.length)
          expect(queue).toEqual(expect.arrayContaining(expectedTracks))
          expect(first).toEqual(queue[0])
        } else {
          expect(mockPlayTrack).toHaveBeenCalledWith(expectedTracks[0], expectedTracks)
        }
      })
      expect(albumReads()).toHaveLength(1)
    },
  )

  it.each([
    { status: 200, body: { data: { songs: [] } } },
    { status: 404, body: { error: 'Album not found' } },
  ])('does not enqueue tracks when the album request returns $status without songs', async ({ status, body }) => {
    api.onGet('/api/albums/album-1').reply(status, body)
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByText('Play Next'))

    expect(albumReads()).toHaveLength(1)
    expect(mockPlayTrack).not.toHaveBeenCalled()
    expect(mockInsertAfterCurrent).not.toHaveBeenCalled()
    expect(mockAddToQueue).not.toHaveBeenCalled()
  })

  it('navigates to artist when Go to Artist is clicked', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByText('Go to Artist'))

    expect(mockNavigate).toHaveBeenCalledWith('/artists/artist-1')
  })
  it('offers all songs of the album to a playlist, in track order', async () => {
    api.onGet('/api/albums/album-1').reply(200, {
      data: {
        songs: ['first', 'second', 'third'].map((publicId) => ({ publicId, title: publicId, available: true })),
      },
    })
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByRole('menuitem', { name: 'Add to Playlist' }))
    // Moving the pointer closes the submenu here, where nothing has a layout.
    fireEvent.click(await screen.findByRole('menuitem', { name: 'Choose Playlist…' }))

    expect(await screen.findByRole('dialog')).toHaveTextContent('first second third')
  })

  it('reads the album\'s Favorites state when the menu opens and adds it to Favorites', async () => {
    api.onPut(love).reply(200, { data: { albumPublicId: 'album-1', favorited: true } })
    const user = userEvent.setup()
    renderMenu()

    expect(api.history.get).toHaveLength(0)
    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    const add = screen.getByRole('menuitem', { name: 'Add to Favorites' })
    await waitFor(() => expect(add).not.toHaveAttribute('data-disabled'))
    expect(api.history.get.map((request) => request.url)).toEqual([loveState])

    api.onGet(loveState).reply(200, { data: { 'album-1': true } })
    await user.click(add)

    await waitFor(() => expect(api.history.put.map((request) => request.url)).toEqual([love]))
    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    expect(await screen.findByRole('menuitem', { name: 'Remove from Favorites' })).toBeInTheDocument()
  })

  it('removes a favorite album and says so when the write fails', async () => {
    api.onGet(loveState).reply(200, { data: { 'album-1': true } })
    api.onDelete(love).reply(500)
    const user = userEvent.setup()
    renderMenu()
    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    const remove = await screen.findByRole('menuitem', { name: 'Remove from Favorites' })
    await waitFor(() => expect(remove).not.toHaveAttribute('data-disabled'))

    await user.click(remove)

    await waitFor(() => expect(toasts.error).toHaveBeenCalledWith('Could not update Favorites. Try again.'))
    expect(api.history.delete.map((request) => request.url)).toEqual([love])
  })
})
