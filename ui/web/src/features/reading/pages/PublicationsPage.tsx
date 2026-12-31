import { Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { DirectorBrowseLayout } from '@/features/catalog/components/DirectorBrowseLayout'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { PageMessage } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { usePublications } from '../api/hooks'
import { PublicationCard } from '../components/PublicationCard'

const Results = styled.div`
  display: grid;
  gap: var(--space-xl);
`

export function PublicationsPage() {
  const [params, setParams] = useSearchParams()
  const { page, changePage, beyond } = usePageParam()
  const query = params.get('q') ?? ''
  const titles = usePublications({ page, limit: 50, ...(query === '' ? {} : { q: query }) })
  const outside = beyond(titles.data?.meta)

  function search(value: string) {
    setParams(value === '' ? {} : { q: value })
  }

  function renderTitles() {
    if (titles.isPending) return <LoadingCards label="Loading titles" />
    if (titles.isLoadingError) return <RetryNotice message="Titles could not be loaded." retry={titles.refetch} />
    if (titles.data.data.length === 0) {
      return (
        <PageMessage role="status">
          {query === ''
            ? 'No magazines, newspapers or comics yet. They appear here after a library scan.'
            : 'No title has this name.'}
        </PageMessage>
      )
    }

    return (
      <Results>
        <CardGrid>
          {titles.data.data.map(publication => (
            <PublicationCard key={publication.publicId} publication={publication} />
          ))}
        </CardGrid>
        <Pager label="Pages of titles" meta={titles.data.meta} onPage={changePage} />
      </Results>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <DirectorBrowseLayout
      title="All titles"
      query={query}
      searchLabel="Search titles"
      searchField="Words in the title"
      onSearch={search}
    >
      {renderTitles()}
    </DirectorBrowseLayout>
  )
}
