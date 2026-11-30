import type { ReactNode, Ref } from 'react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ContentText } from '@/shared/typography'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { MovieGridItem } from '@/features/catalog/components/MovieGridItem'
import type { MovieResource } from '@/shared/api-client/gen/endpoints'
import type { MoviePageMeta } from '../api/movies-api'
import { MovieActions, MovieDescription, MovieGrid, MoviePageContainer, MoviePageHeader, MoviePageTitle, MovieSectionTitle, MovieLink } from './movie-page-styles'

const Section = styled.section`
  display: flex;
  flex-direction: column;
  gap: var(--space-md);
  min-width: 0;
`

const GroupLink = styled(Link)`
  display: flex;
  align-items: center;
  gap: var(--space-md);
  color: var(--color-foreground);
  background: var(--color-card);
  padding: var(--space-md);
  border-radius: var(--radius-lg);
  text-decoration: none;
  min-width: 0;
  &:hover { background: var(--color-highlight); }
  &:focus-visible { outline: 2px solid var(--color-ring); outline-offset: 4px; }
`

const GroupArtwork = styled.img`
  width: 56px;
  height: 76px;
  object-fit: cover;
  border-radius: var(--radius-sm);
  flex-shrink: 0;
`

const GroupPlaceholder = styled.div`
  width: 56px;
  height: 76px;
  background: var(--color-muted);
  border-radius: var(--radius-sm);
  flex-shrink: 0;
`

const GroupLabel = styled.div`
  min-width: 0;
  overflow-wrap: anywhere;
`

export function MovieGroupCard({ name, count, posterUrl, to }: {
  name: string
  count: number
  posterUrl?: string | null
  to: string
}) {
  const image = useImageBlob(posterUrl?.startsWith('/api/') ? posterUrl : null)
  const source = posterUrl?.startsWith('/api/') ? image.src : posterUrl
  return (
    <GroupLink to={to}>
      {source ? <GroupArtwork src={source} alt="" /> : <GroupPlaceholder />}
      <GroupLabel>
        <ContentText text={name} textRole="body" element="span" />
        <MovieDescription>{count} {count === 1 ? 'movie' : 'movies'}</MovieDescription>
      </GroupLabel>
    </GroupLink>
  )
}

export function MovieShelf({ title, movies, link, collectionId, onOpen }: {
  title: string
  movies: MovieResource[]
  link?: { to: string; label: string }
  collectionId?: string
  onOpen?: (publicId: string) => void
}) {
  return (
    <Section>
      <MoviePageHeader>
        <MovieSectionTitle>{title}</MovieSectionTitle>
        {link ? <MovieLink to={link.to}>{link.label}</MovieLink> : null}
      </MoviePageHeader>
      <MovieGrid>
        {movies.map(movie => (
          <MovieGridItem key={movie.publicId} movie={movie} collectionId={collectionId} onOpen={onOpen} />
        ))}
      </MovieGrid>
    </Section>
  )
}

export function MovieReadState({ loading, failed, empty, retry, emptyText }: {
  loading: boolean
  failed: boolean
  empty: boolean
  retry: () => unknown
  emptyText: string
}) {
  if (loading) {
    return <Skeleton role="status" aria-label="Loading movies" style={{ width: '100%', height: '12rem' }} />
  }
  if (failed) {
    return (
      <div role="alert">
        <MovieDescription>Could not load this view.</MovieDescription>
        <Button onClick={() => retry()}>Retry</Button>
      </div>
    )
  }
  return empty ? <MovieDescription>{emptyText}</MovieDescription> : null
}

export function MoviePagination({ meta, onPage }: { meta?: MoviePageMeta; onPage: (page: number) => void }) {
  if (!meta || meta.last_page <= 1) return null
  return (
    <MovieActions aria-label="Pages">
      <Button variant="outline" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>Previous</Button>
      <span>{meta.current_page} / {meta.last_page}</span>
      <Button variant="outline" disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)}>Next</Button>
    </MovieActions>
  )
}

export function MoviePage({ title, description, actions, children, contentRef }: {
  title: string
  description?: string
  actions?: ReactNode
  children: ReactNode
  contentRef?: Ref<HTMLDivElement>
}) {
  return (
    <MoviePageContainer ref={contentRef}>
      <MoviePageHeader>
        <div>
          <MoviePageTitle><ContentText text={title} textRole="title-lg" element="span" /></MoviePageTitle>
          {description ? <MovieDescription>{description}</MovieDescription> : null}
        </div>
        {actions}
      </MoviePageHeader>
      {children}
    </MoviePageContainer>
  )
}
