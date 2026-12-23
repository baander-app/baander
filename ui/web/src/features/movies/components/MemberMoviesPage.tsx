import { useRef } from 'react'
import { Navigate, useSearchParams } from 'react-router-dom'
import type { MovieResource } from '@/shared/api-client/gen/endpoints'
import { MovieGridItem } from '@/features/catalog/components/MovieGridItem'
import { useMovieRead, type MoviePageResponse } from '../api/movies-api'
import { useMovieBrowseOrigin } from '../hooks/use-movie-browse-origin'
import { MoviePage, MoviePagination, MovieReadState } from './MoviePage'
import { MovieGrid, MovieLink } from './movie-page-styles'

export function MemberMoviesPage({ title, path, emptyText }: { title: string; path: string; emptyText: string }) {
  const [search, setSearch] = useSearchParams()
  const page = Math.max(1, Math.trunc(Number(search.get('page'))) || 1)
  const query = useMovieRead<MoviePageResponse<MovieResource>>(path, { page, limit: 24 })
  const contentRef = useRef<HTMLDivElement>(null)
  const { rememberMovie } = useMovieBrowseOrigin(contentRef, !!query.data)
  const meta = query.data?.meta
  // The last movie of the last page may just have left the list.
  if (meta && meta.total > 0 && meta.current_page > meta.last_page) {
    return <Navigate to={{ search: `page=${meta.last_page}` }} replace />
  }
  return (
    <MoviePage title={title} contentRef={contentRef} actions={<MovieLink to="/movies/browse">Browse all movies</MovieLink>}>
      <MovieReadState loading={query.isPending} failed={query.isError} empty={query.data?.data.length === 0} retry={query.refetch} emptyText={emptyText} />
      <MovieGrid>
        {query.data?.data.map(movie => <MovieGridItem key={movie.publicId} movie={movie} onOpen={rememberMovie} />)}
      </MovieGrid>
      <MoviePagination meta={meta} onPage={next => setSearch({ page: String(next) })} />
    </MoviePage>
  )
}
