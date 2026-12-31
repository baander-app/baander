import { useRef, useState } from 'react'
import { useBookReviews } from '@/features/books/api/hooks'
import type { BookReview, BookReviewReason } from '@/features/books/api/types'
import { BookCorrectionDialog } from '@/features/books/components/corrections/BookCorrectionDialog'
import type { OpenBookCorrection } from '@/features/books/lib/book-corrections'
import { Pager } from '@/shared/components/pager'
import { Button } from '@/shared/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { useCorrections } from '@/shared/hooks/use-corrections'
import { ContentText } from '@/shared/typography'
import { Failure, Heading, Path, Scroll, Section, Status, Table } from './review-styles'

const ROWS_PER_PAGE = 50

const REVIEW_REASONS: Record<BookReviewReason, string> = {
  damaged: 'File is damaged. Replace it and scan again',
  protected: 'File is protected against copying',
  unsupported: 'This server cannot open files of this kind',
  no_author: 'Nothing names the author',
  same_edition: 'Names the same edition as another book, with other text',
}

interface CorrectionChoice {
  label: string
  correction: OpenBookCorrection
}

/** The answers to the reason of a review stand first. */
function correctionsOf({ book, reason, other }: BookReview): CorrectionChoice[] {
  return [
    ...(reason === 'same_edition' && other ? [
      { label: 'Join both books', correction: { kind: 'join' as const, book, other } },
      { label: 'Keep both books', correction: { kind: 'keep-apart' as const, book, other } },
    ] : []),
    { label: 'Correct details', correction: { kind: 'correct', book } },
    ...(reason === 'no_author' ? [{ label: 'Leave without an author', correction: { kind: 'no-author' as const, book } }] : []),
    ...(reason === 'same_edition' ? [] : [{ label: 'Join with another book', correction: { kind: 'join' as const, book } }]),
  ]
}

interface ReviewRowProps {
  review: BookReview
  onCorrect: (correction: OpenBookCorrection, control: HTMLElement | null) => void
}

function CorrectMenu({ review, onCorrect }: ReviewRowProps) {
  const trigger = useRef<HTMLButtonElement>(null)

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button ref={trigger} variant="outline" size="sm" aria-label={`Correct ${review.file.path}`}>Correct</Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {correctionsOf(review).map(({ label, correction }) => (
          <DropdownMenuItem key={label} onSelect={() => onCorrect(correction, trigger.current)}>{label}</DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

function ReviewRow({ review, onCorrect }: ReviewRowProps) {
  const { book, file, reason, other } = review

  return (
    <tr>
      <td>
        <ContentText textRole="body-sm" text={book.title} language={book.language} element="div" />
        <Path>{file.path}</Path>
      </td>
      <td>
        {REVIEW_REASONS[reason]}
        {other && <ContentText textRole="body-sm" text={other.title} language={other.language} element="div" />}
      </td>
      <td>
        <CorrectMenu review={review} onCorrect={onCorrect} />
      </td>
    </tr>
  )
}

export function BookReviewTable() {
  const [page, setPage] = useState(1)
  const heading = useRef<HTMLHeadingElement>(null)
  const corrections = useCorrections<OpenBookCorrection>(() => heading.current)
  const reviews = useBookReviews({ page, limit: ROWS_PER_PAGE })
  const rows = reviews.data?.data ?? []
  const lastPage = Math.max(1, reviews.data?.meta.last_page ?? page)
  // A correction can take the only row off the last page.
  if (page > lastPage) setPage(lastPage)

  function renderRows() {
    if (reviews.isPending) return <Status role="status">Loading book reviews…</Status>
    if (!reviews.data) {
      return (
        <Failure role="alert">
          Book reviews could not be loaded.
          <Button variant="ghost" size="sm" onClick={() => reviews.refetch()} disabled={reviews.isFetching}>
            Retry book reviews
          </Button>
        </Failure>
      )
    }
    if (rows.length === 0) return <Status>No book needs review.</Status>

    return (
      <Scroll>
        <Table aria-label="Book reviews" aria-busy={reviews.isFetching}>
          <thead>
            <tr>
              <th scope="col">Book and file</th>
              <th scope="col">Reason</th>
              <th scope="col">Action</th>
            </tr>
          </thead>
          <tbody>
            {rows.map(review => (
              <ReviewRow
                key={`${review.file.publicId}:${review.reason}:${review.other?.publicId}`}
                review={review}
                onCorrect={corrections.start}
              />
            ))}
          </tbody>
        </Table>
      </Scroll>
    )
  }

  return (
    <Section aria-labelledby="book-review-heading">
      <Heading id="book-review-heading" ref={heading} tabIndex={-1}>Book reviews</Heading>
      {renderRows()}
      {reviews.data && <Pager label="Pages of book reviews" meta={reviews.data.meta} onPage={setPage} />}
      <BookCorrectionDialog corrections={corrections} />
    </Section>
  )
}
