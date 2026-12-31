import type { ReactNode } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import { useDownloadIssue } from '../../api/hooks'
import type { IssueDetail } from '../../api/types'
import { issueFullName } from '../../lib/issue-label'
import { issueProblem } from '../../lib/issue-state'

const Place = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-md);
  padding: var(--space-lg);
  text-align: center;
`

const Name = styled.h1`
  ${textRole('title')}
  margin: 0;
`

const Reason = styled.p`
  ${textRole('body')}
  margin: 0;
  color: var(--color-destructive);
`

const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--space-sm);
`

/** What stands in the place of the reader when there is nothing to read. */
export function ReaderNotice({ name, reason, children }: { name?: string; reason: string; children: ReactNode }) {
  return (
    <Place>
      {name && <Name>{name}</Name>}
      <Reason role="alert">{reason}</Reason>
      <Actions>{children}</Actions>
    </Place>
  )
}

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
