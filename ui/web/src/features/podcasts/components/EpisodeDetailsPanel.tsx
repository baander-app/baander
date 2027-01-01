import type { MouseEvent } from 'react'
import { useMatch } from 'react-router-dom'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { formatFileSize } from '@/features/library/utils/format'
import { Actions, Administration, Facts, Names, Panel } from '@/features/spoken-audio/components/details-styles'
import { FinishedMark } from '@/features/spoken-audio/components/FinishedMark'
import { LabelledLine } from '@/features/spoken-audio/components/LabelledLine'
import { isFinished, leftText, lengthText } from '@/features/spoken-audio/lib/listening'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { Spinner } from '@/shared/components/ui/spinner'
import { ContentText } from '@/shared/typography'
import { useAdministeredEpisode, useEpisode } from '../api/hooks'
import type { EpisodeDetail } from '../api/types'
import { useStartPodcastCorrection } from '../hooks/podcast-correction-context'
import { useEpisodePlayAction, useFinishedMarkActions } from '../hooks/use-episode-actions'
import { dateDoubt, dateText, placeText } from '../lib/episode-text'
import { EPISODE_CORRECTION } from '../lib/podcast-corrections'
import { episodeRoute, showRoute } from '../lib/podcast-routes'
import { FilePath } from './FilePath'
import { PodcastCover } from './PodcastCover'
import { PodcastNotes } from './PodcastNotes'

const Cover = styled(PodcastCover)`
  border-radius: var(--radius-lg);
`

function AdministrationOf({ episode }: { episode: EpisodeDetail }) {
  const start = useStartPodcastCorrection()
  const administered = useAdministeredEpisode(episode.publicId)
  const file = administered.data?.data
  const doubt = file && dateDoubt(file)

  return (
    <Administration aria-label="File and correction">
      {administered.isLoadingError && <RetryNotice message="The file could not be loaded." retry={administered.refetch} />}
      {file && (
        <Names>
          {file.condition === 'awaited' ? (
            <Facts>The file is not on the server, which gets it when somebody plays the episode.</Facts>
          ) : (
            <>
              <FilePath>{file.path}</FilePath>
              <Facts>{formatFileSize(file.size)}</Facts>
            </>
          )}
          {doubt && <Facts>{doubt}</Facts>}
        </Names>
      )}
      {start && (
        <Actions>
          <Button
            variant="outline"
            size="sm"
            onClick={(event: MouseEvent<HTMLButtonElement>) => start({ kind: 'episode', episode }, event.currentTarget)}
          >
            {EPISODE_CORRECTION}
          </Button>
        </Actions>
      )}
    </Administration>
  )
}

function EpisodeDetails({ episode }: { episode: EpisodeDetail }) {
  const { publicId, title, show, description, coverUrl, listening, durationMs } = episode
  const isAdmin = useIsAdmin()
  const isOpen = useMatch(episodeRoute(publicId)) !== null
  const play = useEpisodePlayAction(episode)
  const marks = useFinishedMarkActions(episode)
  const facts = [dateText(episode, 'long'), placeText(episode), lengthText(durationMs), leftText(episode)]
    .filter(fact => fact !== null)

  return (
    <Panel>
      <Cover source={coverUrl} />
      <Names>
        <ContentText text={title} textRole="title" element="h2" />
        <LabelledLine label="From">
          <TextLink to={showRoute(show.publicId)}><ContentText text={show.title} textRole="body-sm" /></TextLink>
        </LabelledLine>
        <Facts>{facts.join(' · ')}</Facts>
        {isFinished(listening) && <FinishedMark />}
      </Names>
      <Actions>
        <Button aria-busy={play.isStarting} onClick={play.run}>
          {play.isStarting && <Spinner size={14} />}
          {play.label}
        </Button>
        {marks.map(({ label, run, disabled }) => (
          <Button key={label} variant="outline" disabled={disabled} onClick={run}>{label}</Button>
        ))}
      </Actions>
      {!isOpen && <TextLink to={episodeRoute(publicId)}>Notes and chapters</TextLink>}
      {!isOpen && description && <PodcastNotes text={description} textRole="body-sm" />}
      {isAdmin && <AdministrationOf episode={episode} />}
    </Panel>
  )
}

export function EpisodeDetailsPanel({ episodeId }: { episodeId: string }) {
  const episode = useEpisode(episodeId)

  if (isGone(episode.error)) return <PageMessage role="status">This episode is no longer in your libraries.</PageMessage>
  if (episode.isLoadingError) return <RetryNotice message="The episode could not be loaded." retry={episode.refetch} />
  if (!episode.data) return <PageMessage role="status">Loading episode…</PageMessage>

  return <EpisodeDetails key={episodeId} episode={episode.data.data} />
}
