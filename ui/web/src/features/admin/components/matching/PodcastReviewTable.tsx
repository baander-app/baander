import { useRef, useState, type MouseEvent } from 'react'
import { useEpisodeReviews } from '@/features/podcasts/api/hooks'
import type { EpisodeReview, EpisodeReviewReason } from '@/features/podcasts/api/types'
import { PodcastCorrectionDialog } from '@/features/podcasts/components/corrections/PodcastCorrectionDialog'
import type { OpenPodcastCorrection } from '@/features/podcasts/lib/podcast-corrections'
import { Pager } from '@/shared/components/pager'
import { Button } from '@/shared/components/ui/button'
import { useCorrections } from '@/shared/hooks/use-corrections'
import { ContentText } from '@/shared/typography'
import { Failure, Heading, Path, Scroll, Section, Status, Table } from './review-styles'

const ROWS_PER_PAGE = 50

const REVIEW_REASONS: Record<EpisodeReviewReason, string> = {
  damaged: 'File is damaged. Replace it and scan again',
  unsupported: 'File holds no audio that can be played',
  uncertain_date: 'Only the time of the file tells the date',
}

interface ReviewRowProps {
  review: EpisodeReview
  onCorrect: (control: HTMLElement) => void
}

/** A correction helps where the date is missing; a file that cannot be played needs another file. */
function ReviewRow({ review: { episode, reason }, onCorrect }: ReviewRowProps) {
  return (
    <tr>
      <td>
        <ContentText textRole="body-sm" text={episode.title} element="div" />
        <ContentText textRole="body-sm" text={episode.show.title} element="div" />
        <Path>{episode.path}</Path>
      </td>
      <td>{REVIEW_REASONS[reason]}</td>
      <td>
        {reason === 'uncertain_date' && (
          <Button
            variant="outline"
            size="sm"
            aria-label={`Correct ${episode.path}`}
            onClick={(event: MouseEvent<HTMLButtonElement>) => onCorrect(event.currentTarget)}
          >
            Correct
          </Button>
        )}
      </td>
    </tr>
  )
}

export function PodcastReviewTable() {
  const [page, setPage] = useState(1)
  const heading = useRef<HTMLHeadingElement>(null)
  const corrections = useCorrections<OpenPodcastCorrection>(() => heading.current)
  const reviews = useEpisodeReviews({ page, limit: ROWS_PER_PAGE })
  const rows = reviews.data?.data ?? []
  const lastPage = Math.max(1, reviews.data?.meta.last_page ?? page)
  // A correction can take the only row off the last page.
  if (page > lastPage) setPage(lastPage)

  function renderRows() {
    if (reviews.isPending) return <Status role="status">Loading podcast reviews…</Status>
    if (!reviews.data) {
      return (
        <Failure role="alert">
          Podcast reviews could not be loaded.
          <Button variant="ghost" size="sm" onClick={() => reviews.refetch()} disabled={reviews.isFetching}>
            Retry podcast reviews
          </Button>
        </Failure>
      )
    }
    if (rows.length === 0) return <Status>No podcast episode needs review.</Status>

    return (
      <Scroll>
        <Table aria-label="Podcast reviews" aria-busy={reviews.isFetching}>
          <thead>
            <tr>
              <th scope="col">Episode, show and file</th>
              <th scope="col">Reason</th>
              <th scope="col">Action</th>
            </tr>
          </thead>
          <tbody>
            {rows.map(review => (
              <ReviewRow
                key={`${review.episode.publicId}:${review.reason}`}
                review={review}
                onCorrect={control => corrections.start({ kind: 'episode', episode: review.episode }, control)}
              />
            ))}
          </tbody>
        </Table>
      </Scroll>
    )
  }

  return (
    <Section aria-labelledby="podcast-review-heading">
      <Heading id="podcast-review-heading" ref={heading} tabIndex={-1}>Podcast reviews</Heading>
      {renderRows()}
      {reviews.data && <Pager label="Pages of podcast reviews" meta={reviews.data.meta} onPage={setPage} />}
      <PodcastCorrectionDialog corrections={corrections} />
    </Section>
  )
}
