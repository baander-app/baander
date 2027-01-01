import { useRef, type MouseEvent } from 'react'
import styled from 'styled-components'
import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { FinishedMark } from '@/features/spoken-audio/components/FinishedMark'
import { PlayIcon } from '@/features/spoken-audio/components/PlayIcon'
import { isFinished, leftText, lengthText } from '@/features/spoken-audio/lib/listening'
import { CardLine, CardLink } from '@/shared/components/media-cards'
import { Button } from '@/shared/components/ui/button'
import { noTextSelection } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import type { Episode } from '../api/types'
import { useEpisodeActions, useEpisodePlayAction } from '../hooks/use-episode-actions'
import { dateText, episodeFullName } from '../lib/episode-text'
import { episodeRoute } from '../lib/podcast-routes'
import { PodcastCover } from './PodcastCover'

const Row = styled.li`
  ${noTextSelection}
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
  min-height: 3.5rem;
  padding: var(--space-xs) var(--space-sm);
  border-radius: var(--radius-md);
  border-inline-start: 3px solid transparent;
  cursor: default;

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 40%, transparent);
  }

  &[data-selected='true'] {
    border-inline-start-color: var(--color-primary);
  }
`

const Cover = styled(PodcastCover)`
  flex-shrink: 0;
  width: 2.5rem;
  border-radius: var(--radius-sm);
`

const Texts = styled.div`
  display: grid;
  flex: 1;
  min-width: 0;
`

const Facts = styled(CardLine)`
  overflow: hidden;
  white-space: nowrap;

  > * {
    flex-shrink: 0;
  }

  > :first-child {
    flex-shrink: 1;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  > * + *::before {
    content: '·';
    margin-inline-end: var(--space-xs);
  }
`

const State = styled.div`
  flex-shrink: 0;
  text-align: end;
`

interface EpisodeRowProps {
  episode: Episode
  /** For a list that holds episodes of several shows. */
  namesShow?: boolean
}

/** An episode among others: a click previews it, its name opens it, and the button plays it. */
export function EpisodeRow({ episode, namesShow = false }: EpisodeRowProps) {
  const { publicId, title, show, number, listening, durationMs } = episode
  const button = useRef<HTMLButtonElement>(null)
  const actions = useEpisodeActions(episode, button)
  const play = useEpisodePlayAction(episode)
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state => state.selectedType === 'podcast-episode' && state.selectedId === publicId)
  const length = leftText(episode) ?? lengthText(durationMs)

  function preview(event: MouseEvent<HTMLElement>) {
    if (!(event.target as Element).closest('a, button')) select(publicId, 'podcast-episode')
  }

  return (
    <VideoContextActions actions={actions}>
      <Row aria-label={episodeFullName(episode)} data-selected={selected} onClick={preview}>
        <Button
          ref={button}
          type="button"
          variant="ghost"
          size="icon"
          aria-label={`${play.label} ${title}`}
          aria-busy={play.isStarting}
          onClick={play.run}
        >
          <PlayIcon action={play} size={16} />
        </Button>
        {namesShow && <Cover source={episode.coverUrl} />}
        <Texts>
          <CardLink to={episodeRoute(publicId)}>
            <ContentText text={title} textRole="body-sm" />
          </CardLink>
          <Facts>
            {namesShow && <ContentText text={show.title} textRole="caption" />}
            <span>{dateText(episode)}</span>
            {number !== null && !namesShow && <span>Episode {number}</span>}
          </Facts>
        </Texts>
        <State>
          {isFinished(listening) ? <FinishedMark /> : length !== null && <CardLine>{length}</CardLine>}
        </State>
      </Row>
    </VideoContextActions>
  )
}
