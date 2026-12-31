import { ReaderNotice } from '@/features/reader/components/ReaderNotice'
import { Button } from '@/shared/components/ui/button'
import { useDownloadIssue } from '../../api/hooks'
import type { IssueDetail } from '../../api/types'
import { issueFullName } from '../../lib/issue-label'
import { issueProblem } from '../../lib/issue-state'

interface UnreadableIssueProps {
  issue: IssueDetail
  retrying: boolean
  onRetry: () => void
  onLeave: () => void
}

export function UnreadableIssue({ issue, retrying, onRetry, onLeave }: UnreadableIssueProps) {
  const download = useDownloadIssue()

  return (
    <ReaderNotice name={issueFullName(issue)} reason={issueProblem(issue.state) ?? 'This issue has no pages.'}>
      {issue.state === 'unavailable' && (
        <Button variant="secondary" disabled={retrying} onClick={onRetry}>
          {retrying ? 'Looking for the file…' : 'Retry'}
        </Button>
      )}
      {issue.canDownload && (
        <Button variant="secondary" disabled={download.isPending} onClick={() => download.mutate(issue)}>
          {download.isPending ? 'Downloading…' : 'Download the file'}
        </Button>
      )}
      <Button variant="ghost" onClick={onLeave}>Back</Button>
    </ReaderNotice>
  )
}
