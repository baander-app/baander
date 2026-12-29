import { useRef, type FormEvent } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Search } from 'lucide-react'
import styled from 'styled-components'
import { SearchResults } from '../components/SearchResults'
import { MoviesSearchResults } from '@/features/movies/components/MoviesSearchResults'
import { MEDIA_TYPE_LABELS, useMediaModeStore } from '@/features/layout/stores/media-mode-store'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { textRole } from '@/shared/theme'

const PageContainer = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
`
const TopBar = styled.header`
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-md);
  flex-wrap: wrap;
  padding: var(--space-lg);
`
const Title = styled.h1`
  ${textRole('title-lg')}
`
const SearchForm = styled.form`
  display: flex;
  flex: 1;
  gap: var(--space-sm);
  max-width: 32rem;
`
const ContentArea = styled.div`
  flex: 1;
  overflow-y: auto;
  padding: 0 var(--space-lg) var(--space-lg);
  display: grid;
  align-content: start;
  gap: var(--space-xl);
`
const EmptyState = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-md);
  padding: var(--space-xl) 0;
  color: var(--color-muted-foreground);
`
const EmptyText = styled.p`
  ${textRole('body')}
`

const SCOPE_LABELS: Record<string, string> = MEDIA_TYPE_LABELS

export function SearchPage() {
  const [searchParams, setSearchParams] = useSearchParams()
  const query = searchParams.get('q') ?? ''
  const activeMedia = useMediaModeStore(state => state.activeMedia)
  const scope = searchParams.get('scope') ?? (activeMedia === 'movies' ? 'movies' : 'all')
  const content = useRef<HTMLDivElement>(null)
  const includesMovies = scope === 'movies' || scope === 'all'
  const includesMusic = scope !== 'movies'

  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    const next = new URLSearchParams(searchParams)
    const nextQuery = String(form.get('q') ?? '').trim()
    if (nextQuery) next.set('q', nextQuery)
    else next.delete('q')
    next.set('scope', scope)
    setSearchParams(next)
    if (content.current) content.current.scrollTop = 0
  }

  function toggleScope() {
    setSearchParams(previous => {
      const next = new URLSearchParams(previous)
      next.set('scope', scope === 'all' ? activeMedia : 'all')
      return next
    })
  }

  return (
    <PageContainer>
      <TopBar>
        <Title>Search</Title>
        <SearchForm key={query} role="search" aria-label="Search library" onSubmit={search}>
          <Input name="q" defaultValue={query} aria-label={scope === 'movies' ? 'Search movies' : 'Search library'} />
          <Button type="submit" variant="secondary"><Search size={16} aria-hidden="true" /> Search</Button>
        </SearchForm>
        <Button type="button" variant="ghost" onClick={toggleScope}>
          {scope === 'all' ? 'All media' : SCOPE_LABELS[scope] ?? scope}
          {' · '}
          {scope === 'all' ? `Switch to ${MEDIA_TYPE_LABELS[activeMedia]}` : 'Switch to all'}
        </Button>
      </TopBar>
      <ContentArea ref={content}>
        {!query ? (
          <EmptyState>
            <Search size={32} strokeWidth={1.5} aria-hidden="true" />
            <EmptyText>{scope === 'movies' ? 'Search movies, people, franchises, and your collections.' : 'Search your library.'}</EmptyText>
          </EmptyState>
        ) : (
          <>
            {includesMovies ? <MoviesSearchResults query={query} containerRef={content} /> : null}
            {includesMusic ? <SearchResults query={query} /> : null}
          </>
        )}
      </ContentArea>
    </PageContainer>
  )
}
