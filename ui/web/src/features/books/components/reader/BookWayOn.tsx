import { ChevronLeft, ChevronRight } from 'lucide-react'
import styled from 'styled-components'
import { Offer, OfferedName, OfferNames } from '@/features/reader/components/way-on-styles'
import { ContentText } from '@/shared/typography'
import type { Book } from '../../api/types'

/** Two lines of text that fit into the lower bar. */
const NextBook = styled(Offer)`
  padding-block: 0;
`

interface BookWayOnProps {
  /** The next book of the series, or null where none follows. */
  next: Book | null
  /** The chevron points the way that the pages go. */
  rightToLeft: boolean
  onOpenBook: (bookId: string) => void
  onLeaveForBooks: () => void
}

/** What the last page of a book leads to. */
export function BookWayOn({ next, rightToLeft, onOpenBook, onLeaveForBooks }: BookWayOnProps) {
  if (!next) return <Offer variant="ghost" onClick={onLeaveForBooks}>All books</Offer>

  return (
    <NextBook variant="ghost" onClick={() => onOpenBook(next.publicId)}>
      {rightToLeft && <ChevronLeft />}
      <OfferNames>
        Next book{' '}
        <OfferedName><ContentText text={next.title} language={next.language} textRole="caption" /></OfferedName>
      </OfferNames>
      {!rightToLeft && <ChevronRight />}
    </NextBook>
  )
}
