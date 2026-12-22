import styled from 'styled-components'
import { ViewingRows } from '@/features/catalog/components/ViewingRows'
import { VideoContextActions, VideoMoreActions } from '@/features/catalog/components/VideoActionMenu'
import { useMovieItemActions } from '../hooks/use-movie-item-actions'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import type { MovieResource } from '@/shared/api-client/gen/endpoints'
import { ContentText } from '@/shared/typography'
import { textRole } from '@/shared/theme'
import { useMovieRead, type MovieDiscovery, type MoviePageResponse, type PersonalMovieCollection } from '../api/movies-api'
import { MovieGroupCard, MoviePage, MovieReadState, MovieShelf } from '../components/MoviePage'
import { MovieActions, MovieDescription, MovieGroupGrid, MovieLink, MoviePageHeader, MovieSectionTitle } from '../components/movie-page-styles'

const Feature = styled.section<{ $hasArtwork: boolean }>`
  display: grid;
  grid-template-columns: ${({ $hasArtwork }) => $hasArtwork ? 'minmax(0, 1.15fr) minmax(0, 1fr)' : 'minmax(0, 1fr)'};
  background: var(--color-card);
  border-radius: var(--radius-lg);
  overflow: hidden;
  min-height: 320px;
  @media (max-width: 700px) { grid-template-columns: minmax(0, 1fr); }
`

const FeatureImage = styled.img`
  width: 100%;
  height: 100%;
  min-height: 240px;
  object-fit: cover;
  @media (max-width: 700px) { max-height: 260px; }
`

const FeatureCopy = styled.div`
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: var(--space-lg);
  padding: var(--space-xl);
`

const FeatureTitle = styled(ContentText)`
  margin: 0;
`

const FeatureSummary = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
  margin: 0;
  display: -webkit-box;
  -webkit-line-clamp: 4;
  -webkit-box-orient: vertical;
  overflow: hidden;
`

const Section = styled.section`
  display: grid;
  gap: var(--space-md);
`

function FeaturedMovie({ movie }: { movie: MovieResource }) {
  const menu = useMovieItemActions({ movie })
  const url = movie.backdropUrl || movie.posterUrl
  const artwork = useImageBlob(url?.startsWith('/api/') ? url : null)
  const source = url?.startsWith('/api/') ? artwork.src : url
  return (
    <>
      <VideoContextActions actions={menu.actions} onOpenChange={menu.setMenuOpen}>
        <Feature aria-label="Featured movie" $hasArtwork={!!source}>
          {source ? <FeatureImage src={source} alt="" /> : null}
          <FeatureCopy>
            <div>
              <FeatureTitle text={movie.title} language={movie.originalLanguage} textRole="title-lg" element="h2" />
              <MovieDescription>
                {[movie.year, movie.runtime ? `${movie.runtime} min` : null, movie.rating ? `${movie.rating.toFixed(1)} rating` : null].filter(Boolean).join(' · ')}
              </MovieDescription>
            </div>
            {movie.overview || movie.summary ? <FeatureSummary>{movie.overview || movie.summary}</FeatureSummary> : null}
            <MovieActions>
              <MovieLink to={`/movies/${movie.publicId}`}>View movie</MovieLink>
              <VideoMoreActions label={`Options for ${movie.title}`} actions={menu.actions} onOpenChange={menu.setMenuOpen} />
            </MovieActions>
          </FeatureCopy>
        </Feature>
      </VideoContextActions>
      {menu.downloadDialog}
    </>
  )
}

export function MoviesHomePage() {
  const discovery = useMovieRead<{ data: MovieDiscovery }>('/api/movies/discovery')
  const collections = useMovieRead<MoviePageResponse<PersonalMovieCollection>>('/api/movies/collections', { limit: 6 })
  const history = useMovieRead<MoviePageResponse<MovieResource>>('/api/user/movies/recent', { limit: 6 })
  const data = discovery.data?.data
  const recentlyWatched = history.data?.data ?? []

  return (
    <MoviePage title="Movies" actions={
      <MovieActions>
        <MovieLink to="/movies/favorites">Favorites</MovieLink>
        <MovieLink to="/movies/recent">Recently Watched</MovieLink>
        <MovieLink to="/movies/browse">Browse all movies</MovieLink>
      </MovieActions>
    }>
      <MovieReadState
        loading={discovery.isPending}
        failed={discovery.isError}
        empty={!!data && data.recentlyAdded.length === 0}
        retry={discovery.refetch}
        emptyText="Your movie library is empty. Movies will appear here after a library scan."
      />
      {data?.featured ? <FeaturedMovie movie={data.featured} /> : null}
      <ViewingRows kind="movie" />
      {data?.recentlyAdded.length ? <MovieShelf title="Recently Added" movies={data.recentlyAdded} link={{ to: '/movies/browse?sort=added_desc', label: 'View all' }} /> : null}
      {recentlyWatched.length ? (
        <MovieShelf title="Recently Watched" movies={recentlyWatched} link={{ to: '/movies/recent', label: 'View history' }} />
      ) : null}
      {data?.genres.length ? (
        <Section>
          <MoviePageHeader><MovieSectionTitle>Explore genres</MovieSectionTitle><MovieLink to="/movies/genres">All genres</MovieLink></MoviePageHeader>
          <MovieGroupGrid>
            {data.genres.map(genre => <MovieGroupCard key={genre.slug} {...genre} to={`/movies/browse?genre=${encodeURIComponent(genre.slug)}`} />)}
          </MovieGroupGrid>
        </Section>
      ) : null}
      {data?.franchises.length ? (
        <Section>
          <MoviePageHeader><MovieSectionTitle>Franchises</MovieSectionTitle><MovieLink to="/movies/collections">All collections</MovieLink></MoviePageHeader>
          <MovieGroupGrid>
            {data.franchises.map(franchise => <MovieGroupCard key={franchise.collectionId} {...franchise} to={`/movies/franchises/${franchise.collectionId}`} />)}
          </MovieGroupGrid>
        </Section>
      ) : null}
      {collections.data?.data.length ? (
        <Section>
          <MoviePageHeader><MovieSectionTitle>Your collections</MovieSectionTitle><MovieLink to="/movies/collections">All collections</MovieLink></MoviePageHeader>
          <MovieGroupGrid>
            {collections.data.data.map(collection => <MovieGroupCard key={collection.publicId} {...collection} to={`/movies/collections/${collection.publicId}`} />)}
          </MovieGroupGrid>
        </Section>
      ) : null}
    </MoviePage>
  )
}
