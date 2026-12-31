import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { aBook, aGroup } from '@/features/audiobooks/__tests__/fixtures'
import { useMediaModeStore } from '@/features/layout/stores/media-mode-store'
import { anEpisode, aShow } from '@/features/podcasts/__tests__/fixtures'
import { aComic, anIssue, aPublication, known, pageOf } from '@/features/reading/__tests__/fixtures'
import type { IssueSummary, Publication } from '@/features/reading/api/types'
import { MoviesPeoplePage } from '@/features/movies/pages/MoviesPeoplePage'
import { SearchPage } from '../SearchPage'

const { request, offered } = vi.hoisted(() => ({
  request: vi.fn(),
  offered: { types: ['music', 'movies'] },
}))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: request },
}))
vi.mock('@/features/catalog/components/SearchResults', () => ({
  SearchResults: () => <p>Music results</p>,
}))
vi.mock('@/features/layout/hooks/use-offered-media-types', () => ({
  useOfferedMediaTypes: () => offered.types,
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
        people: [{ publicId: 'person', name: 'Ghita Nørby', movieCount: 2 }],
        franchises: [{ collectionId: 41, name: 'Night Signal series', count: 2, posterUrl: null }],
        collections: [{ publicId: 'collection', name: 'Friday Picks', revision: 1, count: 3, posterUrl: null }],
      },
    },
  })
})
afterEach(() => {
  cleanup()
  offered.types = ['music', 'movies']
})

describe('SearchPage Movies scope', () => {
  it('renders each movie result group and its destination without music results', async () => {
    mount('/search?q=night&scope=movies')

    expect(await screen.findByText('Night Signal')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Ghita Nørby/ })).toHaveAttribute('href', '/people/person')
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
        data: [{ publicId: 'person', name: 'Ghita Nørby', profileUrl: null }],
        meta: { current_page: 2, last_page: 3, total: 120 },
      },
    })
    mount('/movies/people?q=Ghita&page=2', true)

    expect(await screen.findByRole('link', { name: 'Ghita Nørby' })).toHaveAttribute('href', '/people/person')
    expect(request).toHaveBeenCalledWith('/api/movies/search/people', expect.objectContaining({
      params: { q: 'Ghita', page: 2, limit: 50 },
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

describe('SearchPage Audiobooks scope', () => {
  function answer(books: unknown[], authors: unknown[], series: unknown[]) {
    const found: Record<string, unknown[]> = {
      '/api/audiobooks': books,
      '/api/audiobooks/authors': authors,
      '/api/audiobooks/series': series,
    }
    request.mockImplementation(async (url: string) => ({ data: pageOf(found[url] ?? []) }))
  }

  it('finds books, and the authors and series that have the name', async () => {
    answer([aBook()], [aGroup('Bodil Kjer')], [])
    mount('/search?q=kjer&scope=audiobooks')

    const books = within(await screen.findByRole('region', { name: 'Audiobooks' }))
    expect(books.getByRole('link', { name: 'Salt Road' })).toHaveAttribute('href', '/audiobooks/books/salt-road')
    expect(books.getByRole('link', { name: 'All matching audiobooks' })).toHaveAttribute('href', '/audiobooks/books?q=kjer')
    const authors = within(screen.getByRole('region', { name: 'Authors' }))
    expect(authors.getByRole('link', { name: 'Bodil Kjer' })).toHaveAttribute('href', '/audiobooks/authors/Bodil%20Kjer')
    expect(screen.queryByRole('region', { name: 'Audiobook series' })).toBeNull()
    expect(screen.queryByText('Music results')).not.toBeInTheDocument()
    expect(screen.getByLabelText('Search audiobooks')).toBeInTheDocument()
  })

  it('says when nothing has the words', async () => {
    answer([], [], [])
    mount('/search?q=kjer&scope=audiobooks')

    expect(await screen.findByText(/^No audiobooks for/)).toBeInTheDocument()
  })

  it('is part of All media only for a member who can open an audiobook library', async () => {
    mount('/search?q=night&scope=all')
    expect(await screen.findByText('Night Signal')).toBeInTheDocument()
    expect(request).not.toHaveBeenCalledWith('/api/audiobooks', expect.anything())
    cleanup()

    offered.types = ['music', 'movies', 'audiobooks']
    mount('/search?q=night&scope=all')
    await waitFor(() => expect(request).toHaveBeenCalledWith('/api/audiobooks', expect.anything()))
  })
})

describe('SearchPage Podcasts scope', () => {
  function answer(shows: unknown[], episodes: unknown[], total = episodes.length) {
    request.mockImplementation(async (url: string) => {
      if (url === '/api/podcasts/shows') return { data: pageOf(shows) }
      const page = pageOf(episodes)
      return { data: { ...page, meta: { ...page.meta, total } } }
    })
  }

  it('finds shows and episodes, and says when there are more of these', async () => {
    answer([aShow()], [anEpisode()], 312)
    mount('/search?q=harbour&scope=podcasts')

    const shows = within(await screen.findByRole('region', { name: 'Podcast shows' }))
    expect(shows.getByRole('link', { name: 'Harbour Talk' })).toHaveAttribute('href', '/podcasts/shows/harbour-talk')
    expect(shows.getByRole('link', { name: 'All matching shows' })).toHaveAttribute('href', '/podcasts/shows?q=harbour')
    const episodes = within(screen.getByRole('region', { name: 'Podcast episodes' }))
    expect(episodes.getByRole('link', { name: 'The old pier' })).toHaveAttribute('href', '/podcasts/episodes/old-pier')
    expect(episodes.getByText('These are the newest 50 of 312 episodes. Add a word to find fewer.')).toBeInTheDocument()
    expect(screen.queryByText('Music results')).not.toBeInTheDocument()
    expect(screen.getByLabelText('Search podcasts')).toBeInTheDocument()
  })

  it('says when nothing has the words', async () => {
    answer([], [])
    mount('/search?q=harbour&scope=podcasts')

    expect(await screen.findByText(/^No podcasts for/)).toBeInTheDocument()
  })

  it('is part of All media only for a member who can open a podcast library', async () => {
    mount('/search?q=night&scope=all')
    expect(await screen.findByText('Night Signal')).toBeInTheDocument()
    expect(request).not.toHaveBeenCalledWith('/api/podcasts/episodes', expect.anything())
    cleanup()

    offered.types = ['music', 'movies', 'podcasts']
    mount('/search?q=night&scope=all')
    await waitFor(() => expect(request).toHaveBeenCalledWith('/api/podcasts/episodes', expect.anything()))
  })
})

describe('SearchPage Reading scope', () => {
  const issue = anIssue('week-52', { designation: known({ week: 52, year: 2026 }) })

  function answer(titles: Publication[], issues: IssueSummary[]) {
    request.mockImplementation(async (url: string) => ({
      data: url === '/api/reading/publications' ? pageOf(titles) : pageOf(issues),
    }))
  }

  it('finds titles and issues by name, and leads to the search inside the issues', async () => {
    answer([aPublication()], [issue])
    mount('/search?q=harbour%20week%2052&scope=ebooks')

    const titles = within(await screen.findByRole('region', { name: 'Titles' }))
    expect(titles.getByRole('link', { name: 'Harbour Weekly' })).toHaveAttribute('href', '/reading/publications/harbour')
    const issues = within(screen.getByRole('region', { name: 'Issues' }))
    const card = within(issues.getByRole('article', { name: 'Harbour Weekly, Week 52, 2026' }))
    expect(card.getByRole('link', { name: 'Harbour Weekly' })).toHaveAttribute('href', '/reading/issues/week-52')
    expect(card.getByText('Week 52, 2026')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'All matching titles' }))
      .toHaveAttribute('href', '/reading/publications?q=harbour%20week%2052')
    expect(screen.getByRole('link', { name: 'Search inside the issues' })).toHaveAttribute('href', '/reading?q=harbour%20week%2052')
    expect(screen.queryByText('Music results')).not.toBeInTheDocument()
    expect(request).toHaveBeenCalledWith('/api/reading/issues', expect.objectContaining({
      params: { q: 'harbour week 52', limit: 12 },
    }))
  })

  it('finds a comic by its story, and shows it', async () => {
    answer([], [aComic('night', { number: 12, year: 2019, name: 'The Long Night' })])
    mount('/search?q=long%20night&scope=ebooks')

    const card = within(await screen.findByRole('article', { name: 'Sample Tales, No. 12, 2019' }))
    expect(card.getByText('No. 12, 2019')).toBeInTheDocument()
    expect(card.getByText('The Long Night')).toBeInTheDocument()
  })

  it('says what finds an issue when the words name a title alone', async () => {
    answer([aPublication()], [])
    mount('/search?q=harbour&scope=ebooks')

    expect(await screen.findByText('Add a date, a week, a number or the name of a story to find an issue.')).toBeInTheDocument()
  })

  it('says when nothing has the name', async () => {
    answer([], [])
    mount('/search?q=garden&scope=ebooks')

    expect(await screen.findByText(/^No titles or issues for/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Search inside the issues' })).toBeInTheDocument()
  })

  it('is part of All media only for a member who can open a reading library', async () => {
    mount('/search?q=night&scope=all')
    expect(await screen.findByText('Night Signal')).toBeInTheDocument()
    expect(request).not.toHaveBeenCalledWith('/api/reading/issues', expect.anything())
    cleanup()

    offered.types = ['music', 'movies', 'ebooks']
    mount('/search?q=night&scope=all')
    await waitFor(() => expect(request).toHaveBeenCalledWith('/api/reading/issues', expect.anything()))
  })
})
