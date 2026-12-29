import { useId, useState } from 'react'
import { useJoinIssues, usePublicationIssues } from '../../api/hooks'
import type { IssueSummary } from '../../api/types'
import { issueFullName, issueLabel } from '../../lib/issue-label'
import { ReadingFailure } from '../ReadingNotices'
import { ReadingPager } from '../ReadingPager'
import { Choice, Choices } from './Choices'
import { Hint } from './correction-styles'
import { CorrectionDialog, type CorrectionProps } from './CorrectionDialog'

export function JoinIssueDialog({ issue, ...dialog }: CorrectionProps & { issue: IssueSummary }) {
  const group = useId()
  const [page, setPage] = useState(1)
  const [joined, setJoined] = useState<string | null>(null)
  const join = useJoinIssues()
  const issues = usePublicationIssues(issue.publication.publicId, { page, limit: 50 })
  const others = issues.data?.data.filter(({ publicId }) => publicId !== issue.publicId) ?? []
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
      {issues.isLoadingError && <ReadingFailure message="Issues could not be loaded." retry={issues.refetch} />}
      <Choices legend="The same issue as">
        {others.map(other => {
          const { name, caption } = issueLabel(other)
          return (
            <Choice
              key={other.publicId}
              name={group}
              chosen={joined === other.publicId}
              detail={caption}
              onChoose={() => setJoined(other.publicId)}
            >
              {name}
            </Choice>
          )
        })}
        {issues.isPending && <Hint role="status">Loading issues…</Hint>}
        {issues.data && others.length === 0 && (
          <Hint>This title has no other issue. Move the other issue to this title first.</Hint>
        )}
      </Choices>
      {issues.data && <ReadingPager label="Pages of issues" meta={issues.data.meta} onPage={showPage} />}
    </CorrectionDialog>
  )
}
