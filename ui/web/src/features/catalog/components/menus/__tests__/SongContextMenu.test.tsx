import type { ReactElement } from 'react'
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

// Mock shortcut display hook
// The party entries have their own tests; here they stay out of the menu.
vi.mock('@/features/party/components/PartyMenuItems', () => ({ PartyMenuItems: () => null }))
vi.mock('@/shared/hooks/use-shortcut-display', () => ({
  useShortcutDisplay: (id: string) => {
    if (id === 'transport.play-pause') return ['Space']
    if (id === 'panel.lyrics') return ['L']
    if (id === 'panel.info') return ['I']
    return null
  },
}))

// Mock react-router-dom
const mockNavigate = vi.fn()
vi.mock('react-router-dom', () => ({
  useNavigate: () => mockNavigate,
}))

// Mock player store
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

// Mock AddToPlaylistDialog
vi.mock('@/features/playlist/components/AddToPlaylistDialog', () => ({
  AddToPlaylistDialog: () => null,
}))

// Mock LyricsDialog to avoid QueryClient dependency
vi.mock('@/features/catalog/components/LyricsDialog', () => ({
  LyricsDialog: () => null,
}))

const { playlistIndex, love, toasts } = vi.hoisted(() => ({
  playlistIndex: { rows: undefined as { publicId: string; name: string; isSmart?: boolean }[] | undefined },
  love: { getSongLoveState: vi.fn(), setSongLove: vi.fn(), deleteSongLove: vi.fn() },
  toasts: { error: vi.fn() },
}))

vi.mock('@/features/playlist/hooks/use-playlist-index', () => ({
  usePlaylistIndex: () => ({ data: playlistIndex.rows === undefined ? undefined : { data: playlistIndex.rows } }),
}))

vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  ...love,
}))

vi.mock('sonner', () => ({ toast: toasts }))

// Mock context panel store
const mockSetSelectedItem = vi.fn()
const mockSetActiveTab = vi.fn()
vi.mock('@/features/layout/stores/context-panel-store', () => ({
  useContextPanelStore: (selector: (s: Record<string, unknown>) => unknown) =>
    selector({
      setSelectedItem: mockSetSelectedItem,
      setActiveTab: mockSetActiveTab,
    }),
}))

import { SongContextMenu } from '../SongContextMenu'

function renderWithClient(ui: ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>)
}

function deferred<T>() {
  let resolve!: (value: T) => void
  const promise = new Promise<T>(settle => {
    resolve = settle
  })
  return { promise, resolve }
}

describe('SongContextMenu', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    playlistIndex.rows = undefined
    love.getSongLoveState.mockResolvedValue({ data: { 'song-1': false } })
  })

  const song = {
    publicId: 'song-1',
    title: 'Test Song',
    available: true,
    artistName: 'Test Artist',
    albumName: 'Test Album',
    duration: 180,
    albumId: 'album-1',
    artistId: 'artist-1',
  }

  function renderMenu() {
    return renderWithClient(
      <SongContextMenu song={song}>
        <div data-testid="trigger">Song Row</div>
      </SongContextMenu>,
    )
  }

  async function openMenu(user: ReturnType<typeof userEvent.setup>) {
    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
  }

  it('disables playback for unavailable media while keeping playlist and info actions', async () => {
    const user = userEvent.setup()
    renderWithClient(<SongContextMenu song={{ ...song, available: false }}><div>Missing song</div></SongContextMenu>)
    await user.pointer({ keys: '[MouseRight]', target: screen.getByText('Missing song') })

    for (const label of ['Play', 'Play Next', 'Play Last', 'Add to Queue']) {
      expect(screen.getByRole('menuitem', { name: new RegExp(`^${label}(?:$|Space)`) })).toHaveAttribute('data-disabled')
    }
    expect(screen.getByRole('menuitem', { name: 'Add to Playlist' })).not.toHaveAttribute('data-disabled')
    expect(screen.getByRole('menuitem', { name: /^Get Info/ })).not.toHaveAttribute('data-disabled')
  })

  it('renders children as the trigger', () => {
    renderMenu()
    expect(screen.getByTestId('trigger')).toHaveTextContent('Song Row')
  })

  it('shows menu items on right-click', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })

    expect(screen.getByText('Play')).toBeInTheDocument()
    expect(screen.getByText('Play Next')).toBeInTheDocument()
    expect(screen.getByText('Play Last')).toBeInTheDocument()
    expect(screen.getByText('Go to Album')).toBeInTheDocument()
    expect(screen.getByText('Go to Artist')).toBeInTheDocument()
    expect(screen.getByText('Add to Queue')).toBeInTheDocument()
    expect(screen.getByText('Add to Favorites')).toBeInTheDocument()
    expect(screen.getByText('Get Info')).toBeInTheDocument()
    expect(screen.getByText('Add to Playlist')).toBeInTheDocument()
  })

  it('offers every playlist the paging hook read, past the first page', async () => {
    playlistIndex.rows = Array.from({ length: 101 }, (_, index) => ({
      publicId: `playlist-${index}`,
      name: `Playlist ${String(index + 1).padStart(3, '0')}`,
    }))
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByRole('menuitem', { name: 'Add to Playlist' }))

    expect(await screen.findByRole('menuitem', { name: 'Playlist 101' })).toBeInTheDocument()
  })

  it('leaves smart playlists out, whose songs follow from their rules', async () => {
    playlistIndex.rows = [
      { publicId: 'mix', name: 'Road trip', isSmart: false },
      { publicId: 'rules', name: 'Loved lately', isSmart: true },
    ]
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByRole('menuitem', { name: 'Add to Playlist' }))

    expect(await screen.findByRole('menuitem', { name: 'Road trip' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'Loved lately' })).not.toBeInTheDocument()
  })

  it('displays keyboard shortcut for Play', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })

    expect(screen.getByText('Space')).toBeInTheDocument()
  })

  it('displays keyboard shortcut for Get Info', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })

    expect(screen.getByText('I')).toBeInTheDocument()
  })

  it('calls playTrack when Play is clicked', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByText('Play'))

    expect(mockPlayTrack).toHaveBeenCalledWith(
      expect.objectContaining({ publicId: 'song-1' }),
      undefined,
    )
  })

  it('calls insertAfterCurrent when Play Next is clicked', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByText('Play Next'))

    expect(mockInsertAfterCurrent).toHaveBeenCalledWith([
      expect.objectContaining({ publicId: 'song-1' }),
    ])
  })

  it('calls addToQueue when Play Last is clicked', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByText('Play Last'))

    expect(mockAddToQueue).toHaveBeenCalledWith(
      expect.objectContaining({ publicId: 'song-1' }),
    )
  })

  it('navigates to info tab when Get Info is clicked', async () => {
    const user = userEvent.setup()
    renderMenu()

    await user.pointer({ keys: '[MouseRight]', target: screen.getByTestId('trigger') })
    await user.click(screen.getByText('Get Info'))

    expect(mockSetSelectedItem).toHaveBeenCalledWith({ type: 'song', publicId: 'song-1' })
    expect(mockSetActiveTab).toHaveBeenCalledWith('info')
  })
  it('reads the song\'s Favorites state once when the menu opens', async () => {
    const user = userEvent.setup()
    renderMenu()

    expect(love.getSongLoveState).not.toHaveBeenCalled()
    await openMenu(user)

    await waitFor(() => {
      expect(screen.getByRole('menuitem', { name: 'Add to Favorites' })).not.toHaveAttribute('data-disabled')
    })
    expect(love.getSongLoveState).toHaveBeenCalledOnce()
    expect(love.getSongLoveState).toHaveBeenCalledWith({ songIds: 'song-1' }, expect.anything())
  })

  it('keeps the Favorites entry disabled until the state has loaded', async () => {
    const state = deferred<{ data: Record<string, boolean> }>()
    love.getSongLoveState.mockReturnValue(state.promise)
    const user = userEvent.setup()
    renderMenu()

    await openMenu(user)

    expect(screen.getByRole('menuitem', { name: 'Add to Favorites' })).toHaveAttribute('data-disabled')
    state.resolve({ data: { 'song-1': false } })
    await waitFor(() => {
      expect(screen.getByRole('menuitem', { name: 'Add to Favorites' })).not.toHaveAttribute('data-disabled')
    })
  })

  it('adds the song to Favorites and offers to remove it the next time the menu opens', async () => {
    love.setSongLove.mockImplementation(async () => {
      love.getSongLoveState.mockResolvedValue({ data: { 'song-1': true } })
    })
    const user = userEvent.setup()
    renderMenu()
    await openMenu(user)
    const add = screen.getByRole('menuitem', { name: 'Add to Favorites' })
    await waitFor(() => expect(add).not.toHaveAttribute('data-disabled'))

    await user.click(add)

    expect(love.setSongLove).toHaveBeenCalledWith('song-1')
    await openMenu(user)
    expect(await screen.findByRole('menuitem', { name: 'Remove from Favorites' })).toBeInTheDocument()
    expect(toasts.error).not.toHaveBeenCalled()
  })

  it('says the write failed and keeps offering to add the song', async () => {
    love.setSongLove.mockRejectedValue(new Error('Request failed with status code 500'))
    const user = userEvent.setup()
    renderMenu()
    await openMenu(user)
    const add = screen.getByRole('menuitem', { name: 'Add to Favorites' })
    await waitFor(() => expect(add).not.toHaveAttribute('data-disabled'))

    await user.click(add)

    await waitFor(() => expect(toasts.error).toHaveBeenCalledWith('Could not update Favorites. Try again.'))
    await openMenu(user)
    await waitFor(() => {
      expect(screen.getByRole('menuitem', { name: 'Add to Favorites' })).not.toHaveAttribute('data-disabled')
    })
  })
})
