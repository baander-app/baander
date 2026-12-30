import { Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { DirectorBrowseLayout } from '@/features/catalog/components/DirectorBrowseLayout'
import { LoadingCovers } from '@/features/spoken-audio/components/LoadingCovers'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { PageMessage } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { useAuthors, useBookSeries } from '../api/hooks'
import { BookGroupCard } from '../components/BookGroupCard'
import { authorRoute, seriesRoute } from '../lib/audiobook-routes'
import type { GroupListParams } from '../query-keys'

const Results = styled.div`
  display: grid;
  gap: var(--space-xl);
`

/** The part of the list that the address asks for. */
function useListing(): GroupListParams {
  const [params] = useSearchParams()
  const { page } = usePageParam()
  const query = params.get('q') ?? ''

  return { page, limit: 50, ...(query === '' ? {} : { q: query }) }
}

interface BookGroupsProps {
  title: string
  /** The groups in the words of a sentence, such as "authors". */
  things: string
  none: string
  groups: ReturnType<typeof useAuthors>
  routeOf: (name: string) => string
}

function BookGroups({ title, things, none, groups, routeOf }: BookGroupsProps) {
  const [params, setParams] = useSearchParams()
  const { changePage, beyond } = usePageParam()
  const query = params.get('q') ?? ''
  const outside = beyond(groups.data?.meta)

  function renderGroups() {
    if (groups.isPending) return <LoadingCovers label={`Loading ${things}`} />
    if (groups.isLoadingError) return <RetryNotice message={`The ${things} could not be loaded.`} retry={groups.refetch} />
    if (groups.data.data.length === 0) {
      return <PageMessage role="status">{query === '' ? none : `No ${things} have this name.`}</PageMessage>
    }

    return (
      <Results>
        <CardGrid>
          {groups.data.data.map(group => <BookGroupCard key={group.name} group={group} route={routeOf(group.name)} />)}
        </CardGrid>
        <Pager label={`Pages of ${things}`} meta={groups.data.meta} onPage={changePage} />
      </Results>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <DirectorBrowseLayout
      title={title}
      query={query}
      searchLabel={`Search ${things}`}
      onSearch={value => setParams(value === '' ? {} : { q: value })}
    >
      {renderGroups()}
    </DirectorBrowseLayout>
  )
}

export function AuthorsPage() {
  const authors = useAuthors(useListing())

  return (
    <BookGroups
      title="Authors"
      things="authors"
      none="No authors yet. They appear here with their audiobooks after a library scan."
      groups={authors}
      routeOf={authorRoute}
    />
  )
}

export function BookSeriesPage() {
  const series = useBookSeries(useListing())

  return (
    <BookGroups
      title="Series"
      things="series"
      none="No series yet. A book belongs to one when its files or folders name it."
      groups={series}
      routeOf={seriesRoute}
    />
  )
}
