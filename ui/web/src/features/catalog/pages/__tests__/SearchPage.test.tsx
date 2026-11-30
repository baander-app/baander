import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { useMediaModeStore } from '@/features/layout/stores/media-mode-store'
import { MoviesPeoplePage } from '@/features/movies/pages/MoviesPeoplePage'
import { SearchPage } from '../SearchPage'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: request },
}))
vi.mock('@/features/catalog/components/SearchResults', () => ({
  SearchResults: () => <p>Music results</p>,
}))
vi.mock('@/features/catalog/components/MovieGridItem', () => ({
  MovieGridItem: ({ movie }: { movie: { title: string } }) => <p>{movie.title}</p>,
}))

function mount(path: string, moviesPeople = false) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>{moviesPeople ? <MoviesPeoplePage /> : <SearchPage />}</MemoryRouter>
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  request.mockReset()
  request.mockResolvedValue({
    data: {
      data: {
        movies: [{ publicId: 'movie', title: 'Night Signal' }],
        people: [{ publicId: 'person', name: 'Mira Jensen', movieCount: 2 }],
        franchises: [{ collectionId: 41, name: 'Night Signal series', count: 2, posterUrl: null }],
        collections: [{ publicId: 'collection', name: 'Friday Picks', revision: 1, count: 3, posterUrl: null }],
      },
    },
  })
})
afterEach(cleanup)

describe('SearchPage Movies scope', () => {
  it('renders each movie result group and its destination without music results', async () => {
    mount('/search?q=night&scope=movies')

    expect(await screen.findByText('Night Signal')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Mira Jensen/ })).toHaveAttribute('href', '/people/person')
    expect(screen.getByRole('link', { name: /Night Signal series/ })).toHaveAttribute('href', '/movies/franchises/41')
    expect(screen.getByRole('link', { name: /Friday Picks/ })).toHaveAttribute('href', '/movies/collections/collection')
    expect(screen.getByRole('link', { name: 'All matching people' })).toHaveAttribute('href', '/movies/people?q=night')
    expect(screen.queryByText('Music results')).not.toBeInTheDocument()
    expect(request).toHaveBeenCalledWith('/api/movies/search', expect.objectContaining({ params: { q: 'night' } }))
  })

  it('includes movie and music results in All media', async () => {
    mount('/search?q=night&scope=all')
    expect(await screen.findByText('Night Signal')).toBeInTheDocument()
    expect(screen.getByText('Music results')).toBeInTheDocument()
  })

  it('continues a person search through the paginated movie-only endpoint', async () => {
    request.mockResolvedValue({
      data: {
        data: [{ publicId: 'person', name: 'Mira Jensen', profileUrl: null }],
        meta: { current_page: 2, last_page: 3, total: 120 },
      },
    })
    mount('/movies/people?q=Mira&page=2', true)

    expect(await screen.findByRole('link', { name: 'Mira Jensen' })).toHaveAttribute('href', '/people/person')
    expect(request).toHaveBeenCalledWith('/api/movies/search/people', expect.objectContaining({
      params: { q: 'Mira', page: 2, limit: 50 },
    }))
  })

  it('starts in Movies scope when the active media mode is Movies', () => {
    useMediaModeStore.getState().setActiveMedia('movies')
    mount('/search')

    expect(screen.getByText('Search movies, people, franchises, and your collections.')).toBeInTheDocument()
    expect(screen.getByLabelText('Search movies')).toBeInTheDocument()
    useMediaModeStore.getState().setActiveMedia('music')
  })
})
