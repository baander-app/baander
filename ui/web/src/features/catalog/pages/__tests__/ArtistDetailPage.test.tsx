import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ThemeProvider as SCTypedThemeProvider } from 'styled-components'
import { resolveTheme } from '@/shared/theme/resolve-theme'

const testTheme = resolveTheme('dark', 'violet')

// --- Mocks ---

vi.mock('@/features/catalog/components/WorkPeople', () => ({
  ArtistPersonLink: () => null,
}))

const mockNavigate = vi.fn()
const mockSetSelectedItem = vi.fn()
const mockPlayTrack = vi.fn()
const mockGetSongIndex = vi.fn()

const mockArtistData = {
  name: 'Radiohead',
  publicId: 'artist-1',
  type: 'group',
  country: 'UK',
}

const makeAlbumsData = (count: number) => ({
  data: Array.from({ length: count }, (_, i) => ({
    publicId: `album-${i}`,
    title: `Album ${i}`,
    artists: [{ name: 'Radiohead', role: null }],
    coverImage: { url: `/cover/${i}.jpg`, blurhash: null },
  })),
  meta: {
    current_page: 1,
    last_page: 1,
    per_page: 24,
    total: count,
  },
})

type MockConfig = {
  artistData?: unknown
  albumsData?: unknown
  artistLoading?: boolean
  albumsLoading?: boolean
  isError?: boolean
}

let mockConfig: MockConfig = {}

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  useGetArtistShow: () => ({
    data: mockConfig.artistData ?? mockArtistData,
    isLoading: mockConfig.artistLoading ?? false,
    isError: mockConfig.isError ?? false,
    error: null,
  }),
  useGetAlbumIndex: () => ({
    data: mockConfig.albumsData ?? makeAlbumsData(3),
    isLoading: mockConfig.albumsLoading ?? false,
    isError: false,
    error: null,
  }),
  getSongIndex: (...args: unknown[]) => mockGetSongIndex(...args),
}))

vi.mock('@/features/catalog/components/FavoriteToggle', () => ({
  FavoriteToggle: ({ kind, publicId }: { kind: string; publicId: string }) => <span>Favorite {kind} {publicId}</span>,
}))

vi.mock('react-router-dom', () => ({
  useParams: () => ({ publicId: 'artist-1' }),
  useLocation: () => ({ pathname: '/music/artists/artist-1' }),
  useNavigate: () => mockNavigate,
}))

vi.mock('@/features/layout/stores/context-panel-store', () => ({
  useContextPanelStore: (selector: (s: Record<string, unknown>) => unknown) =>
    selector({
      setSelectedItem: mockSetSelectedItem,
    }),
}))

vi.mock('@/features/catalog/hooks/use-artist-detail', () => {
  return {
    useArtistDetail: () => {
      const artist = mockConfig.artistLoading ? undefined : mockConfig.artistData ?? mockArtistData
      const albumsRaw = (mockConfig.albumsData ?? makeAlbumsData(3))
      const albums = mockConfig.albumsLoading
        ? undefined
        : (albumsRaw as Record<string, unknown>).data as Array<Record<string, unknown>>
      // Shape as AlbumSummary objects
      const albumSummaries = albums?.map((a) => ({
        publicId: a.publicId as string,
        title: a.title as string,
        type: 'album',
        year: null,
        label: null,
        barcode: null,
        country: null,
        createdAt: '',
        coverImage: (a.coverImage as Record<string, unknown>) ?? null,
        artists: (a.artists as Array<Record<string, unknown>>) ?? [],
      }))
      const total = (albumsRaw as { meta: { total: number } }).meta.total
      return {
        artist,
        albums: albumSummaries,
        albumCount: total ?? 0,
        isPending: mockConfig.artistLoading || mockConfig.albumsLoading || false,
        error: mockConfig.isError ? new Error('fail') : null,
        loadMore: vi.fn(),
        hasNextPage: false,
      }
    },
  }
})

vi.mock('@/shared/hooks/use-image-blob', () => ({
  useImageBlob: () => ({ src: '/blob/cover.jpg', isLoading: false }),
}))

vi.mock('@/shared/utils/blurhash', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/shared/utils/blurhash')>(),
  extractDominantColor: () => '#4a7c59',
}))

vi.mock('@/features/catalog/stores/selection-store', () => ({
  useSelectionStore: (selector: (s: Record<string, unknown>) => unknown) =>
    selector({
      selectedId: null,
      selectedType: null,
      select: vi.fn(),
      clear: vi.fn(),
    }),
}))

vi.mock('@/features/player/stores/player-store', () => ({
  usePlayerStore: (selector: (s: Record<string, unknown>) => unknown) =>
    selector({
      playTrack: mockPlayTrack,
      insertAfterCurrent: vi.fn(),
      addToQueue: vi.fn(),
    }),
}))

vi.mock('@/features/playlist/components/AddToPlaylistDialog', () => ({
  AddToPlaylistDialog: () => null,
}))

import { ArtistDetailPage } from '../ArtistDetailPage'

describe('ArtistDetailPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockConfig = {}
  })

  it('renders artist name and album count in header', () => {
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(screen.getByRole('heading', { name: 'Radiohead' })).toBeInTheDocument()
    expect(screen.getByText('3 albums')).toBeInTheDocument()
  })

  it('gives the artist name its own lang from its script rather than inheriting one', () => {
    mockConfig.artistData = { ...mockArtistData, name: '宇多田ヒカル' }
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    const heading = screen.getByRole('heading', { level: 1, name: '宇多田ヒカル' })
    expect(heading).toHaveAttribute('lang', 'ja')
    expect(heading).toHaveAttribute('data-script')
  })

  it('marks a Latin artist name with the interface language', () => {
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(screen.getByRole('heading', { level: 1, name: 'Radiohead' })).toHaveAttribute('lang', 'en')
  })

  it('renders album grid cards', () => {
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(screen.getByText('Album 0')).toBeInTheDocument()
    expect(screen.getByText('Album 1')).toBeInTheDocument()
    expect(screen.getByText('Album 2')).toBeInTheDocument()
  })

  it('shows loading skeletons while loading', () => {
    mockConfig.artistLoading = true
    mockConfig.albumsLoading = true
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    const skeletons = screen.getAllByRole('generic').filter(
      (el) => el.getAttribute('data-slot') === 'skeleton',
    )
    expect(skeletons.length).toBeGreaterThan(0)
  })

  it('shows error state when artist fails to load', () => {
    mockConfig.isError = true
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(screen.getByText('Failed to load artist')).toBeInTheDocument()
    expect(screen.getByText('Go back')).toBeInTheDocument()
  })

  it('navigates back when back button is clicked', async () => {
    const user = userEvent.setup()
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    await user.click(screen.getByLabelText('Go back'))
    expect(mockNavigate).toHaveBeenCalledWith(-1)
  })

  it('shows singular "album" for one album', () => {
    mockConfig.albumsData = makeAlbumsData(1)
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(screen.getByText('1 album')).toBeInTheDocument()
  })

  it('renders Play and Shuffle buttons', () => {
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(screen.getByLabelText('Play all')).toBeInTheDocument()
    expect(screen.getByLabelText('Shuffle all')).toBeInTheDocument()
  })

  it('offers the Favorite toggle of the artist beside Play and Shuffle', () => {
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(screen.getByText('Favorite artist artist-1')).toBeInTheDocument()
  })

  it.each(['Play all', 'Shuffle all'])('starts the available songs of the artist through %s', async (action) => {
    mockGetSongIndex.mockResolvedValue({
      data: [
        { publicId: 'song', title: 'Song', available: true },
        { publicId: 'missing', title: 'Missing', available: false },
      ],
      meta: { next_cursor: null, has_next_page: false },
    })
    const user = userEvent.setup()
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    await user.click(screen.getByLabelText(action))
    await waitFor(() => expect(mockPlayTrack).toHaveBeenCalledWith(
      expect.objectContaining({ publicId: 'song', artistName: 'Radiohead' }),
      [expect.objectContaining({ publicId: 'song' })],
    ))
    expect(mockGetSongIndex).toHaveBeenCalledWith({ artistId: 'artist-1', limit: 100 })
  })

  it('sets context panel selected item on mount without asking for focus', () => {
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(mockSetSelectedItem).toHaveBeenCalledWith(
      {
        type: 'artist',
        publicId: 'artist-1',
      },
      { focus: false },
    )
  })

  it('shows empty discography message', () => {
    mockConfig.albumsData = makeAlbumsData(0)
    render(<SCTypedThemeProvider theme={testTheme}><ArtistDetailPage /></SCTypedThemeProvider>)
    expect(screen.getByText('No albums yet')).toBeInTheDocument()
  })
})
