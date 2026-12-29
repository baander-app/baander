import styled from 'styled-components'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { useContinueReading, usePublications } from '../api/hooks'
import { CardGrid } from '../components/card-styles'
import { ContinueReadingCard } from '../components/IssueCard'
import { PublicationCard } from '../components/PublicationCard'
import { LoadingCards, ReadingFailure } from '../components/ReadingNotices'
import { Page, PageHeader, PageTitle, ReadingMessage, Section, SectionTitle, TextLink } from '../components/reading-page-styles'
import { PUBLICATIONS_ROUTE } from '../lib/reading-routes'

const UNFINISHED = { page: 1, limit: 50 }
const TITLES = { page: 1, limit: 24 }

const RowItem = styled.div`
  display: grid;
  flex: 0 0 9.5rem;
  min-width: 0;
`

function ContinueReading() {
  const { data, isPending, isLoadingError, refetch } = useContinueReading(UNFINISHED)

  if (isPending) return <LoadingCards label="Loading the issues you are reading" />
  if (isLoadingError) return <ReadingFailure message="The issues you are reading could not be loaded." retry={refetch} />
  if (data.data.length === 0) return <ReadingMessage>Nothing to continue yet.</ReadingMessage>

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
  if (isLoadingError) return <ReadingFailure message="Titles could not be loaded." retry={refetch} />
  if (data.data.length === 0) {
    return <ReadingMessage>No magazines or newspapers yet. They appear here after a library scan.</ReadingMessage>
  }

  return (
    <CardGrid>
      {data.data.map(publication => <PublicationCard key={publication.publicId} publication={publication} />)}
    </CardGrid>
  )
}

export function ReadingHomePage() {
  return (
    <Page>
      <PageTitle>Reading</PageTitle>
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
    </Page>
  )
}
