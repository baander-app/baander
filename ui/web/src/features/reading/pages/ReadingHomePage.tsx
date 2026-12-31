import { useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageHeader, PageTitle, PageMessage, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { SearchForm } from '@/shared/components/search-form'
import { useContinueReading, useFreshPageSearch, usePublications } from '../api/hooks'
import { ContinueReadingCard } from '../components/IssueCard'
import { PublicationCard } from '../components/PublicationCard'
import { PageSearchResults } from '../components/search/PageSearchResults'
import { PUBLICATIONS_ROUTE } from '../lib/reading-routes'
import { MAX_QUERY_LENGTH } from '../lib/search-text'

const UNFINISHED = { page: 1, limit: 50 }
const TITLES = { page: 1, limit: 24, sort: 'loved_desc' } as const

const RowItem = styled.div`
  display: grid;
  flex: 0 0 9.5rem;
  min-width: 0;
`

function ContinueReading() {
  const { data, isPending, isLoadingError, refetch } = useContinueReading(UNFINISHED)

  if (isPending) return <LoadingCards label="Loading the issues you are reading" />
  if (isLoadingError) return <RetryNotice message="The issues you are reading could not be loaded." retry={refetch} />
  if (data.data.length === 0) return <PageMessage>Nothing to continue yet.</PageMessage>

  return (
    <HorizontalScrollRow>
      {data.data.map(issue => (
        <RowItem key={issue.publicId}>
          <ContinueReadingCard issue={issue} />
        </RowItem>
      ))}
    </HorizontalScrollRow>
  )
}

function Titles() {
  const { data, isPending, isLoadingError, refetch } = usePublications(TITLES)

  if (isPending) return <LoadingCards label="Loading titles" />
  if (isLoadingError) return <RetryNotice message="Titles could not be loaded." retry={refetch} />
  if (data.data.length === 0) {
    return <PageMessage>No magazines, newspapers or comics yet. They appear here after a library scan.</PageMessage>
  }

  return (
    <CardGrid>
      {data.data.map(publication => <PublicationCard key={publication.publicId} publication={publication} />)}
    </CardGrid>
  )
}

function Shelves() {
  return (
    <>
      <Section aria-labelledby="continue-reading">
        <SectionTitle id="continue-reading">Continue Reading</SectionTitle>
        <ContinueReading />
      </Section>
      <Section aria-labelledby="reading-titles">
        <PageHeader>
          <SectionTitle id="reading-titles">Titles</SectionTitle>
          <TextLink to={PUBLICATIONS_ROUTE}>All titles</TextLink>
        </PageHeader>
        <Titles />
      </Section>
    </>
  )
}

/** The words that are searched stand in the address, so that Back returns to them from the reader. */
export function ReadingHomePage() {
  const [params, setParams] = useSearchParams()
  const query = params.get('q') ?? ''
  const askAfresh = useFreshPageSearch()
  const search = (words: string) => {
    if (words !== '') askAfresh(words)
    setParams(words === '' ? {} : { q: words })
  }

  return (
    <Page>
      <PageHeader>
        <PageTitle>Reading</PageTitle>
        <SearchForm
          label="Search the pages of all issues"
          field="Words on the pages"
          query={query}
          maxLength={MAX_QUERY_LENGTH}
          onSearch={search}
        />
      </PageHeader>
      {query === '' ? <Shelves /> : <PageSearchResults query={query} />}
    </Page>
  )
}
