import type { MouseEvent } from 'react'
import { useMatch } from 'react-router-dom'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { Actions, Administration, Facts, Names, Panel } from '@/features/spoken-audio/components/details-styles'
import { LabelledLine } from '@/features/spoken-audio/components/LabelledLine'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { ContentText } from '@/shared/typography'
import { useAdministeredShow, useShow } from '../api/hooks'
import type { ShowDetail } from '../api/types'
import { useStartPodcastCorrection } from '../hooks/podcast-correction-context'
import { episodeCountText } from '../lib/episode-text'
import { SHOW_CORRECTIONS } from '../lib/podcast-corrections'
import { showRoute } from '../lib/podcast-routes'
import { FilePath } from './FilePath'
import { PodcastCover } from './PodcastCover'
import { PodcastNotes } from './PodcastNotes'

const Cover = styled(PodcastCover)`
  border-radius: var(--radius-lg);
`

function AdministrationOf({ show }: { show: ShowDetail }) {
  const start = useStartPodcastCorrection()
  const administered = useAdministeredShow(show.publicId)
  const folder = administered.data?.data.folder

  return (
    <Administration aria-label="Folder and corrections">
      {administered.isLoadingError && <RetryNotice message="The folder could not be loaded." retry={administered.refetch} />}
      {folder && <FilePath>{folder}</FilePath>}
      <Actions>
        {start && SHOW_CORRECTIONS.map(({ kind, label }) => (
          <Button
            key={kind}
            variant="outline"
            size="sm"
            onClick={(event: MouseEvent<HTMLButtonElement>) => start({ kind, show }, event.currentTarget)}
          >
            {label}
          </Button>
        ))}
      </Actions>
    </Administration>
  )
}

function ShowDetails({ show }: { show: ShowDetail }) {
  const { publicId, title, author, episodeCount, description, coverUrl } = show
  const isAdmin = useIsAdmin()
  const isOpen = useMatch(showRoute(publicId)) !== null

  return (
    <Panel>
      <Cover source={coverUrl} />
      <Names>
        <ContentText text={title} textRole="title" element="h2" />
        {author && <LabelledLine label="By"><ContentText text={author} textRole="body-sm" /></LabelledLine>}
        <Facts>{episodeCountText(episodeCount)}</Facts>
      </Names>
      {!isOpen && <TextLink to={showRoute(publicId)}>All episodes</TextLink>}
      {description && <PodcastNotes text={description} textRole="body-sm" />}
      {isAdmin && <AdministrationOf show={show} />}
    </Panel>
  )
}

export function ShowDetailsPanel({ showId }: { showId: string }) {
  const show = useShow(showId)

  if (isGone(show.error)) return <PageMessage role="status">This show is no longer in your libraries.</PageMessage>
  if (show.isLoadingError) return <RetryNotice message="The show could not be loaded." retry={show.refetch} />
  if (!show.data) return <PageMessage role="status">Loading show…</PageMessage>

  return <ShowDetails key={showId} show={show.data.data} />
}
