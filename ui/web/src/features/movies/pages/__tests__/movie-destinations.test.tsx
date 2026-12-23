import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { MoviesHomePage } from '../MoviesHomePage'
import { MovieCollectionPage } from '../MovieCollectionPage'
import { MoviesCollectionsPage } from '../MoviesCollectionsPage'
import { MovieFavoritesPage } from '../MovieFavoritesPage'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))

// The party entries have their own tests; here the movie's menu goes without them.
vi.mock('@/features/party/hooks/use-party-item-actions', () => ({ usePartyItemActions: () => () => [] }))
vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get, put } }))
vi.mock('@/shared/hooks/use-image-blob', () => ({ useImageBlob: () => ({ src: null, isLoading: false }) }))
vi.mock('@/features/catalog/components/ViewingRows', () => ({ ViewingRows: () => <div>Continue Watching</div> }))
vi.mock('@/features/catalog/components/MovieGridItem', () => ({
  MovieGridItem: ({ movie }: { movie: { title: string } }) => <span>{movie.title}</span>,
}))

const movies = [
  { publicId: 'first', title: 'First Movie', videos: [], videoIds: [], genres: [] },
  { publicId: 'second', title: 'Second Movie', videos: [], videoIds: [], genres: [] },
]

function show(element: React.ReactElement, path = '/movies') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/movies" element={element} />
          <Route path="/movies/collections/:publicId" element={element} />
          <Route path="/movies/collections" element={element} />
          <Route path="/movies/favorites" element={element} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

afterEach(cleanup)
beforeEach(() => vi.clearAllMocks())

describe('movie destinations', () => {
  it('keeps the search query when opening all matching collections', async () => {
    get.mockResolvedValue({ data: { data: [], meta: { current_page: 1, last_page: 1, total: 0, per_page: 24 } } })

    show(<MoviesCollectionsPage />, '/movies/collections?q=Friday&section=franchises')

    expect(await screen.findByText('No personal collections match this search.')).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: 'Search collections' })).toHaveValue('Friday')
    expect(get).toHaveBeenCalledWith('/api/movies/collections', expect.objectContaining({ params: { q: 'Friday', page: 1, limit: 24 } }))
    expect(get).toHaveBeenCalledWith('/api/movies/franchises', expect.objectContaining({ params: { q: 'Friday', page: 1, limit: 24 } }))
  })

  it('loads more favorite movies using the API page metadata', async () => {
    get.mockResolvedValue({ data: { data: movies, meta: { current_page: 1, last_page: 2, total: 25, per_page: 24 } } })

    show(<MovieFavoritesPage />, '/movies/favorites')
    fireEvent.click(await screen.findByRole('button', { name: 'Next' }))

    await waitFor(() => expect(get).toHaveBeenCalledWith('/api/user/movies/loved', expect.objectContaining({ params: { page: 2, limit: 24 } })))
  })

  it('moves to the last page when the address names one past it', async () => {
    get.mockImplementation(async (_path: string, { params }: { params: { page: number } }) => ({
      data: { data: params.page === 1 ? movies : [], meta: { current_page: params.page, last_page: 1, total: 2, per_page: 24 } },
    }))

    show(<MovieFavoritesPage />, '/movies/favorites?page=2.7')

    expect(await screen.findByText('First Movie')).toBeInTheDocument()
    expect(get.mock.calls.map(([, options]) => options.params.page)).toEqual([2, 1])
  })

  it('opens All Movies from Home and retains discovery without artwork', async () => {
    get.mockImplementation(async (path: string) => ({
      data: path === '/api/movies/discovery'
        ? { data: { featured: null, recentlyAdded: movies, genres: [], franchises: [] } }
        : { data: [], meta: { current_page: 1, last_page: 1, total: 0, per_page: 24 } },
    }))

    show(<MoviesHomePage />)

    expect(await screen.findByText('First Movie')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Browse all movies' })).toHaveAttribute('href', '/movies/browse')
    expect(screen.getByText('Continue Watching')).toBeInTheDocument()
  })

  it('shows the member’s movie history on Home', async () => {
    get.mockImplementation(async (path: string) => ({
      data: path === '/api/movies/discovery'
        ? { data: { featured: null, recentlyAdded: [], genres: [], franchises: [] } }
        : { data: path === '/api/user/movies/recent' ? movies : [], meta: { current_page: 1, last_page: 1, total: 2 } },
    }))

    show(<MoviesHomePage />)

    expect(await screen.findByRole('heading', { name: 'Recently Watched' })).toBeInTheDocument()
    expect(screen.getByText('First Movie')).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/user/movies/recent', expect.objectContaining({ params: { limit: 6 } }))
  })

  it('submits the collection revision and reloads after an order conflict', async () => {
    const collection = { publicId: 'mine', name: 'Friday Picks', revision: 3, count: 2, movies }
    const refreshed = { ...collection, revision: 4 }
    get.mockResolvedValueOnce({ data: { data: collection } }).mockResolvedValue({ data: { data: refreshed } })
    put.mockRejectedValueOnce({ response: { status: 409 } }).mockResolvedValue({ data: { data: refreshed } })

    show(<MovieCollectionPage />, '/movies/collections/mine')
    const up = await screen.findByRole('button', { name: 'Move Second Movie up' })
    fireEvent.click(up)

    await waitFor(() => expect(put).toHaveBeenCalledWith('/api/movies/collections/mine/order', {
      revision: 3,
      movieIds: ['second', 'first'],
    }))
    expect(await screen.findByRole('alert')).toHaveTextContent('changed')
    fireEvent.click(screen.getByRole('button', { name: 'Reload collection' }))
    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument())
    fireEvent.click(await screen.findByRole('button', { name: 'Move Second Movie up' }))
    await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/movies/collections/mine/order', {
      revision: 4,
      movieIds: ['second', 'first'],
    }))
  })
})
