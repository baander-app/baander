import { useRef, useState } from 'react'
import { useReadingReviews, type ReadingReview, type ReviewReason } from '@/features/reading/api/hooks'
import { IssueCorrectionDialog } from '@/features/reading/components/corrections/IssueCorrectionDialog'
import { IssueName } from '@/features/reading/components/IssueName'
import { useIssueCorrections } from '@/features/reading/hooks/use-issue-corrections'
import { ISSUE_CORRECTIONS, type IssueCorrectionKind } from '@/features/reading/lib/issue-corrections'
import { issueLabel } from '@/features/reading/lib/issue-label'
import { Pager } from '@/shared/components/pager'
import { Button } from '@/shared/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { ContentText } from '@/shared/typography'
import { Failure, Heading, Path, Scroll, Section, Status, Table } from './review-styles'

const ROWS_PER_PAGE = 50

const REVIEW_REASONS: Record<ReviewReason, string> = {
  no_issue_in_name: 'No issue in the file name',
  damaged: 'File is damaged or too large',
  encrypted: 'File is protected by a password',
  unsupported: 'This server cannot open files of this kind',
  incomplete: 'Some of the file could not be read',
}

interface CorrectMenuProps {
  path: string
  onCorrect: (kind: IssueCorrectionKind, control: HTMLElement | null) => void
}

interface ReviewRowProps extends Pick<CorrectMenuProps, 'onCorrect'> {
  review: ReadingReview
}

function CorrectMenu({ path, onCorrect }: CorrectMenuProps) {
  const trigger = useRef<HTMLButtonElement>(null)

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button ref={trigger} variant="outline" size="sm" aria-label={`Correct ${path}`}>Correct</Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {ISSUE_CORRECTIONS.map(({ kind, label }) => (
          <DropdownMenuItem key={kind} onSelect={() => onCorrect(kind, trigger.current)}>{label}</DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

function ReviewRow({ review: { issue, copy, reason }, onCorrect }: ReviewRowProps) {
  const { title } = issue.publication
  const { name } = issueLabel(issue)

  return (
    <tr>
      <td>
        <ContentText textRole="body-sm" text={title} element="div" />
        {name !== title && <div><IssueName issue={issue} textRole="body-sm" withStory /></div>}
        <Path>{copy.path}</Path>
      </td>
      <td>{REVIEW_REASONS[reason]}</td>
      <td>
        <CorrectMenu path={copy.path} onCorrect={onCorrect} />
      </td>
    </tr>
  )
}

export function ReadingReviewTable() {
  const [page, setPage] = useState(1)
  const heading = useRef<HTMLHeadingElement>(null)
  const corrections = useIssueCorrections(heading)
  const reviews = useReadingReviews({ page, limit: ROWS_PER_PAGE })
  const rows = reviews.data?.data ?? []
  const lastPage = Math.max(1, reviews.data?.meta.last_page ?? page)
  // A correction can take the only row off the last page.
  if (page > lastPage) setPage(lastPage)

  function renderRows() {
    if (reviews.isPending) return <Status role="status">Loading reading reviews…</Status>
    if (!reviews.data) {
      return (
        <Failure role="alert">
          Reading reviews could not be loaded.
          <Button variant="ghost" size="sm" onClick={() => reviews.refetch()} disabled={reviews.isFetching}>
            Retry reading reviews
          </Button>
        </Failure>
      )
    }
    if (rows.length === 0) return <Status>No magazine, newspaper or comic needs review.</Status>

    return (
      <Scroll>
        <Table aria-label="Reading reviews" aria-busy={reviews.isFetching}>
          <thead>
            <tr>
              <th scope="col">Issue and file</th>
              <th scope="col">Reason</th>
              <th scope="col">Action</th>
            </tr>
          </thead>
          <tbody>
            {rows.map(review => (
              <ReviewRow
                key={`${review.copy.publicId}:${review.reason}`}
                review={review}
                onCorrect={(kind, control) => corrections.start({ kind, issue: review.issue }, control)}
              />
            ))}
          </tbody>
        </Table>
      </Scroll>
    )
  }

  return (
    <Section aria-labelledby="reading-review-heading">
      <Heading id="reading-review-heading" ref={heading} tabIndex={-1}>Reading reviews</Heading>
      {renderRows()}
      {reviews.data && <Pager label="Pages of reading reviews" meta={reviews.data.meta} onPage={setPage} />}
      <IssueCorrectionDialog corrections={corrections} />
    </Section>
  )
}
