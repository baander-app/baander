import type { MouseEvent, RefObject } from 'react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { MovieGridItem } from '@/features/catalog/components/MovieGridItem'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ContentText } from '@/shared/typography'
import { focusVisibleRing, textRole } from '@/shared/theme'
import { useMoviesSearch } from '../api/browse-api'
import { useMovieBrowseOrigin } from '../hooks/use-movie-browse-origin'

const Results = styled.div`
  display: grid;
  gap: var(--space-xl);
`
const Section = styled.section`
  display: grid;
  gap: var(--space-md);
`
const SectionHeader = styled.div`
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  gap: var(--space-md);
`
const Title = styled.h2`
  ${textRole('title')}
  margin: 0;
`
const Grid = styled.div`
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 9rem), 1fr));
  gap: var(--space-md);
`
const ResultLink = styled(Link)`
  display: grid;
  align-content: start;
  gap: var(--space-sm);
  padding: var(--space-md);
  min-width: 0;
  border-radius: var(--radius-lg);
  border: 1px solid var(--color-border);
  color: var(--color-foreground);
  background: var(--color-card);
  text-decoration: none;
  ${focusVisibleRing}
`
const Count = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`
const Message = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`
const BrowseLink = styled(Link)`
  ${textRole('caption')}
  color: var(--color-foreground);
  ${focusVisibleRing}
`

interface MoviesSearchResultsProps {
  query: string
  containerRef: RefObject<HTMLElement | null>
}

export function MoviesSearchResults({ query, containerRef }: MoviesSearchResultsProps) {
  const result = useMoviesSearch(query)
  const { rememberMovie, rememberResult } = useMovieBrowseOrigin(containerRef, !result.isPending && !result.isLoadingError)
  const data = result.data?.data

  if (result.isPending) {
    return <div role="status" aria-label="Searching movies"><Skeleton style={{ width: '100%', height: '12rem' }} /></div>
  }
  if (result.isLoadingError) {
    return (
      <div role="alert">
        <Message>Could not search movies.</Message>
        <Button variant="secondary" onClick={() => result.refetch()}>Retry</Button>
      </div>
    )
  }
  if (!data || Object.values(data).every(items => items.length === 0)) {
    return <Message role="status">No movie results for “<ContentText text={query} textRole="body" />”.</Message>
  }

  function rememberLink(event: MouseEvent<HTMLAnchorElement>, id: string) {
    if (event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
      rememberResult(id)
    }
  }

  return (
    <Results>
      {data.movies.length > 0 ? (
        <Section>
          <SectionHeader>
            <Title>Movies</Title>
            <BrowseLink to={`/movies/browse?q=${encodeURIComponent(query)}`}>All matching movies</BrowseLink>
          </SectionHeader>
          <Grid>
            {data.movies.map(movie => <MovieGridItem key={movie.publicId} movie={movie} onOpen={rememberMovie} />)}
          </Grid>
        </Section>
      ) : null}
      {data.people.length > 0 ? (
        <Section>
          <SectionHeader>
            <Title>People</Title>
            <BrowseLink to={`/movies/people?q=${encodeURIComponent(query)}`}>All matching people</BrowseLink>
          </SectionHeader>
          <Grid>
            {data.people.map(person => (
              <ResultLink
                key={person.publicId}
                to={`/people/${person.publicId}`}
                data-result-id={person.publicId}
                onClick={event => rememberLink(event, person.publicId)}
              >
                <ContentText text={person.name} textRole="body" element="h3" />
                <Count>{person.movieCount} {person.movieCount === 1 ? 'movie' : 'movies'}</Count>
              </ResultLink>
            ))}
          </Grid>
        </Section>
      ) : null}
      {data.franchises.length > 0 ? (
        <Section>
          <SectionHeader>
            <Title>Franchises</Title>
            <BrowseLink to={`/movies/collections?q=${encodeURIComponent(query)}&section=franchises`}>All matching franchises</BrowseLink>
          </SectionHeader>
          <Grid>
            {data.franchises.map(franchise => (
              <ResultLink
                key={franchise.collectionId}
                to={`/movies/franchises/${franchise.collectionId}`}
                data-result-id={String(franchise.collectionId)}
                onClick={event => rememberLink(event, String(franchise.collectionId))}
              >
                <ContentText text={franchise.name} textRole="body" element="h3" />
                <Count>{franchise.count} {franchise.count === 1 ? 'movie' : 'movies'}</Count>
              </ResultLink>
            ))}
          </Grid>
        </Section>
      ) : null}
      {data.collections.length > 0 ? (
        <Section>
          <SectionHeader>
            <Title>Your collections</Title>
            <BrowseLink to={`/movies/collections?q=${encodeURIComponent(query)}`}>All matching collections</BrowseLink>
          </SectionHeader>
          <Grid>
            {data.collections.map(collection => (
              <ResultLink
                key={collection.publicId}
                to={`/movies/collections/${collection.publicId}`}
                data-result-id={collection.publicId}
                onClick={event => rememberLink(event, collection.publicId)}
              >
                <ContentText text={collection.name} textRole="body" element="h3" />
                <Count>{collection.count} {collection.count === 1 ? 'movie' : 'movies'}</Count>
              </ResultLink>
            ))}
          </Grid>
        </Section>
      ) : null}
    </Results>
  )
}
