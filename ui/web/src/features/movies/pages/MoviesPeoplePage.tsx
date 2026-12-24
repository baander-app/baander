import { useRef, type MouseEvent } from 'react'
import { Link, Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { ContentText } from '@/shared/typography'
import { focusVisibleRing } from '@/shared/theme'
import { PersonPortrait } from '@/features/catalog/components/PersonPortrait'
import { PaginatedGrid } from '@/features/catalog/components/PaginatedGrid'
import {
  DirectorBrowseEmpty,
  DirectorBrowseError,
  DirectorBrowseLayout,
  DirectorBrowseLoading,
} from '@/features/catalog/components/DirectorBrowseLayout'
import { useMoviePeople } from '../api/browse-api'
import { useMovieBrowseOrigin } from '../hooks/use-movie-browse-origin'

const PersonLink = styled(Link)`
  display: grid;
  align-content: start;
  min-width: 0;
  gap: var(--space-sm);
  padding: var(--space-md);
  border-radius: var(--radius-lg);
  border: 1px solid var(--color-border);
  color: var(--color-foreground);
  background: var(--color-card);
  text-decoration: none;
  overflow-wrap: anywhere;
  ${focusVisibleRing}
`

export function MoviesPeoplePage() {
  const [params, setParams] = useSearchParams()
  const container = useRef<HTMLElement>(null)
  const requested = Number(params.get('page') ?? 1)
  const page = Number.isSafeInteger(requested) && requested > 0 ? requested : 1
  const query = params.get('q') ?? ''
  const people = useMoviePeople(query, page)
  const { rememberResult } = useMovieBrowseOrigin(container, !people.isPending && !people.isLoadingError)
  const meta = people.data?.meta

  function change(name: string, value: string) {
    setParams(previous => {
      const next = new URLSearchParams(previous)
      next.delete('page')
      if (value) next.set(name, value)
      else next.delete(name)
      return next
    })
    if (container.current) container.current.scrollTop = 0
  }

  function remember(event: MouseEvent<HTMLAnchorElement>, publicId: string) {
    if (event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
      rememberResult(publicId)
    }
  }

  if (meta && !people.isPending && page > Math.max(1, meta.last_page)) {
    const next = new URLSearchParams(params)
    next.set('page', String(Math.max(1, meta.last_page)))
    return <Navigate to={{ search: next.toString() }} replace />
  }

  return (
    <DirectorBrowseLayout
      title="Movie people"
      query={query}
      searchLabel="Search movie people"
      onSearch={value => change('q', value)}
      containerRef={container}
    >
      {people.isPending ? <DirectorBrowseLoading /> : people.isLoadingError ? (
        <DirectorBrowseError retry={people.refetch} />
      ) : people.data?.data.length ? (
        <PaginatedGrid
          pagination={{ currentPage: page, lastPage: meta?.last_page ?? 1, total: meta?.total ?? 0 }}
          onPageChange={value => change('page', String(value))}
        >
          {people.data.data.map(person => (
            <PersonLink
              key={person.publicId}
              to={`/people/${person.publicId}`}
              data-result-id={person.publicId}
              onClick={event => remember(event, person.publicId)}
            >
              <PersonPortrait url={person.profileUrl} />
              <ContentText text={person.name} textRole="body" element="h2" />
            </PersonLink>
          ))}
        </PaginatedGrid>
      ) : <DirectorBrowseEmpty>{query ? 'No movie people match this search.' : 'No people with available movie credits yet.'}</DirectorBrowseEmpty>}
    </DirectorBrowseLayout>
  )
}
