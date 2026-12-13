import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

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

// Mock API hooks that require QueryClient
const { playlistIndex } = vi.hoisted(() => ({
  playlistIndex: { rows: undefined as { publicId: string; name: string }[] | undefined },
}))

vi.mock('@/features/playlist/hooks/use-playlist-index', () => ({
  usePlaylistIndex: () => ({ data: playlistIndex.rows === undefined ? undefined : { data: playlistIndex.rows } }),
}))

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  usePostPlaylistAddSong: () => ({ mutateAsync: vi.fn() }),
}))

vi.mock('@tanstack/react-query', async () => {
  const actual = await vi.importActual('@tanstack/react-query')
  return {
    ...actual,
    useQueryClient: () => ({ invalidateQueries: vi.fn() }),
  }
})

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

describe('SongContextMenu', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    playlistIndex.rows = undefined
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
    return render(
      <SongContextMenu song={song}>
        <div data-testid="trigger">Song Row</div>
      </SongContextMenu>,
    )
  }

  it('disables playback for unavailable media while keeping playlist and info actions', async () => {
    const user = userEvent.setup()
    render(<SongContextMenu song={{ ...song, available: false }}><div>Missing song</div></SongContextMenu>)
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
    expect(screen.getByText('Love')).toBeInTheDocument()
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
})
