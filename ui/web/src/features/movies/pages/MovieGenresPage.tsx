import { Link, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ContentText } from '@/shared/typography'
import { focusVisibleRing, textRole } from '@/shared/theme'
import { useMovieGenres } from '../api/browse-api'

const Page = styled.section`
  height: 100%;
  position: relative;
  overflow-y: auto;
  padding: var(--space-lg);
`
const Title = styled.h1`
  ${textRole('title-lg')}
  margin-bottom: var(--space-lg);
`
const Grid = styled.div`
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 12rem), 1fr));
  gap: var(--space-md);
`
const GenreLink = styled(Link)`
  display: grid;
  gap: var(--space-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--space-lg);
  color: var(--color-foreground);
  background: var(--color-card);
  text-decoration: none;
  ${focusVisibleRing}
`
const Caption = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`
const Message = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`
const Pagination = styled.div`
  display: flex;
  justify-content: center;
  align-items: center;
  gap: var(--space-md);
  margin-top: var(--space-lg);
`

export function MovieGenresPage() {
  const [params, setParams] = useSearchParams()
  const requestedPage = Number(params.get('page') ?? 1)
  const page = Number.isSafeInteger(requestedPage) && requestedPage > 0 ? requestedPage : 1
  const genres = useMovieGenres(page, 50)
  const meta = genres.data?.meta

  return (
    <Page>
      <Title>Movie genres</Title>
      {genres.isPending ? (
        <div role="status" aria-label="Loading movie genres"><Skeleton style={{ width: '100%', height: '12rem' }} /></div>
      ) : genres.isLoadingError ? (
        <div role="alert">
          <Message>Could not load movie genres.</Message>
          <Button onClick={() => genres.refetch()}>Retry</Button>
        </div>
      ) : genres.data?.data.length ? (
        <>
          <Grid>
            {genres.data.data.map(genre => (
              <GenreLink key={genre.slug} to={`/movies/browse?genre=${encodeURIComponent(genre.slug)}`}>
                <ContentText text={genre.name} textRole="title" element="h2" />
                <Caption>{genre.count} {genre.count === 1 ? 'movie' : 'movies'}</Caption>
              </GenreLink>
            ))}
          </Grid>
          {meta && meta.last_page > 1 ? (
            <Pagination>
              <Button variant="ghost" disabled={page <= 1} onClick={() => setParams({ page: String(page - 1) })}>Previous</Button>
              <Caption>{page} / {meta.last_page}</Caption>
              <Button variant="ghost" disabled={page >= meta.last_page} onClick={() => setParams({ page: String(page + 1) })}>Next</Button>
            </Pagination>
          ) : null}
        </>
      ) : <Message role="status">No movie genres yet.</Message>}
    </Page>
  )
}
