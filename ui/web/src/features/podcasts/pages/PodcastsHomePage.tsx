import styled from 'styled-components'
import { LoadingCovers } from '@/features/spoken-audio/components/LoadingCovers'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageHeader, PageMessage, PageTitle, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { useContinueListening, useEpisodes, useShows } from '../api/hooks'
import { BroughtListNotice } from '../components/BroughtListNotice'
import { ContinueEpisodeCard } from '../components/ContinueEpisodeCard'
import { EpisodeList } from '../components/EpisodeList'
import { EpisodeRow } from '../components/EpisodeRow'
import { LoadingEpisodes } from '../components/LoadingEpisodes'
import { NoPodcasts } from '../components/NoPodcasts'
import { ShowCard } from '../components/ShowCard'
import { SubscribeButton } from '../components/SubscribeButton'
import { SubscribingProvider } from '../components/SubscribingProvider'
import { SHOWS_ROUTE } from '../lib/podcast-routes'

const STARTED = { page: 1, limit: 50 }
const NEWEST = { page: 1, limit: 20 }
const SHOWS = { page: 1, limit: 24, sort: 'latest_desc' } as const

const RowItem = styled.div`
  display: grid;
  flex: 0 0 9.5rem;
  min-width: 0;
`

function ContinueListening() {
  const { data, isPending, isLoadingError, refetch } = useContinueListening(STARTED)

  if (isPending) return <LoadingCovers label="Loading the episodes you started" />
  if (isLoadingError) return <RetryNotice message="The episodes you started could not be loaded." retry={refetch} />
  if (data.data.length === 0) return <PageMessage>Nothing to continue yet.</PageMessage>

  return (
    <HorizontalScrollRow>
      {data.data.map(episode => <RowItem key={episode.publicId}><ContinueEpisodeCard episode={episode} /></RowItem>)}
    </HorizontalScrollRow>
  )
}

function NewestEpisodes() {
  const { data, isPending, isLoadingError, refetch } = useEpisodes(NEWEST)

  if (isPending) return <LoadingEpisodes label="Loading episodes" />
  if (isLoadingError) return <RetryNotice message="Episodes could not be loaded." retry={refetch} />
  if (data.data.length === 0) return <NoPodcasts />

  return (
    <EpisodeList aria-label="Newest episodes">
      {data.data.map(episode => <EpisodeRow key={episode.publicId} episode={episode} namesShow />)}
    </EpisodeList>
  )
}

function Shows() {
  const { data, isPending, isLoadingError, refetch } = useShows(SHOWS)

  if (isPending) return <LoadingCovers label="Loading shows" />
  if (isLoadingError) return <RetryNotice message="Shows could not be loaded." retry={refetch} />
  if (data.data.length === 0) return <PageMessage>No shows yet.</PageMessage>

  return <CardGrid>{data.data.map(show => <ShowCard key={show.publicId} show={show} />)}</CardGrid>
}

export function PodcastsHomePage() {
  const newest = useEpisodes(NEWEST)
  // Without episodes the button stands beside the sentence that asks for the first podcast.
  const isSubscribingBelow = newest.isPending || newest.data?.data.length === 0

  return (
    <SubscribingProvider>
      <Page>
        <div>
          <PageHeader>
            <PageTitle>Podcasts</PageTitle>
            {!isSubscribingBelow && <SubscribeButton />}
          </PageHeader>
          <BroughtListNotice />
        </div>
        <Section aria-labelledby="continue-listening">
          <SectionTitle id="continue-listening">Continue Listening</SectionTitle>
          <ContinueListening />
        </Section>
        <Section aria-labelledby="newest-episodes">
          <SectionTitle id="newest-episodes">Newest episodes</SectionTitle>
          <NewestEpisodes />
        </Section>
        <Section aria-labelledby="podcast-shows">
          <PageHeader>
            <SectionTitle id="podcast-shows">Shows</SectionTitle>
            <TextLink to={SHOWS_ROUTE}>All shows</TextLink>
          </PageHeader>
          <Shows />
        </Section>
      </Page>
    </SubscribingProvider>
  )
}
