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
import { BroughtListNotice } from '../components/BroughtListNotice'
import { NoPodcasts } from '../components/NoPodcasts'
import { SaveSubscriptions } from '../components/SaveSubscriptions'
import { ShowCard } from '../components/ShowCard'
import { SubscribeButton } from '../components/SubscribeButton'
import { SubscribingProvider } from '../components/SubscribingProvider'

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

const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-sm);
`

export function ShowsPage() {
  const [params, setParams] = useSearchParams()
  const { page, changePage, beyond } = usePageParam()
  const query = params.get('q') ?? ''
  const { value: sort } = ORDERS.find(({ value }) => value === params.get('sort')) ?? ORDERS[0]
  const shows = useShows({ page, limit: 50, sort, ...(query === '' ? {} : { q: query }) })
  const outside = beyond(shows.data?.meta)
  // Another order, page or search comes from a page that has shows, and its button stays while they are read.
  const isFirstRead = shows.isPending && params.toString() === ''
  // Without shows the button stands beside the sentence that asks for the first podcast.
  const isSubscribingBelow = isFirstRead || (query === '' && shows.data?.data.length === 0)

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
      return query === ''
        ? <NoPodcasts />
        : <PageMessage role="status">No show has these words in its title or the name of its author.</PageMessage>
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
    <SubscribingProvider>
      <DirectorBrowseLayout
        title="All shows"
        actions={(
          <Actions>
            <SaveSubscriptions />
            {!isSubscribingBelow && <SubscribeButton />}
          </Actions>
        )}
        notice={<BroughtListNotice />}
        query={query}
        searchLabel="Search shows"
        onSearch={value => change('q', value)}
      >
        <Order><SortSelect options={ORDERS} value={sort} onChange={value => change('sort', value)} /></Order>
        {renderShows()}
      </DirectorBrowseLayout>
    </SubscribingProvider>
  )
}
