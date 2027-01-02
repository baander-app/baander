import styled from 'styled-components'
import { useContinueBooks } from '@/features/books/api/hooks'
import { ContinueBookCard } from '@/features/books/components/BookCard'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage } from '@/shared/components/page-layout'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useContinueReading } from '../api/hooks'
import { useReadingKinds } from '../hooks/use-reading-kinds'
import { ContinueReadingCard } from './IssueCard'

const UNFINISHED = { page: 1, limit: 50 }

/** As narrow as the page, so that the row in it scrolls and not the page. */
const Loading = styled.div`
  min-width: 0;
`

const RowItem = styled.div`
  display: grid;
  flex: 0 0 9.5rem;
  min-width: 0;
`

/** As high as a card with its cover and three lines, so that nothing below moves when the cards come. */
const LoadingCard = styled(Skeleton)`
  width: 100%;
  height: 100%;
  aspect-ratio: 1 / 2;
  border-radius: var(--radius-lg);
`

/** The issues and books that the member has not finished, the last read first. */
export function ContinueReading() {
  const { books: hasBooks } = useReadingKinds()
  const issues = useContinueReading(UNFINISHED)
  const books = useContinueBooks(UNFINISHED, hasBooks)

  if (issues.isPending || (hasBooks && books.isPending)) {
    return (
      <Loading role="status" aria-label="Loading what you are reading">
        <HorizontalScrollRow>
          {[0, 1, 2, 3, 4, 5].map(index => <RowItem key={index}><LoadingCard /></RowItem>)}
        </HorizontalScrollRow>
      </Loading>
    )
  }
  if (issues.isLoadingError || books.isLoadingError) {
    const retry = () => Promise.all([issues, books].filter(({ isError }) => isError).map(({ refetch }) => refetch()))
    return <RetryNotice message="What you are reading could not be loaded." retry={retry} />
  }
  const started = [
    ...issues.data.data.map(issue => ({
      id: issue.publicId,
      readAt: issue.reading.updatedAt,
      card: <ContinueReadingCard issue={issue} />,
    })),
    ...(books.data?.data ?? []).map(book => ({
      id: book.publicId,
      readAt: book.reading.updatedAt,
      card: <ContinueBookCard book={book} />,
    })),
  ].sort((one, other) => Date.parse(other.readAt ?? '') - Date.parse(one.readAt ?? '') || 0)
  if (started.length === 0) return <PageMessage>Nothing to continue yet.</PageMessage>

  return (
    <HorizontalScrollRow>
      {started.map(({ id, card }) => <RowItem key={id}>{card}</RowItem>)}
    </HorizontalScrollRow>
  )
}
