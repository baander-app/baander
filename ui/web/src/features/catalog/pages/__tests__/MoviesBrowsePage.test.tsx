import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { MoviesBrowsePage } from '../MoviesBrowsePage'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: request },
}))
vi.mock('@/features/catalog/components/MovieGridItem', () => ({
  MovieGridItem: ({ movie }: { movie: { title: string } }) => <span>{movie.title}</span>,
}))
vi.mock('@/features/catalog/components/MovieListItem', () => ({
  MovieListItem: ({ movie }: { movie: { title: string } }) => <tr><td>{movie.title}</td></tr>,
}))

function CurrentLocation() {
  const location = useLocation()
  return <output aria-label="Current URL">{location.search}</output>
}

function mount(path: string) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <MoviesBrowsePage />
        <CurrentLocation />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  request.mockImplementation((path: string) => Promise.resolve({
    data: path === '/api/movies/genres'
      ? { data: [{ slug: 'mystery', name: 'Mystery', count: 2, posterUrl: null }], meta: { current_page: 1, last_page: 1, total: 1 } }
      : { data: [{ publicId: 'movie', title: 'Night Signal' }], meta: { current_page: 2, last_page: 3, total: 60 } },
  }))
})
afterEach(cleanup)

describe('MoviesBrowsePage', () => {
  it('uses the full URL criteria for the All Movies request', async () => {
    mount('/movies/browse?q=night&genre=mystery&year=2025&watched=unwatched&sort=rating_desc&page=2&view=list')

    expect(screen.getByRole('heading', { name: 'All Movies' })).toBeInTheDocument()
    await waitFor(() => expect(request).toHaveBeenCalledWith('/api/movies/', expect.objectContaining({
      params: {
        q: 'night',
        genre: 'mystery',
        year: 2025,
        watched: 'unwatched',
        sort: 'rating_desc',
        page: 2,
        limit: 24,
      },
    })))
    expect(await screen.findByText('Night Signal')).toBeInTheDocument()
    expect(screen.getByRole('table')).toBeInTheDocument()
  })

  it('includes genres from later pages in the filter', async () => {
    request.mockImplementation(async (path: string, options: { params: { page: number } }) => {
      const page = options.params.page
      return {
        data: {
          data: path === '/api/movies/genres'
            ? [{ slug: page === 1 ? 'mystery' : 'western', name: page === 1 ? 'Mystery' : 'Western', count: 2, posterUrl: null }]
            : [],
          meta: { current_page: page, last_page: path === '/api/movies/genres' ? 2 : 1, total: 2 },
        },
      }
    })

    mount('/movies/browse')

    expect(await screen.findByRole('option', { name: 'Western' })).toBeInTheDocument()
    expect(screen.getByRole('option', { name: 'Mystery' })).toBeInTheDocument()
  })

  it('resets the page while retaining the other filters when sorting', async () => {
    mount('/movies/browse?genre=mystery&page=2')
    fireEvent.change(screen.getByLabelText('Sort movies'), { target: { value: 'year_desc' } })

    await waitFor(() => {
      const url = screen.getByLabelText('Current URL').textContent ?? ''
      expect(url).toContain('genre=mystery')
      expect(url).toContain('sort=year_desc')
      expect(url).not.toContain('page=2')
    })
  })
})
