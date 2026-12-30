import type { ReactNode } from 'react'
import styled from 'styled-components'
import { LoadingCovers } from '@/features/spoken-audio/components/LoadingCovers'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageHeader, PageMessage, PageTitle, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { useAudiobooks, useAuthors, useBookSeries, useContinueListening } from '../api/hooks'
import { BookCard, ContinueListeningCard } from '../components/BookCard'
import { BookGroupCard } from '../components/BookGroupCard'
import { AUTHORS_ROUTE, authorRoute, LAST_ADDED_ROUTE, SERIES_ROUTE, seriesRoute } from '../lib/audiobook-routes'

const STARTED = { page: 1, limit: 50 }
const LAST_ADDED = { page: 1, limit: 12, sort: 'added_desc' } as const
const FIRST_GROUPS = { page: 1, limit: 12 }

const RowItem = styled.div`
  display: grid;
  flex: 0 0 9.5rem;
  min-width: 0;
`

interface ShelfProps {
  id: string
  title: string
  all?: { label: string; route: string }
  children: ReactNode
}

function Shelf({ id, title, all, children }: ShelfProps) {
  return (
    <Section aria-labelledby={id}>
      <PageHeader>
        <SectionTitle id={id}>{title}</SectionTitle>
        {all && <TextLink to={all.route}>{all.label}</TextLink>}
      </PageHeader>
      {children}
    </Section>
  )
}

function ContinueListening() {
  const { data, isPending, isLoadingError, refetch } = useContinueListening(STARTED)

  if (isPending) return <LoadingCovers label="Loading the audiobooks you started" />
  if (isLoadingError) return <RetryNotice message="The audiobooks you started could not be loaded." retry={refetch} />
  if (data.data.length === 0) return <PageMessage>Nothing to continue yet.</PageMessage>

  return (
    <HorizontalScrollRow>
      {data.data.map(book => <RowItem key={book.publicId}><ContinueListeningCard book={book} /></RowItem>)}
    </HorizontalScrollRow>
  )
}

function LastAdded() {
  const { data, isPending, isLoadingError, refetch } = useAudiobooks(LAST_ADDED)

  if (isPending) return <LoadingCovers label="Loading audiobooks" />
  if (isLoadingError) return <RetryNotice message="Audiobooks could not be loaded." retry={refetch} />
  if (data.data.length === 0) {
    return <PageMessage>No audiobooks yet. They appear here after a library scan.</PageMessage>
  }

  return <CardGrid>{data.data.map(book => <BookCard key={book.publicId} book={book} />)}</CardGrid>
}

interface GroupShelfProps extends Omit<ShelfProps, 'children'> {
  groups: ReturnType<typeof useAuthors>
  routeOf: (name: string) => string
}

/** Not every library has series, so a shelf of groups appears only when there is one. */
function GroupShelf({ groups: { data, isLoadingError, refetch }, routeOf, ...shelf }: GroupShelfProps) {
  if (isLoadingError) {
    return <Shelf {...shelf}><RetryNotice message={`${shelf.title} could not be loaded.`} retry={refetch} /></Shelf>
  }
  if (!data || data.data.length === 0) return null

  return (
    <Shelf {...shelf}>
      <CardGrid>
        {data.data.map(group => <BookGroupCard key={group.name} group={group} route={routeOf(group.name)} />)}
      </CardGrid>
    </Shelf>
  )
}

export function AudiobooksHomePage() {
  const series = useBookSeries(FIRST_GROUPS)
  const authors = useAuthors(FIRST_GROUPS)

  return (
    <Page>
      <PageTitle>Audiobooks</PageTitle>
      <Shelf id="continue-listening" title="Continue Listening"><ContinueListening /></Shelf>
      <Shelf id="last-added" title="Recently added" all={{ label: 'All audiobooks', route: LAST_ADDED_ROUTE }}>
        <LastAdded />
      </Shelf>
      <GroupShelf
        id="audiobook-series"
        title="Series"
        all={{ label: 'All series', route: SERIES_ROUTE }}
        groups={series}
        routeOf={seriesRoute}
      />
      <GroupShelf
        id="audiobook-authors"
        title="Authors"
        all={{ label: 'All authors', route: AUTHORS_ROUTE }}
        groups={authors}
        routeOf={authorRoute}
      />
    </Page>
  )
}
