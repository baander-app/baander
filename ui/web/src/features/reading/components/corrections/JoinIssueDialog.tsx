import { useId, useState } from 'react'
import type { PageResponse } from '@/shared/api-client/answers'
import { Choice, Choices } from '@/shared/components/corrections/Choices'
import { Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { RetryNotice } from '@/shared/components/load-notices'
import { Pager } from '@/shared/components/pager'
import { useJoinIssues, usePublicationIssues } from '../../api/hooks'
import type { IssueSummary } from '../../api/types'
import { issueFullName, issueLabel } from '../../lib/issue-label'
import { IssueName } from '../IssueName'

/** Why a page of the list offers nothing. Another page can still have an issue of the same kind. */
function nothingToJoin({ total, last_page: pages }: PageResponse<unknown>['meta']): string {
  if (total <= 1) return 'This title has no other issue. Move the other issue to this title first.'
  const place = pages > 1 ? 'this page has no issue' : 'this title has no other issue'

  return `A comic and a magazine cannot be one issue, and ${place} of the same kind.`
}

export function JoinIssueDialog({ issue, ...dialog }: CorrectionProps & { issue: IssueSummary }) {
  const group = useId()
  const [page, setPage] = useState(1)
  const [joined, setJoined] = useState<string | null>(null)
  const join = useJoinIssues()
  const issues = usePublicationIssues(issue.publication.publicId, { page, limit: 50 })
  // The server refuses a comic and a magazine as one issue.
  const others = issues.data?.data.filter(({ publicId, kind }) => publicId !== issue.publicId && kind === issue.kind) ?? []
  /** The chosen issue would go out of sight with its page. */
  const showPage = (next: number) => {
    setPage(next)
    setJoined(null)
  }

  return (
    <CorrectionDialog
      {...dialog}
      title="Join with another issue"
      description={`The files and reading positions of the issue you choose move into ${issueFullName(issue)}. The chosen issue then leaves the list.`}
      submitLabel="Join issues"
      ready={joined !== null}
      save={() => joined === null ? Promise.resolve() : join.mutateAsync({ issueId: issue.publicId, joined })}
    >
      {issues.isLoadingError && <RetryNotice message="Issues could not be loaded." retry={issues.refetch} />}
      <Choices legend="The same issue as">
        {others.map(other => {
          const { caption, story } = issueLabel(other)
          return (
            <Choice
              key={other.publicId}
              name={group}
              chosen={joined === other.publicId}
              // A story can be longer than the line, so it stands with the name, which wraps.
              detail={story === 'caption' ? null : caption}
              onChoose={() => setJoined(other.publicId)}
            >
              <IssueName issue={other} textRole="body-sm" withStory />
            </Choice>
          )
        })}
        {issues.isPending && <Hint role="status">Loading issues…</Hint>}
        {issues.data && others.length === 0 && (
          <Hint>{nothingToJoin(issues.data.meta)}</Hint>
        )}
      </Choices>
      {issues.data && <Pager label="Pages of issues" meta={issues.data.meta} onPage={showPage} />}
    </CorrectionDialog>
  )
}
