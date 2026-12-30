import { useRef } from 'react'
import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { leftText, lengthText } from '@/features/spoken-audio/lib/listening'
import { Card, CardLine, CardLink, CardText, CoverButton, NamesLine } from '@/shared/components/media-cards'
import { ContentText } from '@/shared/typography'
import type { ContinuedEpisode } from '../api/types'
import { useEpisodeActions, useEpisodePlayAction } from '../hooks/use-episode-actions'
import { episodeFullName } from '../lib/episode-text'
import { episodeRoute } from '../lib/podcast-routes'
import { PodcastCover } from './PodcastCover'

/** A started episode, or the next one of a show, where a click goes on listening. */
export function ContinueEpisodeCard({ episode }: { episode: ContinuedEpisode }) {
  const cover = useRef<HTMLButtonElement>(null)
  const actions = useEpisodeActions(episode, cover)
  const play = useEpisodePlayAction(episode)

  return (
    <VideoContextActions actions={actions}>
      <Card aria-label={episodeFullName(episode)}>
        <CoverButton
          ref={cover}
          type="button"
          aria-label={`${play.label} ${episodeFullName(episode)}`}
          onClick={play.run}
        >
          <PodcastCover source={episode.coverUrl} />
        </CoverButton>
        <CardText>
          <CardLink to={episodeRoute(episode.publicId)}>
            <ContentText text={episode.title} textRole="body-sm" />
          </CardLink>
          <NamesLine><ContentText text={episode.show.title} textRole="caption" /></NamesLine>
          <CardLine>{leftText(episode) ?? `Up next, ${lengthText(episode.durationMs)}`}</CardLine>
        </CardText>
      </Card>
    </VideoContextActions>
  )
}
