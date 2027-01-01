import { useRef } from 'react'
import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { PlayCover } from '@/features/spoken-audio/components/PlayCover'
import { leftText, lengthText } from '@/features/spoken-audio/lib/listening'
import { Card, CardLine, CardLink, CardText, NamesLine } from '@/shared/components/media-cards'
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
  const extent = episode.isNext
    ? ['Up next', lengthText(episode.durationMs)].filter(part => part !== null).join(', ')
    : leftText(episode)

  return (
    <VideoContextActions actions={actions}>
      <Card aria-label={episodeFullName(episode)}>
        <PlayCover ref={cover} action={play} name={episodeFullName(episode)}>
          <PodcastCover source={episode.coverUrl} />
        </PlayCover>
        <CardText>
          <CardLink to={episodeRoute(episode.publicId)}>
            <ContentText text={episode.title} textRole="body-sm" />
          </CardLink>
          <NamesLine><ContentText text={episode.show.title} textRole="caption" /></NamesLine>
          {extent !== null && <CardLine>{extent}</CardLine>}
        </CardText>
      </Card>
    </VideoContextActions>
  )
}
