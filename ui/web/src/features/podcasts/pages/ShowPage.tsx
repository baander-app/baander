import { Navigate, useParams, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { BackButton } from '@/features/spoken-audio/components/BackButton'
import { Fact, Header, Names, Title } from '@/features/spoken-audio/components/header-styles'
import { useDetailsBeside } from '@/features/spoken-audio/hooks/use-details-beside'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { Page, PageMessage, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { SearchForm } from '@/shared/components/search-form'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { SortSelect } from '@/shared/components/ui/sort-select'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { ContentText } from '@/shared/typography'
import { useEpisodesOf, useOrderShow, useShow } from '../api/hooks'
import type { ShowDetail } from '../api/types'
import { EpisodeList } from '../components/EpisodeList'
import { EpisodeRow } from '../components/EpisodeRow'
import { LoadingEpisodes } from '../components/LoadingEpisodes'
import { PodcastCover } from '../components/PodcastCover'
import { ShowMenu } from '../components/ShowMenu'
import { ShowMessages } from '../components/ShowMessages'
import { ShowSpeed } from '../components/ShowSpeed'
import { bySeason, episodeCountText } from '../lib/episode-text'
import { SHOWS_ROUTE } from '../lib/podcast-routes'
import { unansweredText } from '../lib/podcast-text'
import { canEndSubscription } from '../lib/subscriptions'

const EPISODES_PER_PAGE = 50

const NEWEST = 'newest'
const OLDEST = 'oldest'
const ORDERS = [
  { value: NEWEST, label: 'Newest first' },
  { value: OLDEST, label: 'Oldest first' },
]

const ShowHeader = styled(Header)`
  @media (max-width: 32rem) {
    flex-wrap: wrap;
  }
`

/** On a phone the buttons stand below the names, which need the line. */
const Buttons = styled.div`
  display: flex;
  gap: var(--space-sm);

  @media (max-width: 32rem) {
    flex-basis: 100%;
  }
`

const Cover = styled(PodcastCover)`
  flex-shrink: 0;
  width: 2.5rem;
  border-radius: var(--radius-sm);
`

const Tools = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`

function Order({ show, onOrdered }: { show: ShowDetail; onOrdered: () => void }) {
  const order = useOrderShow(show.publicId, onOrdered)
  const oldestFirst = order.isPending ? order.variables : show.choice.oldestFirst

  return (
    <SortSelect
      options={ORDERS}
      value={oldestFirst ? OLDEST : NEWEST}
      onChange={value => order.mutate(value === OLDEST)}
    />
  )
}

function Episodes({ show, query }: { show: ShowDetail; query: string }) {
  const { page, changePage, beyond } = usePageParam()
  const episodes = useEpisodesOf(show.publicId, {
    page,
    limit: EPISODES_PER_PAGE,
    ...(query === '' ? {} : { q: query }),
  })

  if (episodes.isPending) return <LoadingEpisodes label="Loading episodes" />
  if (episodes.isLoadingError) return <RetryNotice message="Episodes could not be loaded." retry={episodes.refetch} />
  const outside = beyond(episodes.data.meta)
  if (outside) return <Navigate to={outside} replace />
  if (episodes.data.data.length === 0) {
    return (
      <PageMessage role="status">
        {query === '' ? 'This show has no episodes yet.' : 'No episode of this show has these words in its title.'}
      </PageMessage>
    )
  }

  return (
    <>
      {bySeason(episodes.data.data).map(({ season, episodes: ofSeason }) => {
        const name = season === null ? 'Episodes' : `Season ${season}`
        return (
          <Section key={ofSeason[0].publicId} aria-label={name}>
            {season !== null && <SectionTitle>{name}</SectionTitle>}
            <EpisodeList>
              {ofSeason.map(episode => <EpisodeRow key={episode.publicId} episode={episode} />)}
            </EpisodeList>
          </Section>
        )
      })}
      <Pager label="Pages of episodes" meta={episodes.data.meta} onPage={changePage} />
    </>
  )
}

function OpenedShow({ show }: { show: ShowDetail }) {
  const { publicId, title, author, episodeCount, coverUrl, feed } = show
  useDocumentTitle(title)
  const isAdmin = useIsAdmin()
  const [params, setParams] = useSearchParams()
  const query = params.get('q') ?? ''
  const showDetails = useContextPanelStore(state => state.setSelectedItem)

  /** Another order begins at its first page. */
  function toFirstPage() {
    if (params.has('page')) setParams(query === '' ? {} : { q: query })
  }

  return (
    <>
      <ShowHeader>
        <BackButton home={SHOWS_ROUTE} />
        <Cover source={coverUrl} />
        <Names>
          <Title text={title} textRole="title" element="h1" />
          {author && <Fact><ContentText text={author} textRole="caption" /></Fact>}
          <Fact>{episodeCountText(episodeCount)}</Fact>
          {feed?.unansweredSince && <Fact>{unansweredText(feed.unansweredSince)}</Fact>}
        </Names>
        <Buttons>
          <Button variant="ghost" onClick={() => showDetails({ type: 'podcast-show', publicId })}>Details</Button>
          {canEndSubscription(show, isAdmin) && <ShowMenu show={show} />}
        </Buttons>
      </ShowHeader>
      <Tools>
        <SearchForm
          label="Search this show"
          field="Words of a title"
          query={query}
          onSearch={words => setParams(words === '' ? {} : { q: words })}
        />
        <Order show={show} onOrdered={toFirstPage} />
        <ShowSpeed show={show} />
        <ShowMessages show={show} />
      </Tools>
      <Episodes show={show} query={query} />
    </>
  )
}

export function ShowPage() {
  const { showId = '' } = useParams<{ showId: string }>()
  const show = useShow(showId)
  useDetailsBeside('podcast-show', showId)

  if (isGone(show.error)) {
    return (
      <Page>
        <PageMessage role="alert">This show is no longer in your libraries.</PageMessage>
        <TextLink to={SHOWS_ROUTE}>All shows</TextLink>
      </Page>
    )
  }

  return (
    <Page>
      {show.data && <OpenedShow key={showId} show={show.data.data} />}
      {show.isPending && (
        <>
          <Skeleton style={{ width: '20rem', maxWidth: '100%', height: '2.5rem' }} />
          <LoadingEpisodes label="Loading show" />
        </>
      )}
      {show.isLoadingError && <RetryNotice message="The show could not be loaded." retry={show.refetch} />}
    </Page>
  )
}
