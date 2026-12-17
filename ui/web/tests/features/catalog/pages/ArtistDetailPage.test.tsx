import { QueryClientProvider } from '@tanstack/react-query'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { ThemeProvider } from '@/shared/theme'
import { describe, it, expect, vi, afterEach } from 'vitest'
import { cleanup, render as renderUI, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  usePersonArtist: () => ({ data: undefined, isError: false }),
  useGetArtistShow: () => ({
    data: { publicId: 'artist_1', name: 'Test Artist' },
    isLoading: false,
    isPending: false,
  }),
  useGetAlbumIndex: () => ({
    data: {
      data: [
        { publicId: 'album_1', title: 'Album One', year: 2024, coverImage: null, artists: [] },
        { publicId: 'album_2', title: 'Album Two', year: 2023, coverImage: null, artists: [] },
      ],
    },
    isLoading: false,
    isPending: false,
  }),
}))

vi.mock('@/features/catalog/components/FavoriteToggle', () => ({ FavoriteToggle: () => null }))

vi.mock('@/features/player/stores/player-store', () => ({
  usePlayerStore: (selector: (s: unknown) => unknown) =>
    selector({ playTrack: vi.fn() }),
}))

vi.mock('@/features/layout/stores/context-panel-store', () => ({
  useContextPanelStore: (selector: (s: unknown) => unknown) =>
    selector({ setSelectedItem: vi.fn() }),
}))

import { ArtistDetailPage } from '@/features/catalog/pages/ArtistDetailPage'

const clients: OwnedQueryClient[] = []
afterEach(() => {
  cleanup()
  clients.splice(0).forEach(client => client.dispose())
})

function render(ui: React.ReactElement) {
  const client = new OwnedQueryClient()
  clients.push(client)
  return renderUI(<QueryClientProvider client={client}>{ui}</QueryClientProvider>)
}

describe('ArtistDetailPage', () => {
  it('renders artist name', () => {
    render(
      <ThemeProvider>
      <MemoryRouter initialEntries={['/artists/artist_1']}>
        <Routes>
          <Route path="/artists/:publicId" element={<ArtistDetailPage />} />
        </Routes>
      </MemoryRouter>
      </ThemeProvider>,
    )

    expect(screen.getByText('Test Artist')).toBeInTheDocument()
  })

  it('renders discography section with album cards', () => {
    render(
      <ThemeProvider>
      <MemoryRouter initialEntries={['/artists/artist_1']}>
        <Routes>
          <Route path="/artists/:publicId" element={<ArtistDetailPage />} />
        </Routes>
      </MemoryRouter>
      </ThemeProvider>,
    )

    // Album grid cards should render with titles
    expect(screen.getByText('Album One')).toBeInTheDocument()
    expect(screen.getByText('Album Two')).toBeInTheDocument()
  })
})
