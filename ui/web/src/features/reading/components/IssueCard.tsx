import type { KeyboardEvent } from 'react'
import { useNavigate } from 'react-router-dom'
import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { ContentText } from '@/shared/typography'
import type { IssueSummary } from '../api/types'
import { useIssueActions } from '../hooks/use-issue-actions'
import { issueFullName, issueLabel } from '../lib/issue-label'
import { isRead, issueProblem, readingProgress } from '../lib/issue-state'
import { issueRoute } from '../lib/reading-routes'
import { Card, CardLine, CardLink, CardText, CoverButton, CoverLink, IssueLink } from './card-styles'
import { IssueCover } from './IssueCover'
import { ReadMark } from './ReadMark'

/** An issue among the others of its title: a click previews it, Enter opens it. */
export function IssueCard({ issue }: { issue: IssueSummary }) {
  const navigate = useNavigate()
  const actions = useIssueActions(issue)
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state => state.selectedType === 'issue' && state.selectedId === issue.publicId)
  const { name, caption } = issueLabel(issue)
  const problem = issueProblem(issue.state)
  const progress = readingProgress(issue)

  function openByKey(event: KeyboardEvent<HTMLButtonElement>) {
    if (event.key !== 'Enter' && event.key !== ' ') return
    event.preventDefault()
    navigate(issueRoute(issue.publicId))
  }

  return (
    <VideoContextActions actions={actions}>
      <Card data-selected={selected} aria-label={name}>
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
          <IssueLink to={issueRoute(issue.publicId)}>{name}</IssueLink>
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
