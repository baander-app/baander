import { useRef, type FormEvent } from 'react'
import { Navigate, useSearchParams } from 'react-router-dom'
import { LayoutGrid, List } from 'lucide-react'
import styled from 'styled-components'
import { MovieGridItem } from '../components/MovieGridItem'
import { MovieListItem } from '../components/MovieListItem'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { PaginatedGrid } from '../components/PaginatedGrid'
import { useAllMovies, useMovieGenreOptions, type MovieBrowseCriteria } from '@/features/movies/api/browse-api'
import { useMovieBrowseOrigin } from '@/features/movies/hooks/use-movie-browse-origin'
import { focusVisibleRing, textRole } from '@/shared/theme'

const Page = styled.section`
  height: 100%;
  overflow-y: auto;
  padding: var(--space-lg);
`
const Header = styled.header`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-md);
  margin-bottom: var(--space-lg);
`
const Title = styled.h1`
  ${textRole('title-lg')}
  margin: 0;
`
const Actions = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
`
const Filters = styled.form`
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--space-sm);
  margin-bottom: var(--space-lg);
`
const Field = styled.label`
  display: grid;
  gap: var(--space-xs);
  min-width: 8rem;
  ${textRole('caption')}
  color: var(--color-muted-foreground);

  &:first-child {
    flex: 1;
    min-width: min(100%, 15rem);
  }
`
const Select = styled.select`
  min-height: 2.25rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-background);
  color: var(--color-foreground);
  padding: var(--space-sm);
  ${textRole('body')}
  ${focusVisibleRing}
`
const Table = styled.table`
  width: 100%;
  border-collapse: collapse;

  th {
    padding: var(--space-sm);
    text-align: left;
    ${textRole('caption')}
    color: var(--color-muted-foreground);
    border-bottom: 1px solid var(--color-border);
  }
`
const Message = styled.div`
  display: grid;
  justify-items: center;
  gap: var(--space-md);
  padding-block: var(--space-xl);
  ${textRole('body')}
  color: var(--color-muted-foreground);
`
const Pagination = styled.div`
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-md);
  margin-top: var(--space-lg);
  ${textRole('caption')}
`

const SORT_OPTIONS = [
  ['title_asc', 'Title (A–Z)'],
  ['title_desc', 'Title (Z–A)'],
  ['year_desc', 'Newest releases'],
  ['year_asc', 'Oldest releases'],
  ['rating_desc', 'Highest rated'],
  ['added_desc', 'Recently added'],
] as const

function positiveInteger(value: string | null): number | undefined {
  if (!value) return undefined
  const number = Number(value)
  return Number.isSafeInteger(number) && number > 0 ? number : undefined
}

export function MoviesBrowsePage() {
  const [params, setParams] = useSearchParams()
  const content = useRef<HTMLElement>(null)
  const page = positiveInteger(params.get('page')) ?? 1
  const requestedSort = params.get('sort') ?? ''
  const sort = SORT_OPTIONS.some(([value]) => value === requestedSort) ? requestedSort : 'title_asc'
  const watchedValue = params.get('watched')
  const watched = watchedValue === 'watched' || watchedValue === 'unwatched' ? watchedValue : 'all'
  const view = params.get('view') === 'list' ? 'list' : 'grid'
  const query = params.get('q') ?? ''
  const genre = params.get('genre') ?? ''
  const requestedYear = positiveInteger(params.get('year'))
  const year = requestedYear && requestedYear <= 9999 ? requestedYear : undefined
  const criteria: MovieBrowseCriteria = {
    ...(query ? { q: query } : {}),
    ...(genre ? { genre } : {}),
    ...(year ? { year } : {}),
    watched,
    sort,
    page,
    limit: 24,
  }
  const movies = useAllMovies(criteria)
  const genres = useMovieGenreOptions()
  const { rememberMovie } = useMovieBrowseOrigin(content, !movies.isPending && !movies.isLoadingError)
  const items = movies.data?.data ?? []
  const meta = movies.data?.meta

  function change(name: string, value: string) {
    setParams(previous => {
      const next = new URLSearchParams(previous)
      next.delete('page')
      if (value) next.set(name, value)
      else next.delete(name)
      return next
    }, { flushSync: true })
    if (content.current) content.current.scrollTop = 0
  }

  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const data = new FormData(event.currentTarget)
    setParams(previous => {
      const next = new URLSearchParams(previous)
      next.delete('page')
      for (const name of ['q', 'genre', 'year', 'watched']) {
        const value = String(data.get(name) ?? '').trim()
        if (value && value !== 'all') next.set(name, value)
        else next.delete(name)
      }
      return next
    }, { flushSync: true })
    if (content.current) content.current.scrollTop = 0
  }

  function setPage(nextPage: number) {
    setParams(previous => {
      const next = new URLSearchParams(previous)
      next.set('page', String(nextPage))
      return next
    }, { flushSync: true })
    if (content.current) content.current.scrollTop = 0
  }

  if (meta && !movies.isPending && page > Math.max(1, meta.last_page)) {
    const next = new URLSearchParams(params)
    next.set('page', String(Math.max(1, meta.last_page)))
    return <Navigate to={{ search: next.toString() }} replace />
  }

  return (
    <Page ref={content}>
      <Header>
        <Title>All Movies</Title>
        <Actions>
          <Select aria-label="Sort movies" value={sort} onChange={event => change('sort', event.target.value)}>
            {SORT_OPTIONS.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </Select>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={`Switch to ${view === 'grid' ? 'list' : 'grid'} view`}
            onClick={() => change('view', view === 'grid' ? 'list' : 'grid')}
          >
            {view === 'grid' ? <List size={16} /> : <LayoutGrid size={16} />}
          </Button>
        </Actions>
      </Header>
      <Filters key={`${query}|${genre}|${year}|${watched}`} onSubmit={search} role="search" aria-label="Filter movies">
        <Field>
          Search movies
          <Input name="q" defaultValue={query} placeholder="Find a title" />
        </Field>
        <Field>
          Genre
          <Select aria-label="Genre" name="genre" defaultValue={genre}>
            <option value="">All genres</option>
            {genre && !genres.data?.some(item => item.slug === genre) ? <option value={genre}>{genre}</option> : null}
            {genres.data?.map(item => <option key={item.slug} value={item.slug}>{item.name}</option>)}
          </Select>
        </Field>
        <Field>
          Release year
          <Input name="year" type="number" min={1} max={9999} defaultValue={year ?? ''} placeholder="Any year" />
        </Field>
        <Field>
          Watched
          <Select aria-label="Watched state" name="watched" defaultValue={watched}>
            <option value="all">All movies</option>
            <option value="watched">Watched</option>
            <option value="unwatched">Unwatched</option>
          </Select>
        </Field>
        <Button type="submit" variant="secondary">Apply</Button>
        {query || genre || year || watched !== 'all' ? (
          <Button type="button" variant="ghost" onClick={() => setParams({ sort, view }, { flushSync: true })}>Clear filters</Button>
        ) : null}
      </Filters>
      {genres.isLoadingError ? (
        <Message role="alert">
          <p>Could not load genre filters.</p>
          <Button variant="ghost" size="sm" onClick={() => genres.refetch()}>Retry genres</Button>
        </Message>
      ) : null}
      {movies.isLoadingError ? (
        <Message role="alert">
          <p>Could not load movies.</p>
          <Button variant="secondary" onClick={() => movies.refetch()}>Retry</Button>
        </Message>
      ) : movies.isPending ? (
        <div role="status" aria-label="Loading movies"><Skeleton style={{ width: '100%', height: '16rem' }} /></div>
      ) : items.length === 0 ? (
        <Message role="status">
          <p>{query || genre || year || watched !== 'all' ? 'No movies match these filters.' : 'Your movie library is empty.'}</p>
        </Message>
      ) : view === 'grid' ? (
        <PaginatedGrid
          pagination={{ currentPage: meta?.current_page ?? page, lastPage: meta?.last_page ?? 1, total: meta?.total ?? items.length }}
          onPageChange={setPage}
        >
          {items.map(movie => <MovieGridItem key={movie.publicId} movie={movie} onOpen={rememberMovie} />)}
        </PaginatedGrid>
      ) : (
        <>
          <Table>
            <thead><tr><th aria-label="Poster" /><th>Title</th><th>Year</th><th>Rating</th></tr></thead>
            <tbody>{items.map(movie => <MovieListItem key={movie.publicId} movie={movie} onOpen={rememberMovie} />)}</tbody>
          </Table>
          {meta && meta.last_page > 1 ? (
            <Pagination>
              <Button variant="ghost" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
              <span>{page} / {meta.last_page}</span>
              <Button variant="ghost" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>Next</Button>
            </Pagination>
          ) : null}
        </>
      )}
    </Page>
  )
}
