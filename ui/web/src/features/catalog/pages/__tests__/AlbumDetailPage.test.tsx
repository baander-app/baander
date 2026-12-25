import { describe, it, expect, vi } from 'vitest'
import type { ReactNode } from 'react'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AlbumDetailPage } from '../AlbumDetailPage'

vi.mock('@tanstack/react-virtual', () => ({
  useVirtualizer: ({ count, estimateSize }: { count: number; estimateSize: (index: number) => number }) => ({
    getTotalSize: () => count * estimateSize(0),
    getVirtualItems: () =>
      Array.from({ length: count }, (_, index) => ({ index, key: index, size: estimateSize(index), start: index * estimateSize(index) })),
  }),
}))

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  useGetAlbumShow: () => ({
    data: {
      data: {
        publicId: 'album-1',
        title: 'Ongaku',
        language: 'jpn',
        year: 1999,
        artists: [{ name: '坂本龍一', role: null }],
        coverImage: null,
        songs: [{ publicId: 'song-1', title: '直', available: true, length: 200, track: 1 }],
      },
    },
    isPending: false,
    isError: false,
    refetch: vi.fn(),
  }),
}))

vi.mock('@/features/catalog/components/FavoriteToggle', () => ({
  FavoriteToggle: ({ kind, publicId }: { kind: string; publicId: string }) => <span>Favorite {kind} {publicId}</span>,
}))

vi.mock('../../api/album-duplicates-api', () => ({ useAlbumDuplicates: () => ({ data: [] }) }))
vi.mock('../../hooks/use-blurhash-accent', () => ({ useBlurhashAccent: () => {} }))
vi.mock('../../components/MergeAlbumsDialog', () => ({ MergeAlbumsDialog: () => null }))
vi.mock('../../components/menus/AlbumContextMenu', () => ({
  AlbumContextMenu: ({ children }: { children: ReactNode }) => children,
}))
vi.mock('../../components/menus/SongContextMenu', () => ({
  SongContextMenu: ({ children }: { children: ReactNode }) => children,
}))

function renderPage() {
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={['/albums/album-1']}>
        <Routes>
          <Route path="/albums/:publicId" element={<AlbumDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('AlbumDetailPage', () => {
  it('renders the songs in the album language and the album artist in the interface language', () => {
    renderPage()

    expect(screen.getByText('直')).toHaveAttribute('lang', 'ja')
    expect(screen.getByText('Ongaku')).toHaveAttribute('lang', 'ja')
    expect(screen.getByText('坂本龍一')).toHaveAttribute('lang', 'en')
  })

  it('has the album title as its heading, and a named button for playing in random order', () => {
    renderPage()

    expect(screen.getByRole('heading', { level: 1, name: 'Ongaku' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Shuffle' })).toBeEnabled()
  })

  it('offers the Favorite toggle of the album in its header', () => {
    renderPage()

    expect(screen.getByText('Favorite album album-1')).toBeInTheDocument()
  })
})
