import { Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { DirectorBrowseLayout } from '@/features/catalog/components/DirectorBrowseLayout'
import { LoadingCovers } from '@/features/spoken-audio/components/LoadingCovers'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { PageMessage } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { SortSelect } from '@/shared/components/ui/sort-select'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { useShows } from '../api/hooks'
import type { ShowOrder } from '../api/types'
import { ShowCard } from '../components/ShowCard'
import { HOW_EPISODES_ARRIVE } from '../lib/podcast-text'

const ORDERS: { value: ShowOrder; label: string }[] = [
  { value: 'title_asc', label: 'Title' },
  { value: 'latest_desc', label: 'Newest episode' },
]

const Results = styled.div`
  display: grid;
  gap: var(--space-xl);
`

const Order = styled.div`
  margin-bottom: var(--space-md);
`

export function ShowsPage() {
  const [params, setParams] = useSearchParams()
  const { page, changePage, beyond } = usePageParam()
  const query = params.get('q') ?? ''
  const { value: sort } = ORDERS.find(({ value }) => value === params.get('sort')) ?? ORDERS[0]
  const shows = useShows({ page, limit: 50, sort, ...(query === '' ? {} : { q: query }) })
  const outside = beyond(shows.data?.meta)

  /** Another list begins at its first page. */
  function change(name: 'q' | 'sort', value: string) {
    const next = new URLSearchParams(params)
    next.delete('page')
    if (value === '') next.delete(name)
    else next.set(name, value)
    setParams(next)
  }

  function renderShows() {
    if (shows.isPending) return <LoadingCovers label="Loading shows" />
    if (shows.isLoadingError) return <RetryNotice message="Shows could not be loaded." retry={shows.refetch} />
    if (shows.data.data.length === 0) {
      return (
        <PageMessage role="status">
          {query === '' ? HOW_EPISODES_ARRIVE : 'No show has these words in its title or the name of its author.'}
        </PageMessage>
      )
    }

    return (
      <Results>
        <CardGrid>{shows.data.data.map(show => <ShowCard key={show.publicId} show={show} />)}</CardGrid>
        <Pager label="Pages of shows" meta={shows.data.meta} onPage={changePage} />
      </Results>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <DirectorBrowseLayout title="All shows" query={query} searchLabel="Search shows" onSearch={value => change('q', value)}>
      <Order><SortSelect options={ORDERS} value={sort} onChange={value => change('sort', value)} /></Order>
      {renderShows()}
    </DirectorBrowseLayout>
  )
}
