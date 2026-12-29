import { Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { DirectorBrowseLayout } from '@/features/catalog/components/DirectorBrowseLayout'
import { usePublications } from '../api/hooks'
import { CardGrid } from '../components/card-styles'
import { PublicationCard } from '../components/PublicationCard'
import { LoadingCards, ReadingFailure } from '../components/ReadingNotices'
import { ReadingPager } from '../components/ReadingPager'
import { ReadingMessage } from '../components/reading-page-styles'
import { usePageParam } from '../hooks/use-page-param'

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
    if (titles.isLoadingError) return <ReadingFailure message="Titles could not be loaded." retry={titles.refetch} />
    if (titles.data.data.length === 0) {
      return (
        <ReadingMessage role="status">
          {query === ''
            ? 'No magazines or newspapers yet. They appear here after a library scan.'
            : 'No title has this name.'}
        </ReadingMessage>
      )
    }

    return (
      <Results>
        <CardGrid>
          {titles.data.data.map(publication => (
            <PublicationCard key={publication.publicId} publication={publication} />
          ))}
        </CardGrid>
        <ReadingPager label="Pages of titles" meta={titles.data.meta} onPage={changePage} />
      </Results>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <DirectorBrowseLayout title="All titles" query={query} searchLabel="Search titles" onSearch={search}>
      {renderTitles()}
    </DirectorBrowseLayout>
  )
}
