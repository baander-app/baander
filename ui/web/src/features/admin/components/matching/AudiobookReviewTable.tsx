import { useRef, useState } from 'react'
import { useAudiobookReviews } from '@/features/audiobooks/api/hooks'
import type { BookReview, BookReviewReason } from '@/features/audiobooks/api/types'
import { BookCorrectionDialog } from '@/features/audiobooks/components/corrections/BookCorrectionDialog'
import { BOOK_CORRECTIONS, type BookCorrectionKind, type OpenBookCorrection } from '@/features/audiobooks/lib/book-corrections'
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
  unsupported: 'File holds no audio that can be played',
  no_author: 'Nothing names the author',
}

/** A book that nobody wrote, such as a folk tale, has nothing to correct and can leave the list so. */
const NO_AUTHOR: (typeof BOOK_CORRECTIONS)[number] = { kind: 'no-author', label: 'Leave without an author' }

interface ReviewRowProps {
  review: BookReview
  onCorrect: (kind: BookCorrectionKind, control: HTMLElement | null) => void
}

function CorrectMenu({ review: { path, reason }, onCorrect }: ReviewRowProps) {
  const trigger = useRef<HTMLButtonElement>(null)
  const corrections = reason === 'no_author' ? [...BOOK_CORRECTIONS, NO_AUTHOR] : BOOK_CORRECTIONS

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button ref={trigger} variant="outline" size="sm" aria-label={`Correct ${path}`}>Correct</Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {corrections.map(({ kind, label }) => (
          <DropdownMenuItem key={kind} onSelect={() => onCorrect(kind, trigger.current)}>{label}</DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

function ReviewRow({ review, onCorrect }: ReviewRowProps) {
  return (
    <tr>
      <td>
        <ContentText textRole="body-sm" text={review.audiobook.title} element="div" />
        <Path>{review.path}</Path>
      </td>
      <td>{REVIEW_REASONS[review.reason]}</td>
      <td>
        <CorrectMenu review={review} onCorrect={onCorrect} />
      </td>
    </tr>
  )
}

export function AudiobookReviewTable() {
  const [page, setPage] = useState(1)
  const heading = useRef<HTMLHeadingElement>(null)
  const corrections = useCorrections<OpenBookCorrection>(() => heading.current)
  const reviews = useAudiobookReviews({ page, limit: ROWS_PER_PAGE })
  const rows = reviews.data?.data ?? []
  const lastPage = Math.max(1, reviews.data?.meta.last_page ?? page)
  // A correction can take the only row off the last page.
  if (page > lastPage) setPage(lastPage)

  function renderRows() {
    if (reviews.isPending) return <Status role="status">Loading audiobook reviews…</Status>
    if (!reviews.data) {
      return (
        <Failure role="alert">
          Audiobook reviews could not be loaded.
          <Button variant="ghost" size="sm" onClick={() => reviews.refetch()} disabled={reviews.isFetching}>
            Retry audiobook reviews
          </Button>
        </Failure>
      )
    }
    if (rows.length === 0) return <Status>No audiobook needs review.</Status>

    return (
      <Scroll>
        <Table aria-label="Audiobook reviews" aria-busy={reviews.isFetching}>
          <thead>
            <tr>
              <th scope="col">Audiobook and file</th>
              <th scope="col">Reason</th>
              <th scope="col">Action</th>
            </tr>
          </thead>
          <tbody>
            {rows.map(review => (
              <ReviewRow
                key={`${review.filePublicId ?? review.audiobook.publicId}:${review.reason}`}
                review={review}
                onCorrect={(kind, control) => corrections.start({ kind, book: review.audiobook }, control)}
              />
            ))}
          </tbody>
        </Table>
      </Scroll>
    )
  }

  return (
    <Section aria-labelledby="audiobook-review-heading">
      <Heading id="audiobook-review-heading" ref={heading} tabIndex={-1}>Audiobook reviews</Heading>
      {renderRows()}
      {reviews.data && <Pager label="Pages of audiobook reviews" meta={reviews.data.meta} onPage={setPage} />}
      <BookCorrectionDialog corrections={corrections} />
    </Section>
  )
}
