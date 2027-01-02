import { apiPath } from '@/shared/api-client/api-path'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { useRef } from 'react'
import { useParams, useSearchParams } from 'react-router-dom'
import { useMovieRead, type MovieFranchiseDetail, type MoviePageMeta } from '../api/movies-api'
import { MoviePage, MoviePagination, MovieReadState, MovieShelf } from '../components/MoviePage'
import { MovieLink } from '../components/movie-page-styles'
import { useMovieBrowseOrigin } from '../hooks/use-movie-browse-origin'

export function MovieFranchisePage() {
  const { collectionId = '' } = useParams<{ collectionId: string }>()
  const [search, setSearch] = useSearchParams()
  const page = Math.max(1, Number(search.get('page')) || 1)
  const query = useMovieRead<{ data: MovieFranchiseDetail; meta: MoviePageMeta }>(apiPath`/api/movies/franchises/${collectionId}`, { page, limit: 24 })
  const contentRef = useRef<HTMLDivElement>(null)
  const { rememberMovie } = useMovieBrowseOrigin(contentRef, !!query.data)
  const franchise = query.data?.data
  useDocumentTitle(franchise?.name)
  return (
    <MoviePage
      title={franchise?.name ?? 'Franchise'}
      description={franchise ? `${franchise.count} ${franchise.count === 1 ? 'movie' : 'movies'}` : undefined}
      contentRef={contentRef}
      actions={<MovieLink to="/movies/collections">All collections</MovieLink>}
    >
      <MovieReadState
        loading={query.isPending}
        failed={query.isError}
        empty={franchise?.movies.length === 0}
        retry={query.refetch}
        emptyText="No movies in this franchise are available in your libraries."
      />
      {franchise?.movies.length ? <MovieShelf title="Movies in release order" movies={franchise.movies} onOpen={rememberMovie} /> : null}
      <MoviePagination meta={query.data?.meta} onPage={next => setSearch({ page: String(next) })} />
    </MoviePage>
  )
}
