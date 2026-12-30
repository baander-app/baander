import styled from 'styled-components'
import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { Card, CardLine, CardLink, CardText, CoverButton, CoverLink } from '@/shared/components/media-cards'
import { useOpenByKey } from '@/shared/hooks/use-open-by-key'
import { ContentText } from '@/shared/typography'
import type { IssueSummary } from '../api/types'
import { useIssueActions } from '../hooks/use-issue-actions'
import { issueFullName, issueLabel } from '../lib/issue-label'
import { isRead, issueProblem, readingProgress } from '../lib/issue-state'
import { issueRoute } from '../lib/reading-routes'
import { IssueCover } from './IssueCover'
import { ReadMark } from './ReadMark'

/** The name of an issue, whose year would be the part that an ellipsis cuts off. */
const IssueLink = styled(CardLink)`
  white-space: normal;
`

interface IssueCardProps {
  issue: IssueSummary
  /** For a list that holds issues of several titles. */
  namesTitle?: boolean
}

/** An issue among others: a click previews it, Enter opens it. */
export function IssueCard({ issue, namesTitle = false }: IssueCardProps) {
  const openByKey = useOpenByKey(issueRoute(issue.publicId))
  const actions = useIssueActions(issue)
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state => state.selectedType === 'issue' && state.selectedId === issue.publicId)
  const { title } = issue.publication
  const { name, caption } = issueLabel(issue)
  const problem = issueProblem(issue.state)
  const progress = readingProgress(issue)

  return (
    <VideoContextActions actions={actions}>
      <Card data-selected={selected} aria-label={namesTitle ? issueFullName(issue) : name}>
        <CoverButton
          type="button"
          aria-label={`Preview ${issueFullName(issue)}`}
          aria-pressed={selected}
          onClick={() => select(issue.publicId, 'issue')}
          onKeyDown={openByKey}
        >
          <IssueCover source={issue.coverUrl} />
        </CoverButton>
        <CardText>
          {namesTitle && (
            <CardLink to={issueRoute(issue.publicId)}>
              <ContentText text={title} textRole="body-sm" />
            </CardLink>
          )}
          {namesTitle && name !== title && <CardLine>{name}</CardLine>}
          {!namesTitle && <IssueLink to={issueRoute(issue.publicId)}>{name}</IssueLink>}
          {caption && <CardLine>{caption}</CardLine>}
          {problem && <CardLine>{problem}</CardLine>}
          {isRead(issue) && <ReadMark />}
          {progress && <CardLine>{progress}</CardLine>}
        </CardText>
      </Card>
    </VideoContextActions>
  )
}

/** An unfinished issue under Continue Reading, where a click goes on reading. */
export function ContinueReadingCard({ issue }: { issue: IssueSummary }) {
  const actions = useIssueActions(issue)
  const { title } = issue.publication
  const { name } = issueLabel(issue)

  return (
    <VideoContextActions actions={actions}>
      <Card aria-label={issueFullName(issue)}>
        <CoverLink to={issueRoute(issue.publicId)} aria-label={`Continue ${issueFullName(issue)}`}>
          <IssueCover source={issue.coverUrl} />
        </CoverLink>
        <CardText>
          <CardLink to={issueRoute(issue.publicId)}>
            <ContentText text={title} textRole="body-sm" />
          </CardLink>
          {name !== title && <CardLine>{name}</CardLine>}
          <CardLine>{readingProgress(issue)}</CardLine>
        </CardText>
      </Card>
    </VideoContextActions>
  )
}
