import { useNavigate } from 'react-router-dom'
import { useMarkIssueRead } from '../api/hooks'
import type { IssueSummary } from '../api/types'
import { isRead, readLabel } from '../lib/issue-state'
import { issueRoute } from '../lib/reading-routes'

export interface IssueAction {
  label: string
  run: () => void
  disabled?: boolean
}

/** An issue in progress can be marked both ways: as read, or as one that was not begun. */
export function useReadMarkActions(issue: IssueSummary): IssueAction[] {
  const mark = useMarkIssueRead()
  const read = isRead(issue)
  const action = (label: string, value: boolean): IssueAction => ({
    label,
    disabled: mark.isPending,
    run: () => mark.mutate({ issueId: issue.publicId, read: value }),
  })

  return [
    ...(read ? [] : [action('Mark as read', true)]),
    ...(read || issue.reading.page !== null ? [action('Mark as unread', false)] : []),
  ]
}

export function useIssueActions(issue: IssueSummary): IssueAction[] {
  const navigate = useNavigate()
  const marks = useReadMarkActions(issue)

  return [{ label: readLabel(issue), run: () => navigate(issueRoute(issue.publicId)) }, ...marks]
}
