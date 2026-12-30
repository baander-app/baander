import { LoadingCovers } from '@/features/spoken-audio/components/LoadingCovers'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { PageHeader, PageMessage, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { ContentText } from '@/shared/typography'
import { useEpisodes, useShows } from '../../api/hooks'
import { showsNamedRoute } from '../../lib/podcast-routes'
import { EpisodeList } from '../EpisodeList'
import { EpisodeRow } from '../EpisodeRow'
import { ShowCard } from '../ShowCard'

const SHOWS_SHOWN = 12
const EPISODES_SHOWN = 50

/** The shows and episodes that the general search finds. */
export function PodcastSearchResults({ query }: { query: string }) {
  const shows = useShows({ q: query, limit: SHOWS_SHOWN })
  const episodes = useEpisodes({ q: query, limit: EPISODES_SHOWN })

  if (shows.isPending || episodes.isPending) return <LoadingCovers label="Searching podcasts" />
  if (shows.isLoadingError || episodes.isLoadingError) {
    const retry = () => Promise.all([shows.refetch(), episodes.refetch()])
    return <RetryNotice message="Podcasts could not be searched." retry={retry} />
  }
  if (shows.data.data.length === 0 && episodes.data.data.length === 0) {
    return (
      <Section aria-label="Podcasts">
        <PageMessage role="status">No podcasts for “<ContentText text={query} textRole="body" />”.</PageMessage>
      </Section>
    )
  }
  const { total } = episodes.data.meta

  return (
    <>
      {shows.data.data.length > 0 && (
        <Section aria-labelledby="found-shows">
          <PageHeader>
            <SectionTitle id="found-shows">Podcast shows</SectionTitle>
            <TextLink to={showsNamedRoute(query)}>All matching shows</TextLink>
          </PageHeader>
          <CardGrid>{shows.data.data.map(show => <ShowCard key={show.publicId} show={show} />)}</CardGrid>
        </Section>
      )}
      {episodes.data.data.length > 0 && (
        <Section aria-labelledby="found-episodes">
          <SectionTitle id="found-episodes">Podcast episodes</SectionTitle>
          <EpisodeList>
            {episodes.data.data.map(episode => <EpisodeRow key={episode.publicId} episode={episode} namesShow />)}
          </EpisodeList>
          {total > EPISODES_SHOWN && (
            <PageMessage>These are the newest {EPISODES_SHOWN} of {total.toLocaleString()} episodes. Add a word to find fewer.</PageMessage>
          )}
        </Section>
      )}
    </>
  )
}
