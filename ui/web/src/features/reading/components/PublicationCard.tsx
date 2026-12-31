import { useRef } from 'react'
import { useNavigate } from 'react-router-dom'
import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { ReadMark } from '@/features/reader/components/ReadMark'
import { Card, CardLine, CardLink, CardText, CoverButton } from '@/shared/components/media-cards'
import { useOpenByKey } from '@/shared/hooks/use-open-by-key'
import { ContentText } from '@/shared/typography'
import { usePublicationLove } from '../api/hooks'
import type { Publication } from '../api/types'
import { useReadAll } from '../hooks/use-read-all'
import { issueLabel } from '../lib/issue-label'
import { openPublicationRoute } from '../lib/reading-routes'
import { IssueLine } from './issue-line'
import { IssueName } from './IssueName'

/** A title with its newest issue, which a click previews; Enter and the name open the title. */
export function PublicationCard({ publication }: { publication: Publication }) {
  const { title, latestIssue, issueCount, unreadCount } = publication
  const cover = useRef<HTMLButtonElement>(null)
  const navigate = useNavigate()
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state =>
    state.selectedType === 'issue' && latestIssue !== null && state.selectedId === latestIssue.publicId)
  const route = openPublicationRoute(publication)
  const openByKey = useOpenByKey(route)
  const love = usePublicationLove(publication)
  const readAll = useReadAll(publication, () => cover.current?.focus())
  const actions = [
    { label: 'Open', run: () => navigate(route) },
    { label: love.label, run: love.toggle, disabled: love.disabled },
    ...(readAll.hasUnread ? [{ label: 'Mark all as read', run: readAll.ask }] : []),
  ]

  return (
    <>
      <VideoContextActions actions={actions}>
        <Card data-selected={selected} aria-label={title}>
          <CoverButton
            ref={cover}
            type="button"
            aria-label={`Preview the newest issue of ${title}`}
            aria-pressed={selected}
            disabled={latestIssue === null}
            onClick={() => { if (latestIssue) select(latestIssue.publicId, 'issue') }}
            onKeyDown={openByKey}
          >
            <PrintedCover source={latestIssue?.coverUrl ?? null} />
          </CoverButton>
          <CardText>
            <CardLink to={route}>
              <ContentText text={title} textRole="body-sm" />
            </CardLink>
            {latestIssue && issueLabel(latestIssue).name !== title && (
              <IssueLine><IssueName issue={latestIssue} textRole="caption" /></IssueLine>
            )}
            {latestIssue && unreadCount === 0 && <ReadMark />}
            {issueCount > 1 && unreadCount > 0 && <CardLine>{unreadCount} unread</CardLine>}
          </CardText>
        </Card>
      </VideoContextActions>
      {readAll.dialog}
    </>
  )
}
