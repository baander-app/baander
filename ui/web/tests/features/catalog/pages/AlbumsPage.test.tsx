import { QueryClientProvider } from '@tanstack/react-query'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { cleanup, render as renderUI, screen } from '@testing-library/react'
import { BrowserRouter } from 'react-router-dom'
import { ThemeProvider as SCTypedThemeProvider } from 'styled-components'
import { resolveTheme } from '@/shared/theme/resolve-theme'

const testTheme = resolveTheme('dark', 'violet')

// Mock the Orval-generated hook
const mockUseGetAlbumIndex = vi.fn()
vi.mock('@/shared/api-client/gen/endpoints', () => ({
  useGetAlbumIndex: (...args: unknown[]) => mockUseGetAlbumIndex(...args),
  useGetGenreIndex: () => ({ data: { data: [] }, isLoading: false }),
  PaginatedResponse: undefined,
}))

vi.mock('@/features/layout/stores/context-panel-store', () => ({
  useContextPanelStore: (selector: (s: unknown) => unknown) =>
    selector({ setSelectedItem: vi.fn() }),
}))

vi.mock('@/features/player/stores/player-store', () => ({
  usePlayerStore: (selector: (s: unknown) => unknown) =>
    selector({ playTrack: vi.fn() }),
}))

import { AlbumsPage } from '@/features/catalog/pages/AlbumsPage'

function renderWithProviders(ui: React.ReactElement) {
  return render(
    <SCTypedThemeProvider theme={testTheme}>
      <BrowserRouter>{ui}</BrowserRouter>
    </SCTypedThemeProvider>,
  )
}

function mockQueryResult(data: unknown) {
  return {
    data,
    isLoading: false,
    isPending: false,
    isError: false,
    error: null,
    isFetching: false,
  }
}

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

describe('AlbumsPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    // Default localStorage mock
    vi.spyOn(Storage.prototype, 'getItem').mockReturnValue('grid')
  })

  it('shows loading skeleton while fetching', () => {
    mockUseGetAlbumIndex.mockReturnValue({
      data: undefined,
      isLoading: false,
      isPending: true,
      isError: false,
      error: null,
    })

    renderWithProviders(<AlbumsPage />)

    // styled-components no longer uses .animate-pulse; check for data-slot="skeleton"
    const skeletonElements = document.querySelectorAll('[data-slot="skeleton"]')
    expect(skeletonElements.length).toBeGreaterThan(0)
  })

  it('renders album cards when data is available', () => {
    mockUseGetAlbumIndex.mockReturnValue(
      mockQueryResult({
        data: [
          { publicId: 'alb_1', title: 'Album One', artists: [{ publicId: 'art_1', name: 'Artist A', role: 'primary' }] },
          { publicId: 'alb_2', title: 'Album Two', artists: [{ publicId: 'art_2', name: 'Artist B', role: 'primary' }] },
        ],
        meta: { current_page: 1, last_page: 1, per_page: 24, total: 2 },
      }),
    )

    renderWithProviders(<AlbumsPage />)

    expect(screen.getByText('Album One')).toBeInTheDocument()
    expect(screen.getByText('Album Two')).toBeInTheDocument()
    expect(screen.getByText('Artist A')).toBeInTheDocument()
  })

  it('shows empty state when no albums exist', () => {
    mockUseGetAlbumIndex.mockReturnValue(
      mockQueryResult({ data: [], meta: { current_page: 1, last_page: 1, per_page: 24, total: 0 } }),
    )

    renderWithProviders(<AlbumsPage />)

    const emptyEl = screen.getByText('No albums yet')
    expect(emptyEl).toBeInTheDocument()
  })
})
