import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { ContentText } from '@/shared/typography'
import type { Publication } from '../api/types'
import { useOpenByKey } from '../hooks/use-open-by-key'
import { issueLabel } from '../lib/issue-label'
import { openPublicationRoute } from '../lib/reading-routes'
import { Card, CardLine, CardLink, CardText, CoverButton } from './card-styles'
import { IssueCover } from './IssueCover'
import { ReadMark } from './ReadMark'

/** A title with its newest issue, which a click previews; Enter and the name open the title. */
export function PublicationCard({ publication }: { publication: Publication }) {
  const { title, latestIssue, issueCount, unreadCount } = publication
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state =>
    state.selectedType === 'issue' && latestIssue !== null && state.selectedId === latestIssue.publicId)
  const route = openPublicationRoute(publication)
  const openByKey = useOpenByKey(route)
  const newest = latestIssue && issueLabel(latestIssue).name

  return (
    <Card data-selected={selected} aria-label={title}>
      <CoverButton
        type="button"
        aria-label={`Preview the newest issue of ${title}`}
        aria-pressed={selected}
        disabled={latestIssue === null}
        onClick={() => { if (latestIssue) select(latestIssue.publicId, 'issue') }}
        onKeyDown={openByKey}
      >
        <IssueCover source={latestIssue?.coverUrl ?? null} />
      </CoverButton>
      <CardText>
        <CardLink to={route}>
          <ContentText text={title} textRole="body-sm" />
        </CardLink>
        {newest && newest !== title && <CardLine>{newest}</CardLine>}
        {latestIssue && unreadCount === 0 && <ReadMark />}
        {issueCount > 1 && unreadCount > 0 && <CardLine>{unreadCount} unread</CardLine>}
      </CardText>
    </Card>
  )
}
