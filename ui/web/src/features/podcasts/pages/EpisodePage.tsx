import { useParams } from 'react-router-dom'
import styled from 'styled-components'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { BackButton } from '@/features/spoken-audio/components/BackButton'
import { ChapterList } from '@/features/spoken-audio/components/ChapterList'
import { FinishedMark } from '@/features/spoken-audio/components/FinishedMark'
import { Fact, Names, Title } from '@/features/spoken-audio/components/header-styles'
import { LoadingItem } from '@/features/spoken-audio/components/LoadingItem'
import { HeaderActions, ItemHeader, ItemLayout } from '@/features/spoken-audio/components/page-styles'
import { PlayButton } from '@/features/spoken-audio/components/PlayButton'
import { useDetailsBeside } from '@/features/spoken-audio/hooks/use-details-beside'
import { useCurrentChapter } from '@/features/spoken-audio/hooks/use-played-item'
import { isFinished, leftText, lengthText } from '@/features/spoken-audio/lib/listening'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { Page, PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useEpisode } from '../api/hooks'
import type { EpisodeDetail } from '../api/types'
import { PodcastCover } from '../components/PodcastCover'
import { PodcastNotes } from '../components/PodcastNotes'
import { useEpisodePlayAction } from '../hooks/use-episode-actions'
import { dateText } from '../lib/episode-text'
import { PODCASTS_HOME, showRoute } from '../lib/podcast-routes'
import { playEpisode } from '../services/play-episode'

const Cover = styled(PodcastCover)`
  flex-shrink: 0;
  width: 2.5rem;
  border-radius: var(--radius-sm);
`

/** Notes and chapters scroll beside each other where the page is wide, and one after the other where it is not. */
const Parts = styled.div`
  display: grid;
  flex: 1;
  grid-auto-rows: minmax(0, 1fr);
  min-height: 0;

  @container (min-width: 48rem) {
    grid-auto-flow: column;
    grid-auto-columns: minmax(0, 1fr);
  }

  @container (max-width: 48rem) {
    grid-auto-rows: max-content;
    position: relative;
    overflow-y: auto;
  }
`

const Part = styled.section`
  display: flex;
  flex-direction: column;
  gap: var(--space-sm);
  min-width: 0;
  min-height: 0;
`

/** Smaller than the title of the episode, which stands close above it. */
const PartTitle = styled.h2`
  ${textRole('subtitle')}
  margin: 0;
  padding: 0 var(--space-lg);
  font-weight: 600;
`

const Chapters = styled(Part)`
  @container (max-width: 48rem) {
    max-height: 50dvh;
  }
`

const NotesText = styled.div`
  padding: 0 var(--space-lg) var(--space-lg);

  @container (min-width: 48rem) {
    position: relative;
    overflow-y: auto;
  }
`

function OpenedEpisode({ episode }: { episode: EpisodeDetail }) {
  const { publicId, title, show, coverUrl, description, chapters, listening, durationMs } = episode
  useDocumentTitle(title)
  const showDetails = useContextPanelStore(state => state.setSelectedItem)
  const play = useEpisodePlayAction(episode)
  const currentChapter = useCurrentChapter(episode)
  const length = leftText(episode) ?? lengthText(durationMs)

  return (
    <>
      <ItemHeader>
        <BackButton home={PODCASTS_HOME} />
        <Cover source={coverUrl} />
        <Names>
          <Title text={title} textRole="title" element="h1" />
          <TextLink to={showRoute(show.publicId)}><ContentText text={show.title} textRole="body-sm" /></TextLink>
          <Fact>{dateText(episode, 'long')}</Fact>
          {isFinished(listening) ? <FinishedMark /> : length !== null && <Fact>{length}</Fact>}
        </Names>
        <HeaderActions>
          <Button variant="ghost" onClick={() => showDetails({ type: 'podcast-episode', publicId })}>Details</Button>
          <PlayButton action={play} />
        </HeaderActions>
      </ItemHeader>
      <Parts>
        {chapters.length > 0 && (
          <Chapters aria-labelledby="episode-chapters">
            <PartTitle id="episode-chapters">Chapters</PartTitle>
            <ChapterList
              chapters={chapters}
              current={currentChapter}
              onPlay={({ startMs }) => playEpisode(publicId, { fromMs: startMs })}
            />
          </Chapters>
        )}
        <Part aria-labelledby="episode-notes">
          <PartTitle id="episode-notes">Notes</PartTitle>
          <NotesText>
            {description
              ? <PodcastNotes text={description} textRole="body" />
              : <PageMessage>This episode has no notes.</PageMessage>}
          </NotesText>
        </Part>
      </Parts>
    </>
  )
}

export function EpisodePage() {
  const { episodeId = '' } = useParams<{ episodeId: string }>()
  const episode = useEpisode(episodeId)
  useDetailsBeside('podcast-episode', episodeId)

  if (isGone(episode.error)) {
    return (
      <Page>
        <PageMessage role="alert">This episode is no longer in your libraries.</PageMessage>
        <TextLink to={PODCASTS_HOME}>Podcasts</TextLink>
      </Page>
    )
  }

  return (
    <ItemLayout>
      {episode.data && <OpenedEpisode key={episodeId} episode={episode.data.data} />}
      {episode.isPending && <LoadingItem label="Loading episode" />}
      {episode.isLoadingError && (
        <Page><RetryNotice message="The episode could not be loaded." retry={episode.refetch} /></Page>
      )}
    </ItemLayout>
  )
}
